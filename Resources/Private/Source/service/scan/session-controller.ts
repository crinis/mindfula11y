/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

import type { ReactiveController, ReactiveControllerHost } from 'lit';
import type { CreateScanDemand, ScanResult, ScanStatus } from '../../lib/scan/types.js';
import { isScanInProgress } from '../../lib/scan/types.js';
import { httpStatusOf, RequestError } from '../request-error.js';
import type { ScanApi } from './api.js';

/** Poll interval while a scan runs and its loads succeed. */
const POLL_DELAY_MS = 5000;
/** Ceiling of the doubled-per-failure retry delay. */
const MAX_RETRY_DELAY_MS = 60_000;
/**
 * Ceiling on the wait a Retry-After may impose — honoured above the backoff
 * ceiling, as the server knows its own limit, but not without bound.
 */
const MAX_RETRY_AFTER_MS = 300_000;
/** Consecutive failed loads after which polling stops until an explicit reload. */
const MAX_CONSECUTIVE_FAILURES = 5;

/** Coarse lifecycle of the scan session, mirrored into the host's render. */
export type ScanSessionState = 'initial' | 'loading' | 'ready' | 'error';

/** Wiring the host supplies so the controller can read attributes and react to transitions. */
export interface ScanSessionOptions {
    /** The async scan endpoints the controller drives (in production: a {@link ScanApi}). */
    service: Pick<ScanApi, 'createScan' | 'loadScan' | 'cancelScan'>;
    /** Attribute-provided scan id (`''` = none). */
    scanId: () => string;
    /** Auto-create demand; `null` disables auto-create (a manual trigger still calls `createScan`). */
    demand: () => CreateScanDemand | null;
    pageUrlFilter: () => string[];
    /** When it returns true AND the loaded scan's `mode === 'crawl'`, also load the unfiltered result. */
    withCrawlResult?: () => boolean;
    /**
     * Called after a status settles so the host can dispatch events/announce.
     * `previous` is `null` for a freshly created scan (the "started" transition)
     * and the prior status for a terminal transition. A fresh create whose
     * first load is already terminal fires both transitions back to back.
     */
    onTransition?: (previous: ScanStatus | null, result: ScanResult) => void;
}

/**
 * Reactive controller owning one page's scan-session lifecycle: loading and
 * polling a scan, forgetting a 404'd id, auto-creating when demanded, and
 * signalling terminal transitions to the host. Presentation (tabs, panels,
 * announcements) stays in the host component — this controller only drives the
 * data.
 *
 * "Ensure a scan exists" (imperative, at most once per demand) is deliberately
 * separate from "load the current scan" (idempotent): {@link reload} never
 * creates. Every service call runs under an internal AbortController renewed
 * per operation, so {@link hostDisconnected} cancels in-flight work and no
 * disconnected request can mutate state.
 *
 * A background poll leaves the state alone until it settles, so the host
 * keeps showing the last result (or the one error notice) instead of
 * flickering through its loading branch. Failed loads back off — the delay
 * doubles per consecutive failure, a Retry-After is honoured — and polling
 * stops after {@link MAX_CONSECUTIVE_FAILURES} or on a client error other
 * than 429, which asking again cannot fix; {@link reload} starts it afresh.
 */
export class ScanSessionController implements ReactiveController {
    private _state: ScanSessionState = 'initial';
    private _error: unknown = null;
    private _result: ScanResult | null = null;
    private _crawlResult: ScanResult | null = null;

    /** The attribute scan id suppressed after a user-triggered create (old `invalidScanId`). */
    private dismissedAttributeScanId: string = '';
    /** The id of a scan this controller created; takes precedence over the attribute id. */
    private createdScanId: string = '';
    private lastStatus: ScanStatus | '' = '';
    private autoCreateAttempted: boolean = false;
    /** Marks the next settled load as the "started" transition of a fresh create. */
    private justCreated: boolean = false;
    /** Failed loads in a row; drives the retry backoff and the polling stop. */
    private consecutiveFailures: number = 0;
    /** Set while a failed load is retried on its own — the retry scheduled or in flight. */
    private retryPending: boolean = false;

    private connected: boolean = false;
    private initialized: boolean = false;
    private pollTimer: number | undefined;
    private abortController: AbortController | null = null;

    constructor(
        private readonly host: ReactiveControllerHost & EventTarget,
        private readonly options: ScanSessionOptions,
    ) {
        host.addController(this);
    }

    get state(): ScanSessionState {
        return this._state;
    }

    get error(): unknown {
        return this._error;
    }

    /** Last successful load; stays mounted while a re-poll runs. */
    get result(): ScanResult | null {
        return this._result;
    }

    get crawlResult(): ScanResult | null {
        return this._crawlResult;
    }

    /**
     * Whether a scan is known to be under way: by its last status read, or —
     * until the first status of a scan this session created is in — by the
     * answer to that create. A failed load does not change it.
     */
    get scanInProgress(): boolean {
        return this.lastStatus !== '' && isScanInProgress(this.lastStatus);
    }

    /**
     * Whether the session gave up after a failed load: no retry follows — it
     * failed {@link MAX_CONSECUTIVE_FAILURES} times in a row, retrying cannot
     * help, or nothing was in progress to poll — so only {@link reload} loads
     * again. False while a failed load is still being retried.
     */
    get pollingStopped(): boolean {
        return this._state === 'error' && !this.retryPending;
    }

    /** Attribute id unless it was created away from or dismissed by a user-triggered create. */
    effectiveScanId(): string {
        if (this.createdScanId !== '') {
            return this.createdScanId;
        }
        const scanId = this.options.scanId();
        return scanId !== this.dismissedAttributeScanId ? scanId : '';
    }

    hostConnected(): void {
        this.connected = true;
        if (!this.initialized) {
            this.initialized = true;
            this.start();
            return;
        }
        // Restart a load that disconnecting aborted mid-flight (the state can
        // only still be 'loading' then): without this the host stays on its
        // loading branch forever after being reinserted. start() falls back to
        // 'initial' when an aborted auto-create already consumed its single
        // attempt, so this cannot create a duplicate scan.
        if (this._state === 'loading') {
            this.start();
            return;
        }
        // Resume polling when reinserted mid-scan: disconnecting cleared the
        // only timer and nothing else re-triggers a load after reconnect, so
        // resume polling here.
        if (this.lastStatus !== '' && isScanInProgress(this.lastStatus)) {
            this.schedulePoll();
        }
    }

    hostDisconnected(): void {
        this.connected = false;
        this.clearPoll();
        this.abortController?.abort();
        this.abortController = null;
    }

    /**
     * Idempotent load of the current scan — never creates. An explicit
     * reload (the host's Reload action) also restarts polling that stopped
     * after repeated failures.
     */
    async reload(): Promise<void> {
        this.consecutiveFailures = 0;
        await this.load(false);
    }

    /**
     * Loads the current scan. A `background` load (a poll) keeps the current
     * state — and with it the mounted result or error notice — until it
     * settles; any other load shows the loading state.
     */
    private async load(background: boolean): Promise<void> {
        const scanId = this.effectiveScanId();
        if (scanId === '') {
            this._result = null;
            this._crawlResult = null;
            this.lastStatus = '';
            this.setState('initial');
            return;
        }

        const signal = this.beginOperation();
        if (!background) {
            this.setState('loading');
        }
        try {
            const pageUrlFilter = this.options.pageUrlFilter();
            const filtered = await this.options.service.loadScan(scanId, pageUrlFilter, { signal });
            if (signal.aborted) {
                return;
            }
            if (filtered === null) {
                this.forgetScan(scanId);
                return;
            }
            let crawl: ScanResult | null = null;
            // Sequential and keyed off the first response: the unfiltered fetch
            // only makes sense once we know the stored scan actually is a crawl,
            // so an ordinary page scan never issues the second request — and
            // neither does a load that was not filtered to begin with.
            if (this.options.withCrawlResult?.() === true && filtered.mode === 'crawl') {
                crawl =
                    pageUrlFilter.length === 0 ? filtered : await this.options.service.loadScan(scanId, [], { signal });
                if (signal.aborted) {
                    return;
                }
            }
            this._result = filtered;
            this._crawlResult = crawl !== null && crawl.mode === 'crawl' ? crawl : null;
            this.consecutiveFailures = 0;
            this.setState('ready');
            this.commitStatus(filtered);
        } catch (error) {
            if (signal.aborted) {
                return;
            }
            // The last result stays: the host shows the error next to it.
            this._error = error;
            this.consecutiveFailures += 1;
            // A transient failure must not stop polling for good: commitStatus
            // (the only other place that re-arms the timer) runs on the success
            // path only. lastStatus is left untouched on failure, so retry here
            // while the scan is still believed to be in progress — backed off,
            // and not at all once retrying cannot help.
            this.retryPending = this.lastStatus !== '' && isScanInProgress(this.lastStatus) && this.shouldRetry(error);
            this.setState('error');
            if (this.retryPending) {
                this.schedulePoll(this.retryDelay(error));
            }
        }
    }

    /**
     * Whether a failed load is worth retrying: not after
     * {@link MAX_CONSECUTIVE_FAILURES} in a row, and not on a client error
     * other than 429 (an expired session, revoked access) — the error notice
     * and its Reload action remain.
     */
    private shouldRetry(error: unknown): boolean {
        const status = httpStatusOf(error);
        if (status >= 400 && status < 500 && status !== 429) {
            return false;
        }
        return this.consecutiveFailures < MAX_CONSECUTIVE_FAILURES;
    }

    /**
     * The poll interval doubled per consecutive failure (10 s, 20 s, 40 s,
     * then 60 s), or longer when a Retry-After asks for it — MindfulAPI's
     * rate limit is shared by every editor of the installation.
     */
    private retryDelay(error: unknown): number {
        const backoff = Math.min(POLL_DELAY_MS * 2 ** this.consecutiveFailures, MAX_RETRY_DELAY_MS);
        const retryAfter = error instanceof RequestError ? error.retryAfter : null;
        return retryAfter === null ? backoff : Math.max(backoff, Math.min(retryAfter * 1000, MAX_RETRY_AFTER_MS));
    }

    /**
     * Explicit create (manual trigger). Suppresses the attribute id, then loads
     * the new scan. Rethrows a create failure so the host can surface it; the
     * AI audit rides alongside as an editor choice (never for auto-create).
     */
    async createScan(demand: CreateScanDemand, aiAudit: boolean = false): Promise<void> {
        const signal = this.beginOperation();
        let created: { scanId: string; status: ScanStatus };
        try {
            created = await this.options.service.createScan(demand, aiAudit, { signal });
        } catch (error) {
            if (signal.aborted) {
                return;
            }
            throw error;
        }
        if (signal.aborted) {
            return;
        }
        this.dismissedAttributeScanId = this.options.scanId();
        this.adoptCreatedScan(created);
        void this.reload();
    }

    /** Cancels the running scan, then reloads to reflect the final state. Rethrows a real failure. */
    async cancelScan(): Promise<void> {
        const scanId = this.effectiveScanId();
        if (scanId === '') {
            return;
        }
        const signal = this.beginOperation();
        let failure: unknown = null;
        try {
            await this.options.service.cancelScan(scanId, { signal });
        } catch (error) {
            if (signal.aborted) {
                return;
            }
            failure = error;
        }
        // Reflect the final state regardless of a 409/terminal race — but only
        // if the host is still around to receive the update.
        if (this.connected) {
            void this.reload();
        }
        if (failure !== null) {
            throw failure;
        }
    }

    /** Initial entry: load an existing scan, otherwise attempt the auto-create. */
    private start(): void {
        if (!this.connected) {
            return;
        }
        if (this.effectiveScanId() !== '') {
            void this.reload();
        } else {
            void this.ensureScan();
        }
    }

    /** Auto-creates the initial scan at most once — never with the AI audit (cost). */
    private async ensureScan(): Promise<void> {
        const demand = this.options.demand();
        if (demand === null || this.autoCreateAttempted) {
            this._result = null;
            this._crawlResult = null;
            this.setState('initial');
            return;
        }
        this.autoCreateAttempted = true;
        const signal = this.beginOperation();
        this.setState('loading');
        let created: { scanId: string; status: ScanStatus };
        try {
            created = await this.options.service.createScan(demand, false, { signal });
        } catch (error) {
            if (signal.aborted) {
                return;
            }
            this._error = error;
            this.setState('error');
            return;
        }
        if (signal.aborted) {
            return;
        }
        this.adoptCreatedScan(created);
        void this.reload();
    }

    /** Shared state update after any successful create (auto or explicit). */
    private adoptCreatedScan(created: { scanId: string; status: ScanStatus }): void {
        this.createdScanId = created.scanId;
        this.lastStatus = created.status;
        this.justCreated = true;
        this._result = null;
        this._crawlResult = null;
        this.host.requestUpdate();
    }

    /**
     * Scan gone on the API side — forget the id (auto-create, when enabled,
     * recreates it) and re-run so the now-effective id (or the auto-create) is
     * picked up. The id changes toward '' and auto-create is guarded to once,
     * so this cannot loop.
     */
    private forgetScan(scanId: string): void {
        if (this.createdScanId === scanId) {
            this.createdScanId = '';
        } else {
            this.dismissedAttributeScanId = scanId;
        }
        this._result = null;
        this._crawlResult = null;
        this.lastStatus = '';
        this.setState('initial');
        this.start();
    }

    /** Detects the transition, re-arms the poll while in progress, and notifies the host. */
    private commitStatus(result: ScanResult): void {
        const previous = this.lastStatus;
        if (isScanInProgress(result.status)) {
            this.schedulePoll();
        }
        if (this.justCreated) {
            this.justCreated = false;
            this.lastStatus = result.status;
            this.options.onTransition?.(null, result);
            // A scan already terminal on its first load never re-enters
            // commitStatus — deliver its terminal transition now or never.
            if (previous !== '' && !isScanInProgress(result.status)) {
                this.options.onTransition?.(previous, result);
            }
            return;
        }
        const wasInProgress = previous !== '' && isScanInProgress(previous);
        this.lastStatus = result.status;
        if (wasInProgress && !isScanInProgress(result.status)) {
            this.options.onTransition?.(previous, result);
        }
    }

    private schedulePoll(delay: number = POLL_DELAY_MS): void {
        this.clearPoll();
        this.pollTimer = window.setTimeout(() => {
            this.pollTimer = undefined;
            void this.load(true);
        }, delay);
    }

    private clearPoll(): void {
        if (this.pollTimer !== undefined) {
            window.clearTimeout(this.pollTimer);
            this.pollTimer = undefined;
        }
    }

    private beginOperation(): AbortSignal {
        // A poll armed for the previous scan must not survive into a manual
        // operation: firing mid-request, its reload() would abort this
        // operation's signal and drop the result.
        this.clearPoll();
        this.abortController?.abort();
        this.abortController = new AbortController();
        return this.abortController.signal;
    }

    private setState(state: ScanSessionState): void {
        this._state = state;
        if (state !== 'error') {
            this._error = null;
            this.retryPending = false;
        }
        this.host.requestUpdate();
    }
}
