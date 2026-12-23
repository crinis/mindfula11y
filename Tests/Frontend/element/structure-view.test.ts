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

import type { TemplateResult } from 'lit';
import { html } from 'lit';
import { keyed } from 'lit/directives/keyed.js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The component's runtime-only imports: @typo3/* modules come from the TYPO3
// importmap and don't exist under node_modules, so each is mocked per-file
// (the project convention — no global vitest aliases).
const notificationError = vi.hoisted(() => vi.fn());
const updateField = vi.hoisted(() => vi.fn<(record: unknown, value: string) => Promise<void>>());

vi.mock('@typo3/core/lit-helper.js', () => ({
    lll: (key: string): string => key,
}));
vi.mock('@typo3/backend/notification.js', () => ({
    default: { error: notificationError, success: vi.fn() },
}));
// Side-effect element registrations — the templates only render the tags.
vi.mock('@typo3/backend/element/icon-element.js', () => ({}));
vi.mock('@typo3/backend/element/spinner-element.js', () => ({}));
vi.mock('../../../Resources/Private/Source/service/record-api.js', () => {
    const module = {};
    Reflect.set(
        module,
        'RecordApi',
        class {
            updateField = updateField;
        },
    );
    return module;
});

import { StructureView } from '../../../Resources/Private/Source/element/structure-view/structure-view.js';
import type { StructureError, StructureNodeBase } from '../../../Resources/Private/Source/lib/structure/types.js';
import type { RecordReference } from '../../../Resources/Private/Source/lib/types.js';

interface TestNode extends StructureNodeBase<TestNode> {
    /** Stored value backing the node's select — what `live()` reverts to. */
    value: string;
}

/**
 * Minimal concrete subclass exercising the base class end to end: one row per
 * node carrying the shared value select, busy spinner, issue list and edit
 * link — the same building blocks the heading tree and landmark map use.
 */
class TestStructureView extends StructureView<TestNode> {
    protected override readonly controlSelector: string = '[data-control="value"]';
    protected override readonly emptyLabelKey: string = 'mindfula11y.structure.test.empty';
    protected override readonly labelPrefix: string = 'mindfula11y.structure.test';

    protected override renderNodes(nodes: TestNode[]): TemplateResult {
        return html`<ul>
            ${nodes.map(
                (node) => html`<li data-node-id=${node.id}>
                    ${this.renderValueSelect(node, {
                        id: `value-${node.id}`,
                        className: 'value',
                        ariaLabel: `Value of ${node.id}`,
                        currentValue: node.value,
                        options: { h1: 'Heading 1', h2: 'Heading 2', h3: 'Heading 3' },
                    })}
                    ${this.renderBusySpinner(node)}
                    ${this.hasRecord(node) ? this.renderEditLink(node, node.id) : ''}
                    ${this.renderNodeIssues(node)} ${node.children.length > 0 ? this.renderNodes(node.children) : ''}
                </li>`,
            )}
        </ul>`;
    }
}

if (customElements.get('mindfula11y-test-structure-view') === undefined) {
    customElements.define('mindfula11y-test-structure-view', TestStructureView);
}

/**
 * Re-creates a row whenever its stored value changes, as a re-analysis does
 * when it reshapes a row: the focused select is replaced, so focus drops to
 * the document body.
 */
class RebuildingStructureView extends TestStructureView {
    protected override renderNodes(nodes: TestNode[]): TemplateResult {
        return html`<ul>
            ${nodes.map((node) =>
                keyed(
                    `${node.id}:${node.value}`,
                    html`<li data-node-id=${node.id}>
                        ${this.renderValueSelect(node, {
                            id: `value-${node.id}`,
                            className: 'value',
                            ariaLabel: `Value of ${node.id}`,
                            currentValue: node.value,
                            options: { h1: 'Heading 1', h2: 'Heading 2', h3: 'Heading 3' },
                        })}
                        ${this.hasRecord(node) ? this.renderEditLink(node, node.id) : ''}
                    </li>`,
                ),
            )}
        </ul>`;
    }
}

if (customElements.get('mindfula11y-test-structure-view-rebuilding') === undefined) {
    customElements.define('mindfula11y-test-structure-view-rebuilding', RebuildingStructureView);
}

declare global {
    interface HTMLElementTagNameMap {
        'mindfula11y-test-structure-view': TestStructureView;
        'mindfula11y-test-structure-view-rebuilding': RebuildingStructureView;
    }
}

const makeRecord = (over: Partial<RecordReference> = {}): RecordReference => ({
    tableName: 'tt_content',
    columnName: 'header_type',
    uid: 11,
    editLink: '/edit/tt_content/11',
    ...over,
});

const makeNode = (id: string, over: Partial<TestNode> = {}): TestNode => ({
    id,
    documentOrder: 0,
    record: makeRecord(),
    value: 'h2',
    viewports: ['desktop'],
    errors: [],
    children: [],
    ...over,
});

const makeError = (key: string, nodeId: string | null): StructureError => ({
    key,
    severity: 'moderate',
    nodeId,
    viewports: ['desktop'],
});

const mount = async (
    nodes: TestNode[],
    pageErrors: StructureError[] = [],
    tag:
        | 'mindfula11y-test-structure-view'
        | 'mindfula11y-test-structure-view-rebuilding' = 'mindfula11y-test-structure-view',
): Promise<TestStructureView> => {
    const view = document.createElement(tag);
    view.nodes = nodes;
    view.pageErrors = pageErrors;
    document.body.append(view);
    await view.updateComplete;
    return view;
};

const querySelect = (view: TestStructureView, nodeId: string): HTMLSelectElement => {
    const select = view.renderRoot.querySelector<HTMLSelectElement>(
        `[data-node-id="${nodeId}"] [data-control="value"]`,
    );
    if (select === null) {
        throw new Error(`No value select rendered for node ${nodeId}`);
    }
    return select;
};

/** Simulates a user picking a new option (Lit's `@change` listens on the select itself). */
const changeValue = (select: HTMLSelectElement, value: string): void => {
    select.value = value;
    select.dispatchEvent(new Event('change'));
};

/** Macrotask hop: lets the in-flight save settle and Lit re-render. */
const tick = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 0));

interface DeferredSave {
    resolve: () => void;
    reject: (error: Error) => void;
}

/** Makes the next `updateField` call hang until the test settles it. */
const deferSave = (): DeferredSave => {
    const deferred: DeferredSave = {
        resolve: (): void => undefined,
        reject: (): void => undefined,
    };
    updateField.mockImplementation(
        () =>
            new Promise<void>((resolve, reject) => {
                deferred.resolve = resolve;
                deferred.reject = reject;
            }),
    );
    return deferred;
};

type StructureChangedEvent = HTMLElementEventMap['mindfula11y:structure:changed'];

const captureChangeEvents = (view: TestStructureView): StructureChangedEvent[] => {
    const events: StructureChangedEvent[] = [];
    view.addEventListener('mindfula11y:structure:changed', (event) => events.push(event));
    return events;
};

describe('StructureView', () => {
    beforeEach(() => {
        updateField.mockReset();
        notificationError.mockReset();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.replaceChildren();
    });

    it('persists a changed value through RecordApi and dispatches mindfula11y:structure:changed', async () => {
        updateField.mockResolvedValue(undefined);
        const node = makeNode('n1');
        const view = await mount([node]);
        const events = captureChangeEvents(view);

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();

        expect(updateField).toHaveBeenCalledTimes(1);
        expect(updateField).toHaveBeenCalledWith(node.record, 'h3');
        expect(events).toHaveLength(1);
        const event = events[0];
        expect(event?.bubbles).toBe(true);
        expect(event?.composed).toBe(true);
        expect(event?.detail).toEqual({
            nodeId: 'n1',
            tableName: 'tt_content',
            uid: 11,
            columnName: 'header_type',
            value: 'h3',
        });
    });

    it('saves against the explicit record option instead of node.record when given', async () => {
        updateField.mockResolvedValue(undefined);
        const childTypeRecord = makeRecord({ uid: 42, columnName: 'tx_child_type' });
        class ChildTargetView extends TestStructureView {
            protected override renderNodes(nodes: TestNode[]): TemplateResult {
                return html`<ul>
                    ${nodes.map(
                        (node) => html`<li data-node-id=${node.id}>
                            ${this.renderValueSelect(node, {
                                id: `value-${node.id}`,
                                className: 'value',
                                ariaLabel: `Value of ${node.id}`,
                                currentValue: node.value,
                                options: { h1: 'Heading 1', h2: 'Heading 2' },
                                record: childTypeRecord,
                            })}
                        </li>`,
                    )}
                </ul>`;
            }
        }
        if (customElements.get('mindfula11y-test-structure-view-child') === undefined) {
            customElements.define('mindfula11y-test-structure-view-child', ChildTargetView);
        }
        const view = document.createElement('mindfula11y-test-structure-view-child') as ChildTargetView;
        view.nodes = [makeNode('n1')];
        document.body.append(view);
        await view.updateComplete;
        const events = captureChangeEvents(view);

        changeValue(querySelect(view, 'n1'), 'h1');
        await tick();

        expect(updateField).toHaveBeenCalledWith(childTypeRecord, 'h1');
        expect(events[0]?.detail.uid).toBe(42);
        expect(events[0]?.detail.columnName).toBe('tx_child_type');
    });

    it('does not save when the selected value equals the stored value', async () => {
        const view = await mount([makeNode('n1')]);

        changeValue(querySelect(view, 'n1'), 'h2');
        await tick();

        expect(updateField).not.toHaveBeenCalled();
    });

    it('reverts the select to the stored value via live() and shows the error toast when the save fails', async () => {
        updateField.mockRejectedValue(new Error('DataHandler said no'));
        const view = await mount([makeNode('n1')]);
        const events = captureChangeEvents(view);
        const select = querySelect(view, 'n1');

        changeValue(select, 'h3');
        expect(select.value).toBe('h3');
        await tick();
        await view.updateComplete;

        // busyNodeId resetting in the finally re-renders the row; the live()
        // binding pushes the stored value back into the same select element.
        expect(querySelect(view, 'n1')).toBe(select);
        expect(select.value).toBe('h2');
        expect(events).toHaveLength(0);
        expect(notificationError).toHaveBeenCalledWith(
            'mindfula11y.structure.test.error.store',
            'mindfula11y.structure.test.error.store.description',
        );
    });

    it('ignores a change made while a save is in flight and reverts it on completion', async () => {
        const deferred = deferSave();
        const view = await mount([makeNode('n1')]);
        const events = captureChangeEvents(view);
        const select = querySelect(view, 'n1');

        changeValue(select, 'h3');
        await view.updateComplete;
        // The row shows the busy spinner while the save is pending …
        expect(view.renderRoot.querySelector('typo3-backend-spinner')).not.toBeNull();
        // … and the select stays enabled (disabling would blur keyboard users).
        expect(select.disabled).toBe(false);

        changeValue(select, 'h1');
        await tick();
        expect(updateField).toHaveBeenCalledTimes(1);

        deferred.resolve();
        await tick();
        await view.updateComplete;

        // Only the first change was saved and reported; the dropped second
        // change is visually reverted to the saved value by live().
        expect(events).toHaveLength(1);
        expect(events[0]?.detail.value).toBe('h3');
        expect(select.value).toBe('h3');
        expect(view.renderRoot.querySelector('typo3-backend-spinner')).toBeNull();
    });

    it('saves a change on a different row while another row is mid-save', async () => {
        // The re-entry guard is per node: only the row whose save is in
        // flight drops repeat changes. A concurrent edit on ANOTHER row must
        // persist normally instead of being silently reverted.
        const deferred = deferSave();
        const nodeA = makeNode('n1');
        const nodeB = makeNode('n2', { record: makeRecord({ uid: 22 }) });
        const view = await mount([nodeA, nodeB]);
        const events = captureChangeEvents(view);

        changeValue(querySelect(view, 'n1'), 'h3');
        await view.updateComplete;

        updateField.mockResolvedValue(undefined);
        changeValue(querySelect(view, 'n2'), 'h1');
        await tick();

        expect(updateField).toHaveBeenCalledTimes(2);
        expect(updateField).toHaveBeenLastCalledWith(nodeB.record, 'h1');

        deferred.resolve();
        await tick();
        await view.updateComplete;

        expect(events).toHaveLength(2);
        expect(events.map((event) => event.detail.nodeId).sort()).toEqual(['n1', 'n2']);
        // Each select keeps its saved value until the container delivers
        // refreshed nodes — as it does in production in response to the
        // change events asserted above.
        expect(querySelect(view, 'n1').value).toBe('h3');
        expect(querySelect(view, 'n2').value).toBe('h1');
    });

    it('keeps showing the chosen value through the save and until refreshed nodes arrive', async () => {
        const deferred = deferSave();
        const view = await mount([makeNode('n1')]);
        const select = querySelect(view, 'n1');

        changeValue(select, 'h3');
        await view.updateComplete;
        // The busy re-render must not snap the select back to the old value.
        expect(select.value).toBe('h3');

        deferred.resolve();
        await tick();
        await view.updateComplete;
        expect(select.value).toBe('h3');

        // Changing back before the re-analysis delivered is a real change
        // against the saved value, not a no-op against the stale node.
        updateField.mockResolvedValue(undefined);
        changeValue(select, 'h2');
        await tick();
        expect(updateField).toHaveBeenLastCalledWith(expect.anything(), 'h2');

        // Refreshed nodes are the truth again.
        view.nodes = [makeNode('n1', { value: 'h1' })];
        await view.updateComplete;
        expect(querySelect(view, 'n1').value).toBe('h1');
    });

    it('keeps focus on the saved control when the container delivers new nodes', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')]);
        const select = querySelect(view, 'n1');
        select.focus();

        changeValue(select, 'h3');
        await tick();

        // The container reacts to mindfula11y:structure:changed by
        // re-analyzing and assigning a fresh nodes array.
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n1'));
    });

    it('restores focus to the saved control when the re-render replaced the focused one', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const select = querySelect(view, 'n1');
        select.focus();

        changeValue(select, 'h3');
        await tick();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        // The saved row was rebuilt: its old select is gone, and focus moves
        // to the new one instead of staying lost on the document body.
        expect(select.isConnected).toBe(false);
        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n1'));
    });

    it('leaves focus where the editor moved it while the re-analysis was pending', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const outside = document.createElement('button');
        document.body.append(outside);
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        // Re-analysis takes seconds; the editor moves on meanwhile.
        outside.focus();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(document.activeElement).toBe(outside);
    });

    it('leaves focus on another control of the view the editor moved to', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        querySelect(view, 'n2').focus();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n2'));
    });

    it('does not pull focus back when the editor left it on the page itself', async () => {
        // Clicking a non-focusable spot blurs the select to the body; that is
        // the editor's doing, not the re-render's, so nothing is restored.
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const select = querySelect(view, 'n1');
        select.focus();

        changeValue(select, 'h3');
        await tick();
        document.body.dispatchEvent(new Event('pointerdown', { bubbles: true, composed: true }));
        select.blur();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(document.activeElement).toBe(document.body);
        expect(view.renderRoot.querySelector('[data-highlight]')).toBeNull();
    });

    it('restores focus that was lost without the editor moving on', async () => {
        // Something other than the editor took focus before the re-analysed
        // nodes arrived and left it on the body (e.g. a page's focus() call
        // in the analysis frame, which is then removed).
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const select = querySelect(view, 'n1');
        select.focus();

        changeValue(select, 'h3');
        await tick();
        select.blur();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n1'));
    });

    it('restores focus a removed analysis frame took', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        const frame = document.createElement('iframe');
        frame.tabIndex = -1;
        document.body.append(frame);
        frame.focus();
        frame.remove();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n1'));
    });

    it('does not restore focus after the editor focused an element outside the view', async () => {
        // The outside element is gone by the time the nodes arrive, so focus
        // sits on the body — but the editor moved on, which decides.
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const outside = document.createElement('button');
        document.body.append(outside);
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        outside.focus();
        outside.remove();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(document.activeElement).toBe(document.body);
    });

    it('does not restore focus while the editor works in another frame', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        // Focus left this document (e.g. the page tree in the top frame):
        // no event reaches this document, but it no longer has focus.
        vi.spyOn(document, 'hasFocus').mockReturnValue(false);
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(document.activeElement).toBe(document.body);
    });

    it('restores focus to the control that held it when the save started', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const editLink = view.renderRoot.querySelector<HTMLElement>('[data-node-id="n1"] [data-control="edit"]');
        editLink?.focus();

        // The change lands on the select while the edit link holds focus.
        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(
            view.renderRoot.querySelector('[data-node-id="n1"] [data-control="edit"]'),
        );
    });

    it('restores focus to the control the editor moved to inside the view', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        // The editor tabs on to the next row; the re-analysis then rebuilds
        // that row too, dropping focus to the body.
        view.renderRoot.querySelector<HTMLElement>('[data-node-id="n2"] [data-control="edit"]')?.focus();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2', { value: 'h1' })];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(
            view.renderRoot.querySelector('[data-node-id="n2"] [data-control="edit"]'),
        );
    });

    it('restores focus once the editor came back into the view after leaving it', async () => {
        updateField.mockResolvedValue(undefined);
        const view = await mount([makeNode('n1'), makeNode('n2')], [], 'mindfula11y-test-structure-view-rebuilding');
        const outside = document.createElement('button');
        document.body.append(outside);
        querySelect(view, 'n1').focus();

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        outside.focus();
        view.renderRoot.querySelector<HTMLElement>('[data-node-id="n2"] [data-control="edit"]')?.focus();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2', { value: 'h1' })];
        await view.updateComplete;

        expect(view.shadowRoot?.activeElement).toBe(
            view.renderRoot.querySelector('[data-node-id="n2"] [data-control="edit"]'),
        );
    });

    it('stops watching for the editor once the restore resolved and when disconnected', async () => {
        updateField.mockResolvedValue(undefined);
        const removeListener = vi.spyOn(document, 'removeEventListener');
        const view = await mount([makeNode('n1'), makeNode('n2')]);

        changeValue(querySelect(view, 'n1'), 'h3');
        await tick();
        view.nodes = [makeNode('n1', { value: 'h3' }), makeNode('n2')];
        await view.updateComplete;

        const removedTypes = (): string[] => removeListener.mock.calls.map(([type]) => type);
        expect(removedTypes()).toEqual(expect.arrayContaining(['pointerdown', 'focusin']));

        removeListener.mockClear();
        changeValue(querySelect(view, 'n2'), 'h3');
        await tick();
        view.remove();

        expect(removedTypes()).toEqual(expect.arrayContaining(['pointerdown', 'focusin']));
    });

    it('focusControl focuses the row control and flashes the highlight', async () => {
        const view = await mount([makeNode('n1'), makeNode('n2')]);

        view.focusControl('n2');

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n2'));
        const row = view.renderRoot.querySelector('[data-node-id="n2"]');
        expect(row?.hasAttribute('data-highlight')).toBe(true);
    });

    it('focusFirstIssue focuses the page-level issue message for a page-scope error', async () => {
        const pageError = makeError('mindfula11y.structure.test.error.missingH1', null);
        const view = await mount([makeNode('n1')], [pageError]);

        view.focusFirstIssue(pageError.key);

        const issue = view.renderRoot.querySelector<HTMLElement>('[data-scope="page"]');
        expect(issue).not.toBeNull();
        expect(view.shadowRoot?.activeElement).toBe(issue);
    });

    it('focusFirstIssue focuses the control of the (nested) node carrying the error', async () => {
        const errorKey = 'mindfula11y.structure.test.error.skippedLevel';
        const child = makeNode('n1-child', { errors: [makeError(errorKey, 'n1-child')] });
        const view = await mount([makeNode('n1', { children: [child] })]);

        view.focusFirstIssue(errorKey);

        expect(view.shadowRoot?.activeElement).toBe(querySelect(view, 'n1-child'));
    });
});
