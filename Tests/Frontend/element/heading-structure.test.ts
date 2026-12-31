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

import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@typo3/core/lit-helper.js', () => ({
    lll: (key: string, ...args: unknown[]): string => (args.length > 0 ? `${key}: ${args.join(', ')}` : key),
}));
vi.mock('@typo3/backend/notification.js', () => ({
    default: { error: vi.fn(), success: vi.fn() },
}));
vi.mock('@typo3/backend/element/icon-element.js', () => ({}));
vi.mock('@typo3/backend/element/spinner-element.js', () => ({}));

import type { HeadingStructure } from '../../../Resources/Private/Source/element/heading-structure/heading-structure.js';
import '../../../Resources/Private/Source/element/heading-structure/heading-structure.js';
import type { HeadingNode, StructureError } from '../../../Resources/Private/Source/lib/structure/types.js';
import type { RecordReference } from '../../../Resources/Private/Source/lib/types.js';

const makeError = (key: string, nodeId: string | null): StructureError => ({
    key,
    severity: 'moderate',
    nodeId,
    viewports: ['desktop'],
});

const makeNode = (id: string, over: Partial<HeadingNode> = {}): HeadingNode => ({
    id,
    documentOrder: 0,
    kind: 'heading',
    level: 2,
    label: 'Section',
    availableTypes: {},
    availableChildTypes: {},
    record: null,
    childTypeRecord: null,
    relationId: '',
    relation: null,
    skippedLevels: 0,
    viewports: ['desktop'],
    errors: [],
    children: [],
    ...over,
});

const makeRecord = (columnName: string): RecordReference => ({
    tableName: 'tt_content',
    columnName,
    uid: 1,
    editLink: '/edit/1',
    storedValue: 'h2',
});

const mount = async (nodes: HeadingNode[], pageErrors: StructureError[] = []): Promise<HeadingStructure> => {
    const view = document.createElement('mindfula11y-heading-structure');
    view.nodes = nodes;
    view.pageErrors = pageErrors;
    document.body.append(view);
    await view.updateComplete;
    return view;
};

describe('HeadingStructure', () => {
    afterEach(() => {
        document.body.replaceChildren();
    });

    it('renders page-level findings as issue rows inside the heading list', async () => {
        const pageError = makeError('mindfula11y.structure.headings.error.missingH1', null);
        const view = await mount([makeNode('heading-1')], [pageError]);

        const issue = view.renderRoot.querySelector<HTMLElement>('[data-scope="page"]');

        expect(issue).not.toBeNull();
        expect(issue?.closest('li[data-issue-kind="page"]')?.parentElement?.matches('ol.tree')).toBe(true);
        expect(view.renderRoot.querySelector('.view > [data-scope="page"]')).toBeNull();
    });

    it('shows a page-level finding of a page without any heading', async () => {
        // A page without headings has no list to place the missing-h1 finding
        // in; it must still be shown, and be the jump target of its summary.
        const pageError = makeError('mindfula11y.structure.headings.error.missingH1', null);
        const view = await mount([], [pageError]);

        const issue = view.renderRoot.querySelector<HTMLElement>('[data-scope="page"]');

        expect(issue?.textContent).toContain('mindfula11y.structure.headings.error.missingH1');
        expect(view.renderRoot.querySelector('.empty')).not.toBeNull();
    });

    it('tells rows without a text of their own apart by what their record is', async () => {
        // Three elements without a heading used to read alike, with nothing
        // but their edit links to tell them apart.
        const view = await mount([
            makeNode('own-record', {
                kind: 'container',
                label: '',
                record: { ...makeRecord('tx_mindfula11y_headingtype'), label: 'Accordion – FAQ' },
            }),
            makeNode('child-record', {
                kind: 'container',
                label: '',
                childTypeRecord: { ...makeRecord('tx_mindfula11y_childheadingtype'), label: 'Tiles' },
            }),
            makeNode('unknown', { kind: 'container', label: '' }),
            makeNode('empty-heading', { label: '', record: { ...makeRecord('header_layout'), label: 'Text – Intro' } }),
        ]);

        const text = (nodeId: string): string =>
            view.renderRoot
                .querySelector(`[data-node-id="${nodeId}"] .text`)
                ?.textContent?.replace(/\s+/g, ' ')
                .trim() ?? '';

        const placeholder = 'mindfula11y.structure.headings.container';
        expect(text('own-record').startsWith(`${placeholder}: Accordion – FAQ`)).toBe(true);
        expect(text('child-record').startsWith(`${placeholder}: Tiles`)).toBe(true);
        expect(text('unknown').startsWith(placeholder)).toBe(true);
        expect(text('unknown')).not.toContain(`${placeholder}: `);
        expect(text('empty-heading')).toBe('mindfula11y.structure.headings.unlabeled: Text – Intro');
    });

    it('renders no meta cell for a row with neither a layout badge nor an action', async () => {
        // The cell is a grid item: left empty it still takes a gap of the
        // row, which a heading found in both layouts and not editable here
        // (written in a text field, say) would show as stray space.
        const view = await mount([
            makeNode('plain', { viewports: ['mobile', 'desktop'] }),
            makeNode('one-layout', { viewports: ['mobile'] }),
            makeNode('editable', { viewports: ['mobile', 'desktop'], record: makeRecord('header_layout') }),
        ]);

        const meta = (nodeId: string): Element | null =>
            view.renderRoot.querySelector(`[data-node-id="${nodeId}"] > .meta`);

        expect(meta('plain')).toBeNull();
        expect(meta('one-layout')?.querySelector('.viewports')).not.toBeNull();
        expect(meta('editable')?.querySelector('a[data-control="edit"]')).not.toBeNull();
        expect(meta('editable')?.querySelector('.viewports')).toBeNull();
    });

    /** The decorative lanes of a list item, an empty lane (nothing drawn) reading as 'none'. */
    const laneStates = (node: HTMLElement): string[] =>
        Array.from(node.querySelectorAll(':scope > [aria-hidden="true"] > *')).map(
            (lane) => lane.getAttribute('data-line') ?? 'none',
        );

    it('gives every row its indent and one decorative lane per crossed depth, plus a drop lane when it has children', async () => {
        const view = await mount([
            makeNode('h1', {
                level: 1,
                children: [
                    makeNode('h2a', { level: 2, children: [makeNode('h3', { level: 3 })] }),
                    makeNode('h2b', { level: 2 }),
                ],
            }),
        ]);

        const rows = Array.from(view.renderRoot.querySelectorAll<HTMLElement>('li.node')).map((node) => ({
            indent: node.style.getPropertyValue('--mindfula11y-heading-structure-indent'),
            lanes: laneStates(node),
        }));

        // The list is flat, so the tree lines are computed per row: the h1's
        // rail passes the h3 to reach h2b, and h2b is the h1's last child.
        expect(rows).toEqual([
            { indent: '0', lanes: ['root'] },
            { indent: '1', lanes: ['branch', 'drop'] },
            { indent: '2', lanes: ['pass', 'last'] },
            { indent: '1', lanes: ['last'] },
        ]);
    });

    it('draws no lines for a heading placed before the h1, and none for a page-level issue row', async () => {
        const pageError = makeError('mindfula11y.structure.headings.error.missingH1', 'page');
        const view = await mount([makeNode('region-label', { level: 2 }), makeNode('h1', { level: 1 })], [pageError]);

        const rows = Array.from(view.renderRoot.querySelectorAll<HTMLElement>('li.node')).map((node) => ({
            kind: node.getAttribute('data-issue-kind'),
            lanes: laneStates(node),
        }));

        // A pre-h1 heading is inset by its level but hangs off nothing; the
        // page issue row precedes the tree and takes no part in it.
        expect(rows).toEqual([
            { kind: 'page', lanes: [] },
            { kind: null, lanes: ['none'] },
            { kind: null, lanes: [] },
        ]);
    });

    it('draws a missing-level placeholder as the parent its skipping heading hangs off', async () => {
        const view = await mount([
            makeNode('h1', { level: 1, children: [makeNode('h3', { level: 3, skippedLevels: 1 })] }),
        ]);

        const rows = Array.from(view.renderRoot.querySelectorAll<HTMLElement>('li.node')).map((node) => ({
            kind: node.getAttribute('data-issue-kind'),
            lanes: laneStates(node),
        }));

        expect(rows).toEqual([
            { kind: null, lanes: ['root'] },
            { kind: 'missing-level', lanes: ['last', 'drop'] },
            { kind: null, lanes: ['none', 'last'] },
        ]);
    });

    it('starts the line at the chip of a parent heading that hangs off nothing', async () => {
        // An outline opening at h2: the h2 has children but no h1 row above it
        // to branch off, so its line starts at its own chip (root lane).
        const view = await mount([makeNode('h2', { level: 2, children: [makeNode('h3', { level: 3 })] })]);

        const rows = Array.from(view.renderRoot.querySelectorAll<HTMLElement>('li.node')).map((node) =>
            laneStates(node),
        );

        expect(rows).toEqual([
            ['none', 'root'],
            ['none', 'last'],
        ]);
    });

    it('keeps node findings inside their affected list item', async () => {
        const nodeError = makeError('mindfula11y.structure.headings.error.emptyHeadings', 'heading-1');
        const view = await mount([makeNode('heading-1', { errors: [nodeError] })]);

        const issue = view.renderRoot.querySelector<HTMLElement>('[data-scope="node"]');

        expect(issue?.closest('.row-issues')?.parentElement?.matches('.row')).toBe(true);
        expect(issue?.closest('li.node')).not.toBeNull();
    });

    it('notes a container that anchors no headings, and drops the note once one derives from it', async () => {
        const container = (): HeadingNode =>
            makeNode('container-1', { kind: 'container', label: '', relationId: 'rel-container' });
        const noteTexts = (view: HeadingStructure): string[] =>
            Array.from(view.renderRoot.querySelectorAll('[data-node-id="container-1"] .text .note')).map(
                (note) => note.textContent ?? '',
            );

        const alone = await mount([container()]);
        const aloneText = alone.renderRoot.querySelector('[data-node-id="container-1"] .text');
        expect(aloneText?.hasAttribute('data-empty')).toBe(true);
        expect(noteTexts(alone)).toEqual([
            'mindfula11y.structure.headings.notInStructure',
            'mindfula11y.structure.headings.container.empty',
        ]);
        document.body.replaceChildren();

        const anchored = await mount([
            container(),
            makeNode('heading-1', {
                level: 3,
                relation: { kind: 'ancestor', targetRelationId: 'rel-container' },
            }),
        ]);
        // The shared non-heading state note stays; only the anchors-nothing
        // hint disappears once a heading derives from the container.
        expect(noteTexts(anchored)).toEqual(['mindfula11y.structure.headings.notInStructure']);
    });

    it('renders a demoted element as an editable row whose state note is announced with the select', async () => {
        const view = await mount([
            makeNode('demoted-1', {
                kind: 'demoted',
                level: 0,
                label: 'Former heading',
                record: {
                    tableName: 'tt_content',
                    columnName: 'tx_mindfula11y_headingtype',
                    uid: 1,
                    editLink: '/edit/1',
                    storedValue: 'p',
                },
                availableTypes: { h2: 'H2', p: 'Paragraph — not a heading' },
            }),
        ]);

        const row = view.renderRoot.querySelector<HTMLElement>('[data-node-id="demoted-1"]');
        expect(row?.hasAttribute('data-demoted')).toBe(true);
        const text = row?.querySelector('.text');
        // The demoted state rides on text: the label keeps its normal styling
        // and the note reads in the row's flow for screen-reader users.
        expect(text?.hasAttribute('data-empty')).toBe(false);
        expect(text?.textContent).toContain('Former heading');
        const note = text?.querySelector('.note');
        expect(note?.id).toBe('structure-note-demoted-1');
        expect(note?.textContent).toContain('mindfula11y.structure.headings.notInStructure');
        // The select announces the note too, and its value ("Paragraph — not a
        // heading") names the state; changing it promotes right from the module.
        const select = row?.querySelector<HTMLSelectElement>('select.level');
        expect(select?.getAttribute('aria-describedby')).toBe('structure-note-demoted-1');
        expect(select?.value).toBe('p');
    });

    it('composes the container note with finding cues in the level select description', async () => {
        const containerError = makeError('mindfula11y.structure.headings.error.skippedLevel', 'container-1');
        const view = await mount([
            makeNode('container-1', {
                kind: 'container',
                label: '',
                level: 2,
                relationId: 'rel-container',
                record: {
                    tableName: 'tt_content',
                    columnName: 'tx_mindfula11y_headingtype',
                    uid: 1,
                    editLink: '/edit/1',
                    storedValue: 'h2',
                },
                availableTypes: { h2: 'H2' },
                errors: [containerError],
            }),
        ]);

        const select = view.renderRoot.querySelector('[data-node-id="container-1"] select.level');
        expect(select?.getAttribute('aria-describedby')).toBe('structure-note-container-1 issue-container-1');
    });

    it('shows the stored type label on a read-only demoted chip instead of a bare dash', async () => {
        const view = await mount([
            makeNode('demoted-1', {
                kind: 'demoted',
                level: 0,
                label: 'Former heading',
                record: {
                    tableName: 'tt_content',
                    columnName: 'tx_mindfula11y_headingtype',
                    uid: 1,
                    editLink: '',
                    storedValue: 'p',
                },
            }),
        ]);

        const chip = view.renderRoot.querySelector('[data-node-id="demoted-1"] .level[data-locked]');
        expect(chip?.textContent).toContain('mindfula11y.structure.headings.level.p');
    });

    it('names the rendered type on a record-less relation-derived demoted row', async () => {
        // Derived descendants/siblings carry no record coordinates; the type
        // preserved from the demoted discriminator must label the chip.
        const view = await mount([
            makeNode('demoted-1', {
                kind: 'demoted',
                level: 0,
                label: 'Derived paragraph',
                nonHeadingType: 'p',
                relation: { kind: 'ancestor', targetRelationId: 'absent' },
            }),
        ]);

        const chip = view.renderRoot.querySelector('[data-node-id="demoted-1"] .level[data-relation]');
        expect(chip?.textContent).toContain('mindfula11y.structure.headings.level.p');
        expect(chip?.textContent).not.toContain('—');
    });

    it('keeps the empty note on an earlier duplicate publisher that nothing resolves to', async () => {
        // Relations bind to the nearest preceding publisher of a duplicated id
        // (shortcut records): the deriving heading after the second container
        // anchors that occurrence only, so the first still reports itself empty.
        const container = (id: string, documentOrder: number): HeadingNode =>
            makeNode(id, { kind: 'container', label: '', relationId: 'dup', documentOrder });
        const view = await mount([
            container('container-1', 0),
            container('container-2', 1),
            makeNode('heading-1', {
                documentOrder: 2,
                level: 3,
                relation: { kind: 'ancestor', targetRelationId: 'dup' },
            }),
        ]);

        const notes = (nodeId: string): string[] =>
            Array.from(view.renderRoot.querySelectorAll(`[data-node-id="${nodeId}"] .text .note`)).map(
                (note) => note.textContent ?? '',
            );
        expect(notes('container-1')).toContain('mindfula11y.structure.headings.container.empty');
        expect(notes('container-2')).not.toContain('mindfula11y.structure.headings.container.empty');
    });

    it('uses the shared issue component for missing levels and hidden-container errors', async () => {
        const skippedError = makeError('mindfula11y.structure.headings.error.skippedLevel', 'heading-1');
        const containerError = makeError('mindfula11y.structure.headings.error.skippedLevel', 'container-1');
        const view = await mount([
            makeNode('heading-1', { level: 3, skippedLevels: 1, errors: [skippedError] }),
            makeNode('container-1', {
                kind: 'container',
                level: 2,
                label: '',
                errors: [containerError],
            }),
        ]);

        const missingLevelIssue = view.renderRoot.querySelector(
            '[data-issue-kind="missing-level"] .row-issues > .notice.issue',
        );
        const containerIssue = view.renderRoot.querySelector(
            '[data-node-id="container-1"] .row-issues > .notice.issue',
        );

        expect(missingLevelIssue).not.toBeNull();
        expect(containerIssue).not.toBeNull();
        expect(missingLevelIssue?.getAttribute('data-state')).toBe(containerIssue?.getAttribute('data-state'));
        expect(missingLevelIssue?.getAttribute('data-variant')).toBe(containerIssue?.getAttribute('data-variant'));
        expect(missingLevelIssue?.textContent).toContain('mindfula11y.structure.headings.error.skippedLevel.inline: 2');
        expect(missingLevelIssue?.querySelector('.viewports')).not.toBeNull();
        expect(view.renderRoot.querySelector('[data-issue-kind="missing-level"] [data-missing]')).toBeNull();
    });

    it('keeps a skipped level in the row when it exists at one viewport only and no placeholder shows it', async () => {
        // h2 is hidden at mobile width: the merged tree places the h3 under
        // the (desktop) h2 with no level missing, but mobile still skips one.
        const mobileSkip: StructureError = {
            ...makeError('mindfula11y.structure.headings.error.skippedLevel', 'h3'),
            viewports: ['mobile'],
        };
        const view = await mount([
            makeNode('h1', {
                level: 1,
                children: [makeNode('h2', { children: [makeNode('h3', { level: 3, errors: [mobileSkip] })] })],
            }),
        ]);

        expect(view.renderRoot.querySelector('[data-issue-kind="missing-level"]')).toBeNull();
        const issue = view.renderRoot.querySelector('[data-node-id="h3"] .row-issues > .notice.issue');
        expect(issue?.textContent).toContain('mindfula11y.structure.headings.error.skippedLevel');
    });

    it('renders ancestor and sibling levels as explicitly inherited instead of locally editable', async () => {
        const source = makeNode('source', {
            relationId: 'source',
            record: makeRecord('header_layout'),
            availableTypes: { h2: 'H2' },
        });
        const descendant = makeNode('descendant', {
            level: 3,
            relation: { kind: 'ancestor', targetRelationId: 'source' },
            // Even unexpected local metadata must not turn a derived level into a select.
            record: makeRecord('header_layout'),
            availableTypes: { h3: 'H3' },
        });
        const sibling = makeNode('sibling', {
            relation: { kind: 'sibling', targetRelationId: 'source' },
        });
        const view = await mount([source, descendant, sibling]);

        for (const [kind, labelKey] of [
            ['ancestor', 'mindfula11y.structure.headings.relation.descendant'],
            ['sibling', 'mindfula11y.structure.headings.relation.sibling'],
        ] as const) {
            const control = view.renderRoot.querySelector<HTMLElement>(`[data-relation-kind="${kind}"]`);

            expect(control?.tagName).toBe('BUTTON');
            expect(control?.querySelector('select')).toBeNull();
            // The chip shows only the level and an icon; core renders icons
            // aria-hidden, so the source of the level and the jump affordance
            // have to reach screen readers as text.
            expect(control?.querySelector('typo3-backend-icon')?.getAttribute('aria-hidden')).toBe('true');
            const srOnly = control?.querySelector('.sr-only')?.textContent ?? '';
            expect(srOnly).toContain(labelKey);
            expect(srOnly).toContain('mindfula11y.structure.headings.relation.jump');
            // ...and none of it is visible chip text.
            expect(control?.querySelector('.relation-label')).toBeNull();
            expect(control?.getAttribute('aria-label')).toBeNull();
        }
    });

    it('jumps descendants to the headings-inside control and siblings to the source level', async () => {
        const source = makeNode('source', {
            relationId: 'source',
            record: makeRecord('header_layout'),
            availableTypes: { h2: 'H2' },
            childTypeRecord: makeRecord('tx_mindfula11y_childheadingtype'),
            availableChildTypes: { h3: 'H3' },
        });
        const descendant = makeNode('descendant', {
            level: 3,
            relation: { kind: 'ancestor', targetRelationId: 'source' },
        });
        const sibling = makeNode('sibling', {
            relation: { kind: 'sibling', targetRelationId: 'source' },
        });
        const view = await mount([source, descendant, sibling]);
        const levelControl = view.renderRoot.querySelector<HTMLElement>(
            '[data-node-id="source"] [data-control="level"]',
        );
        const childLevelControl = view.renderRoot.querySelector<HTMLElement>(
            '[data-node-id="source"] [data-control="child-level"]',
        );
        const levelFocus = vi.spyOn(levelControl as HTMLElement, 'focus');
        const childLevelFocus = vi.spyOn(childLevelControl as HTMLElement, 'focus');

        view.renderRoot.querySelector<HTMLElement>('[data-relation-kind="ancestor"]')?.click();
        expect(childLevelFocus).toHaveBeenCalledOnce();
        expect(levelFocus).not.toHaveBeenCalled();

        view.renderRoot.querySelector<HTMLElement>('[data-relation-kind="sibling"]')?.click();
        expect(levelFocus).toHaveBeenCalledOnce();
    });

    it('focuses a labelled native list item when the relation source has no available control', async () => {
        const source = makeNode('source', {
            label: 'Source heading',
            relationId: 'source',
        });
        const descendant = makeNode('descendant', {
            level: 3,
            relation: { kind: 'ancestor', targetRelationId: 'source' },
        });
        const view = await mount([source, descendant]);
        const sourceRow = view.renderRoot.querySelector<HTMLElement>('[data-node-id="source"]');
        const sourceItem = sourceRow?.closest<HTMLElement>('li') ?? null;
        const itemFocus = vi.spyOn(sourceItem as HTMLElement, 'focus');
        const rowFocus = vi.spyOn(sourceRow as HTMLElement, 'focus');

        view.renderRoot.querySelector<HTMLElement>('[data-relation-kind="ancestor"]')?.click();

        const labelId = sourceItem?.getAttribute('aria-labelledby') ?? '';
        const label = view.renderRoot.querySelector<HTMLElement>(`#${CSS.escape(labelId)}`);
        expect(sourceItem?.tagName).toBe('LI');
        expect(itemFocus).toHaveBeenCalledOnce();
        expect(rowFocus).not.toHaveBeenCalled();
        expect(sourceItem?.getAttribute('tabindex')).toBe('-1');
        expect(labelId).toBe('heading-row-label-source');
        expect(label?.textContent).toContain('mindfula11y.structure.headings.level.h2');
        expect(label?.textContent).toContain('Source heading');
        expect(label?.textContent).toContain('mindfula11y.structure.headings.edit.locked');

        sourceItem?.dispatchEvent(new Event('blur'));
        expect(sourceItem?.getAttribute('tabindex')).toBeNull();
        expect(sourceItem?.getAttribute('aria-labelledby')).toBeNull();
    });

    it('does not focus an unrelated source control when the relation-owning control is unavailable', async () => {
        const source = makeNode('source', {
            label: 'Source heading',
            relationId: 'source',
            record: makeRecord('header_layout'),
            availableTypes: { h2: 'H2' },
        });
        const descendant = makeNode('descendant', {
            level: 3,
            relation: { kind: 'ancestor', targetRelationId: 'source' },
        });
        const view = await mount([source, descendant]);
        const sourceRow = view.renderRoot.querySelector<HTMLElement>('[data-node-id="source"]');
        const sourceItem = sourceRow?.closest<HTMLElement>('li') ?? null;
        const ownLevel = sourceRow?.querySelector<HTMLElement>('[data-control="level"]') ?? null;
        const itemFocus = vi.spyOn(sourceItem as HTMLElement, 'focus');
        const ownLevelFocus = vi.spyOn(ownLevel as HTMLElement, 'focus');

        view.renderRoot.querySelector<HTMLElement>('[data-relation-kind="ancestor"]')?.click();

        expect(itemFocus).toHaveBeenCalledOnce();
        expect(ownLevelFocus).not.toHaveBeenCalled();
        expect(sourceItem?.getAttribute('aria-labelledby')).toBe('heading-row-label-source');
    });

    it('explains an inherited level without rendering a dead-end button when its source is absent', async () => {
        const view = await mount([
            makeNode('orphan', {
                relation: { kind: 'ancestor', targetRelationId: 'absent' },
            }),
        ]);
        const control = view.renderRoot.querySelector<HTMLElement>('[data-relation-kind="ancestor"]');

        expect(control?.tagName).toBe('SPAN');
        // Still explained, and still only for screen readers — but without the
        // jump sentence, because there is nothing to jump to. The lock icon is
        // the sighted counterpart of that difference.
        const srOnly = control?.querySelector('.sr-only')?.textContent ?? '';
        expect(srOnly).toContain('mindfula11y.structure.headings.relation.descendant');
        expect(srOnly).not.toContain('mindfula11y.structure.headings.relation.jump');
        expect(control?.querySelector('typo3-backend-icon')?.getAttribute('identifier')).toBe('actions-lock');
    });
});
