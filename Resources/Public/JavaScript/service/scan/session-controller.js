import { isScanInProgress } from "../../lib/scan/types.js";
import { httpStatusOf, RequestError } from "../request-error.js";
const POLL_DELAY_MS = 5e3;
const MAX_RETRY_DELAY_MS = 6e4;
const MAX_RETRY_AFTER_MS = 3e5;
const MAX_CONSECUTIVE_FAILURES = 5;
class ScanSessionController {
  constructor(host, options) {
    this.host = host;
    this.options = options;
    this._state = "initial";
    this._error = null;
    this._result = null;
    this._crawlResult = null;
    /** The attribute scan id suppressed after a user-triggered create (old `invalidScanId`). */
    this.dismissedAttributeScanId = "";
    /** The id of a scan this controller created; takes precedence over the attribute id. */
    this.createdScanId = "";
    this.lastStatus = "";
    this.autoCreateAttempted = false;
    /** Marks the next settled load as the "started" transition of a fresh create. */
    this.justCreated = false;
    /** Failed loads in a row; drives the retry backoff and the polling stop. */
    this.consecutiveFailures = 0;
    /** Set while a failed load is retried on its own — the retry scheduled or in flight. */
    this.retryPending = false;
    this.connected = false;
    this.initialized = false;
    this.abortController = null;
    host.addController(this);
  }
  get state() {
    return this._state;
  }
  get error() {
    return this._error;
  }
  /** Last successful load; stays mounted while a re-poll runs. */
  get result() {
    return this._result;
  }
  get crawlResult() {
    return this._crawlResult;
  }
  /**
   * Whether a scan is known to be under way: by its last status read, or —
   * until the first status of a scan this session created is in — by the
   * answer to that create. A failed load does not change it.
   */
  get scanInProgress() {
    return this.lastStatus !== "" && isScanInProgress(this.lastStatus);
  }
  /**
   * Whether the session gave up after a failed load: no retry follows — it
   * failed {@link MAX_CONSECUTIVE_FAILURES} times in a row, retrying cannot
   * help, or nothing was in progress to poll — so only {@link reload} loads
   * again. False while a failed load is still being retried.
   */
  get pollingStopped() {
    return this._state === "error" && !this.retryPending;
  }
  /** Attribute id unless it was created away from or dismissed by a user-triggered create. */
  effectiveScanId() {
    if (this.createdScanId !== "") {
      return this.createdScanId;
    }
    const scanId = this.options.scanId();
    return scanId !== this.dismissedAttributeScanId ? scanId : "";
  }
  hostConnected() {
    this.connected = true;
    if (!this.initialized) {
      this.initialized = true;
      this.start();
      return;
    }
    if (this._state === "loading") {
      this.start();
      return;
    }
    if (this.lastStatus !== "" && isScanInProgress(this.lastStatus)) {
      this.schedulePoll();
    }
  }
  hostDisconnected() {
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
  async reload() {
    this.consecutiveFailures = 0;
    await this.load(false);
  }
  /**
   * Loads the current scan. A `background` load (a poll) keeps the current
   * state — and with it the mounted result or error notice — until it
   * settles; any other load shows the loading state.
   */
  async load(background) {
    const scanId = this.effectiveScanId();
    if (scanId === "") {
      this._result = null;
      this._crawlResult = null;
      this.lastStatus = "";
      this.setState("initial");
      return;
    }
    const signal = this.beginOperation();
    if (!background) {
      this.setState("loading");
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
      let crawl = null;
      if (this.options.withCrawlResult?.() === true && filtered.mode === "crawl") {
        crawl = pageUrlFilter.length === 0 ? filtered : await this.options.service.loadScan(scanId, [], { signal });
        if (signal.aborted) {
          return;
        }
      }
      this._result = filtered;
      this._crawlResult = crawl !== null && crawl.mode === "crawl" ? crawl : null;
      this.consecutiveFailures = 0;
      this.setState("ready");
      this.commitStatus(filtered);
    } catch (error) {
      if (signal.aborted) {
        return;
      }
      this._error = error;
      this.consecutiveFailures += 1;
      this.retryPending = this.lastStatus !== "" && isScanInProgress(this.lastStatus) && this.shouldRetry(error);
      this.setState("error");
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
  shouldRetry(error) {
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
  retryDelay(error) {
    const backoff = Math.min(POLL_DELAY_MS * 2 ** this.consecutiveFailures, MAX_RETRY_DELAY_MS);
    const retryAfter = error instanceof RequestError ? error.retryAfter : null;
    return retryAfter === null ? backoff : Math.max(backoff, Math.min(retryAfter * 1e3, MAX_RETRY_AFTER_MS));
  }
  /**
   * Explicit create (manual trigger). Suppresses the attribute id, then loads
   * the new scan. Rethrows a create failure so the host can surface it; the
   * AI audit rides alongside as an editor choice (never for auto-create).
   */
  async createScan(demand, aiAudit = false) {
    const signal = this.beginOperation();
    let created;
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
  async cancelScan() {
    const scanId = this.effectiveScanId();
    if (scanId === "") {
      return;
    }
    const signal = this.beginOperation();
    let failure = null;
    try {
      await this.options.service.cancelScan(scanId, { signal });
    } catch (error) {
      if (signal.aborted) {
        return;
      }
      failure = error;
    }
    if (this.connected) {
      void this.reload();
    }
    if (failure !== null) {
      throw failure;
    }
  }
  /** Initial entry: load an existing scan, otherwise attempt the auto-create. */
  start() {
    if (!this.connected) {
      return;
    }
    if (this.effectiveScanId() !== "") {
      void this.reload();
    } else {
      void this.ensureScan();
    }
  }
  /** Auto-creates the initial scan at most once — never with the AI audit (cost). */
  async ensureScan() {
    const demand = this.options.demand();
    if (demand === null || this.autoCreateAttempted) {
      this._result = null;
      this._crawlResult = null;
      this.setState("initial");
      return;
    }
    this.autoCreateAttempted = true;
    const signal = this.beginOperation();
    this.setState("loading");
    let created;
    try {
      created = await this.options.service.createScan(demand, false, { signal });
    } catch (error) {
      if (signal.aborted) {
        return;
      }
      this._error = error;
      this.setState("error");
      return;
    }
    if (signal.aborted) {
      return;
    }
    this.adoptCreatedScan(created);
    void this.reload();
  }
  /** Shared state update after any successful create (auto or explicit). */
  adoptCreatedScan(created) {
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
  forgetScan(scanId) {
    if (this.createdScanId === scanId) {
      this.createdScanId = "";
    } else {
      this.dismissedAttributeScanId = scanId;
    }
    this._result = null;
    this._crawlResult = null;
    this.lastStatus = "";
    this.setState("initial");
    this.start();
  }
  /** Detects the transition, re-arms the poll while in progress, and notifies the host. */
  commitStatus(result) {
    const previous = this.lastStatus;
    if (isScanInProgress(result.status)) {
      this.schedulePoll();
    }
    if (this.justCreated) {
      this.justCreated = false;
      this.lastStatus = result.status;
      this.options.onTransition?.(null, result);
      if (previous !== "" && !isScanInProgress(result.status)) {
        this.options.onTransition?.(previous, result);
      }
      return;
    }
    const wasInProgress = previous !== "" && isScanInProgress(previous);
    this.lastStatus = result.status;
    if (wasInProgress && !isScanInProgress(result.status)) {
      this.options.onTransition?.(previous, result);
    }
  }
  schedulePoll(delay = POLL_DELAY_MS) {
    this.clearPoll();
    this.pollTimer = window.setTimeout(() => {
      this.pollTimer = void 0;
      void this.load(true);
    }, delay);
  }
  clearPoll() {
    if (this.pollTimer !== void 0) {
      window.clearTimeout(this.pollTimer);
      this.pollTimer = void 0;
    }
  }
  beginOperation() {
    this.clearPoll();
    this.abortController?.abort();
    this.abortController = new AbortController();
    return this.abortController.signal;
  }
  setState(state) {
    this._state = state;
    if (state !== "error") {
      this._error = null;
      this.retryPending = false;
    }
    this.host.requestUpdate();
  }
}
export {
  ScanSessionController
};
