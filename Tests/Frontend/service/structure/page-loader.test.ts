/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

// @vitest-environment happy-dom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { StructureAnalysisError } from '../../../../Resources/Private/Source/lib/structure/error.js';
import { STRUCTURE_ANALYSIS_PROTOCOL } from '../../../../Resources/Private/Source/lib/structure/protocol.js';
import type { StructureAnalysisTicket } from '../../../../Resources/Private/Source/service/structure/api.js';
import { RenderedPageLoader } from '../../../../Resources/Private/Source/service/structure/page-loader.js';

const REQUEST_ID = '0123456789abcdef0123456789abcdef';

const createLoader = (url: string = window.location.href): RenderedPageLoader => {
    const service = {
        issueTicket: async (): Promise<StructureAnalysisTicket> => ({
            url,
            requestId: REQUEST_ID,
        }),
        enrich: async (): Promise<undefined> => undefined,
    };
    return new RenderedPageLoader(service);
};

/**
 * Extracts the runner-side port handed to the frame's `initialize` handshake
 * — `window.postMessage`'s DOM typings don't model the transfer list, so the
 * spy's recorded arguments need a manual cast to reach it.
 */
const transferredPort = (spy: { mock: { calls: unknown[][] } }): MessagePort => {
    const [, , transfer] = spy.mock.calls[0] as [unknown, string, MessagePort[]];
    return transfer[0] as MessagePort;
};

describe('RenderedPageLoader', () => {
    beforeEach(() => {
        document.body.replaceChildren();
        // Setting `src` would make happy-dom navigate the frame for real —
        // network requests (NetworkError/AbortError noise, and a dependence on
        // whatever answers on its default origin). The suite drives the
        // protocol by dispatching load/message events itself, and the
        // about:blank document happy-dom attaches on insertion already gives
        // every frame its `contentWindow`; happy-dom's `disableIframePageLoading`
        // setting is no alternative, as it also fails that about:blank load.
        vi.spyOn(HTMLIFrameElement.prototype, 'src', 'set').mockImplementation(() => undefined);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('removes its iframe and rejects when rendering is aborted', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        controller.abort();

        await expect(loading).rejects.toMatchObject({ name: 'AbortError' });
        expect(document.querySelector('[data-structure-analysis-frame]')).toBeNull();
    });

    it('rejects with a timeout error when no ready message arrives within LOAD_TIMEOUT', async () => {
        vi.useFakeTimers();
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        // Attach the rejection assertion before advancing the fake clock so the
        // promise never has an instant without a handler once the timer fires.
        const assertion = expect(loading).rejects.toMatchObject({
            code: 'timeout',
            message: expect.stringContaining('Timed out'),
        });

        await vi.advanceTimersByTimeAsync(15_000);

        await assertion;
        expect(document.querySelector('[data-structure-analysis-frame]')).toBeNull();
    });

    it('rejects with a framing error when the frame loads without ever handshaking', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('network unreachable')));
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({ code: 'framing' });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000);

        await assertion;
    });

    it('rejects with an analysis error when the runner reports a non-HTTP failure', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: REQUEST_ID },
            }),
        );
        const port2 = transferredPort(postMessageSpy);

        port2.postMessage({
            protocol: STRUCTURE_ANALYSIS_PROTOCOL,
            type: 'error',
            requestId: REQUEST_ID,
            code: 'analysis',
            message: 'The isolated runner crashed while walking the DOM.',
        });

        await expect(loading).rejects.toMatchObject({
            code: 'analysis',
            message: 'The isolated runner crashed while walking the DOM.',
        });
    });

    it('rejects with an HTTP error carrying the reported status when the rendered page returned an error status', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: REQUEST_ID },
            }),
        );
        const port2 = transferredPort(postMessageSpy);

        port2.postMessage({
            protocol: STRUCTURE_ANALYSIS_PROTOCOL,
            type: 'error',
            requestId: REQUEST_ID,
            code: 'http',
            status: 404,
        });

        await expect(loading).rejects.toBeInstanceOf(StructureAnalysisError);
        await expect(loading).rejects.toMatchObject({ code: 'http', status: 404 });
    });

    it('reports a redirect status as its own failure, apart from a failed render', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: REQUEST_ID },
            }),
        );
        const port2 = transferredPort(postMessageSpy);

        // A shortcut page: the ticketed request answers with the redirect's
        // status on an empty document instead of following it.
        port2.postMessage({
            protocol: STRUCTURE_ANALYSIS_PROTOCOL,
            type: 'error',
            requestId: REQUEST_ID,
            code: 'http',
            status: 307,
        });

        await expect(loading).rejects.toMatchObject({ code: 'redirect', status: 307 });
    });

    it('rejects with a payload error when an addressed result fails validation', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: REQUEST_ID },
            }),
        );
        const port2 = transferredPort(postMessageSpy);

        port2.postMessage({
            protocol: STRUCTURE_ANALYSIS_PROTOCOL,
            type: 'result',
            requestId: REQUEST_ID,
            viewport: 'mobile',
            headings: 'not-an-analysis',
            landmarks: null,
        });

        await expect(loading).rejects.toMatchObject({ code: 'payload' });
    });

    it('stops reacting to ready messages once the caller aborts', async () => {
        // A spy on window.removeEventListener cannot observe this: under
        // vitest-environment-happy-dom, AbortSignal-driven `{ signal }`
        // removal runs against happy-dom's internal window instance, not the
        // globalThis-proxied object `vi.spyOn` patches, so the spy never
        // fires even though the removal itself is real (verified by a
        // standalone repro against happy-dom directly). Assert the
        // observable behavior instead: a ready message dispatched right
        // after abort — while the frame (and its identity check) are still
        // intact — must have no effect.
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        controller.abort();
        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: REQUEST_ID },
            }),
        );
        expect(postMessageSpy).not.toHaveBeenCalled();

        await expect(loading).rejects.toMatchObject({ name: 'AbortError' });
    });

    it('ignores a ready message addressed to a different requestId', async () => {
        const controller = new AbortController();
        const loader = createLoader();
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await Promise.resolve();
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const contentWindow = frame.contentWindow as Window;
        const postMessageSpy = vi.spyOn(contentWindow, 'postMessage');

        window.dispatchEvent(
            new MessageEvent('message', {
                source: contentWindow,
                data: { protocol: STRUCTURE_ANALYSIS_PROTOCOL, type: 'ready', requestId: 'not-the-real-request-id' },
            }),
        );

        expect(postMessageSpy).not.toHaveBeenCalled();

        controller.abort();
        await expect(loading).rejects.toMatchObject({ name: 'AbortError' });
    });

    it('upgrades a same-origin framing failure to an auth error when the page answers 401', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockResolvedValue({ status: 401 } as Response);
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();
        const loader = createLoader(`${window.location.origin}/protected?mindfula11y_structure_ticket=tok`);
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({
            code: 'auth',
            status: 401,
            pageUrl: `${window.location.origin}/protected`,
        });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000);

        await assertion;
        expect(fetchMock).toHaveBeenCalledWith(
            `${window.location.origin}/protected`,
            expect.objectContaining({ credentials: 'include', redirect: 'follow', cache: 'no-store' }),
        );
    });

    it('keeps the framing diagnosis when the same-origin probe answers without an auth challenge', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ status: 200 } as Response));
        const controller = new AbortController();
        const loader = createLoader(`${window.location.origin}/refuses-framing?mindfula11y_structure_ticket=tok`);
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({
            code: 'framing',
            pageUrl: `${window.location.origin}/refuses-framing`,
        });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000);

        await assertion;
    });

    it('falls back to the framing diagnosis when the same-origin probe hangs, aborting the request', async () => {
        vi.useFakeTimers();
        // AbortSignal.timeout runs on the platform's internal clock, which
        // vitest's fake timers do not drive — re-implement it on the mocked
        // setTimeout so advanceTimersByTimeAsync controls the probe bound.
        vi.spyOn(AbortSignal, 'timeout').mockImplementation((ms: number): AbortSignal => {
            const timeoutController = new AbortController();
            setTimeout(() => timeoutController.abort(new DOMException('signal timed out', 'TimeoutError')), ms);
            return timeoutController.signal;
        });
        // Model real fetch's abort contract: the request never completes on
        // its own but rejects once its signal aborts — the probe timeout
        // cancels the request itself instead of merely racing past it.
        const fetchMock = vi.fn().mockImplementation(
            (_url: string, init?: RequestInit): Promise<Response> =>
                new Promise((_resolve, reject) => {
                    init?.signal?.addEventListener('abort', () =>
                        reject(init.signal?.reason ?? new DOMException('aborted', 'AbortError')),
                    );
                }),
        );
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();
        const loader = createLoader(`${window.location.origin}/hangs?mindfula11y_structure_ticket=tok`);
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({
            code: 'framing',
            pageUrl: `${window.location.origin}/hangs`,
        });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000); // grace expires, probe starts
        const probeSignal = (fetchMock.mock.calls[0]?.[1] as RequestInit | undefined)?.signal;
        expect(probeSignal?.aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(2_000); // probe bound expires

        await assertion;
        // The timer winning the race must cancel the underlying request: once
        // the task settles into its error state nothing aborts the run's
        // signal anymore, so a leaked probe would stall until the server
        // closes it — accumulating across retries.
        expect(probeSignal?.aborted).toBe(true);
    });

    it('cancels a still-pending probe when the outer load is aborted', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockReturnValue(new Promise(() => {}));
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();
        const loader = createLoader(`${window.location.origin}/hangs?mindfula11y_structure_ticket=tok`);
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({ name: 'AbortError' });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000); // grace expires, probe starts
        controller.abort();
        await assertion;

        const probeSignal = (fetchMock.mock.calls[0]?.[1] as RequestInit | undefined)?.signal;
        expect(probeSignal?.aborted).toBe(true);
    });

    it('keeps the framing diagnosis for cross-origin pages and never probes them', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();
        const loader = createLoader('https://frontend.example/page?mindfula11y_structure_ticket=tok');
        const loading = loader.load('mobile', document.body, controller.signal, {
            pageId: 1,
            languageId: 0,
            headings: true,
            landmarks: true,
        });
        await vi.advanceTimersByTimeAsync(0);
        const frame = document.querySelector('[data-structure-analysis-frame]') as HTMLIFrameElement;
        const assertion = expect(loading).rejects.toMatchObject({
            code: 'framing',
            pageUrl: 'https://frontend.example/page',
        });

        frame.dispatchEvent(new Event('load'));
        await vi.advanceTimersByTimeAsync(2_000);

        await assertion;
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
