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

import type { LandmarkStructure } from '../../../Resources/Private/Source/element/landmark-structure/landmark-structure.js';
import '../../../Resources/Private/Source/element/landmark-structure/landmark-structure.js';
import type { LandmarkNode } from '../../../Resources/Private/Source/lib/structure/types.js';
import type { RecordReference } from '../../../Resources/Private/Source/lib/types.js';

const makeRecord = (over: Partial<RecordReference> = {}): RecordReference => ({
    tableName: 'tt_content',
    columnName: 'tx_mindfula11y_landmark',
    uid: 1,
    editLink: '/edit/1',
    storedValue: 'navigation',
    ...over,
});

const makeNode = (id: string, over: Partial<LandmarkNode> = {}): LandmarkNode => ({
    id,
    documentOrder: 0,
    role: 'navigation',
    label: 'Main menu',
    availableRoles: {},
    record: null,
    viewports: ['desktop'],
    errors: [],
    children: [],
    ...over,
});

const mount = async (nodes: LandmarkNode[]): Promise<LandmarkStructure> => {
    const view = document.createElement('mindfula11y-landmark-structure');
    view.nodes = nodes;
    document.body.append(view);
    await view.updateComplete;
    return view;
};

/** The head row of one region, addressed by its node id. */
const head = (view: LandmarkStructure, nodeId: string): Element | null =>
    view.renderRoot.querySelector(`[data-node-id="${nodeId}"]`);

describe('LandmarkStructure', () => {
    afterEach(() => {
        document.body.replaceChildren();
    });

    it('offers an editable role select with the available roles and an edit link', async () => {
        const view = await mount([
            makeNode('nav-1', {
                record: makeRecord(),
                availableRoles: { navigation: 'Navigation', complementary: 'Complementary' },
            }),
        ]);

        const select = head(view, 'nav-1')?.querySelector<HTMLSelectElement>('select[data-control="role"]');

        expect(select).not.toBeNull();
        expect(select?.getAttribute('aria-label')).toBe('mindfula11y.structure.landmarks.role: Main menu');
        expect([...(select?.options ?? [])].map((option) => option.value)).toEqual(['navigation', 'complementary']);
        expect(select?.value).toBe('navigation');
        expect(head(view, 'nav-1')?.querySelector('[data-locked]')).toBeNull();
        expect(head(view, 'nav-1')?.querySelector('a[data-control="edit"]')?.getAttribute('href')).toContain(
            '/edit/1?',
        );
    });

    it('shows a locked role chip instead of an empty select when no roles are offered', async () => {
        // The form engine may offer no items for the role field (a restricted
        // or customised select); a select without options cannot be operated.
        const view = await mount([makeNode('nav-1', { record: makeRecord(), availableRoles: {} })]);

        expect(head(view, 'nav-1')?.querySelector('select')).toBeNull();
        expect(head(view, 'nav-1')?.querySelector('[data-locked]')).not.toBeNull();
    });

    it('tells landmarks without a name apart by what their record is', async () => {
        const view = await mount([
            makeNode('named', { record: makeRecord({ label: 'Menu – Footer' }) }),
            makeNode('unnamed', { label: '', record: makeRecord({ label: 'Text – Offers' }) }),
            makeNode('unknown', { label: '' }),
        ]);

        const name = (nodeId: string): string => head(view, nodeId)?.querySelector('.name')?.textContent?.trim() ?? '';

        expect(name('named')).toBe('Main menu');
        expect(name('unnamed')).toBe('mindfula11y.structure.landmarks.unlabelledLandmark: Text – Offers');
        expect(name('unknown')).toBe('mindfula11y.structure.landmarks.unlabelledLandmark');
    });

    it('names the layout only on a landmark that is missing in the other one', async () => {
        // A badge pair on every row says nothing: the page is always checked
        // in both layouts, so only the exception carries information.
        const view = await mount([
            makeNode('both', { viewports: ['mobile', 'desktop'] }),
            makeNode('desktop-only', { viewports: ['desktop'] }),
        ]);

        expect(head(view, 'both')?.querySelector('.viewports')).toBeNull();
        expect(head(view, 'desktop-only')?.querySelector('.viewports')?.textContent).toContain(
            'mindfula11y.structure.viewport.desktop',
        );
    });

    it('sends the editor back to this view when the record form is closed', async () => {
        // Without a return URL "Close" in the record form lands in another
        // module, and the editor has to find the page's structure again.
        window.history.replaceState(null, '', '/typo3/module/web/mindfula11y?token=abc&id=5');
        const view = await mount([makeNode('nav-1', { record: makeRecord() })]);

        const href = head(view, 'nav-1')?.querySelector('a[data-control="edit"]')?.getAttribute('href') ?? '';

        expect(new URL(href, window.location.origin).searchParams.get('returnUrl')).toBe(
            '/typo3/module/web/mindfula11y?token=abc&id=5',
        );
    });

    it.each([
        ['has no record', null],
        ['has no edit link', makeRecord({ editLink: '' })],
    ])('shows a locked role chip when the landmark %s', async (_label, record) => {
        const view = await mount([makeNode('nav-1', { record, availableRoles: { navigation: 'Navigation' } })]);

        const row = head(view, 'nav-1');
        const locked = row?.querySelector('[data-locked]');

        expect(row?.querySelector('select')).toBeNull();
        expect(row?.querySelector('a[data-control="edit"]')).toBeNull();
        expect(locked?.textContent).toContain('mindfula11y.structure.landmarks.role.navigation');
        // The lock icon is decorative; the locked state reaches assistive
        // technology as text.
        expect(locked?.textContent).toContain('mindfula11y.structure.landmarks.edit.locked');
    });

    it('names a landmark without a role as such', async () => {
        const view = await mount([makeNode('generic-1', { role: '' })]);

        expect(head(view, 'generic-1')?.querySelector('[data-locked]')?.textContent).toContain(
            'mindfula11y.structure.landmarks.role.none',
        );
    });

    it('marks unlabelled landmarks and falls back to the generic label', async () => {
        const view = await mount([makeNode('nav-1', { label: '' })]);

        const name = head(view, 'nav-1')?.querySelector('[data-unlabelled]');

        expect(name?.textContent).toBe('mindfula11y.structure.landmarks.unlabelledLandmark');
    });

    it('nests child landmarks as a list inside their parent region, framing only the root list', async () => {
        const view = await mount([
            makeNode('main-1', {
                role: 'main',
                label: '',
                children: [makeNode('nav-1'), makeNode('aside-1', { role: 'complementary', label: 'Related' })],
            }),
            makeNode('footer-1', { role: 'contentinfo', label: '' }),
        ]);

        const root = view.renderRoot.querySelector('ol[data-root]');
        const topLevel = [...(root?.children ?? [])].map((item) => item.getAttribute('data-role'));
        const main = root?.querySelector(':scope > li[data-role="main"]');
        const nested = main?.querySelector(':scope > ol');

        expect(view.renderRoot.querySelectorAll('ol[data-root]')).toHaveLength(1);
        expect(topLevel).toEqual(['main', 'contentinfo']);
        expect(nested?.hasAttribute('data-root')).toBe(false);
        expect([...(nested?.children ?? [])].map((item) => item.getAttribute('data-role'))).toEqual([
            'navigation',
            'complementary',
        ]);
    });

    it('keeps node findings inside their region', async () => {
        const view = await mount([
            makeNode('nav-1', {
                errors: [
                    {
                        key: 'mindfula11y.structure.landmarks.error.duplicateSameLabel',
                        severity: 'moderate',
                        nodeId: 'nav-1',
                        viewports: ['desktop'],
                    },
                ],
            }),
        ]);

        const issue = view.renderRoot.querySelector('#issue-nav-1 [data-scope="node"]');

        expect(issue?.closest('li[data-role="navigation"]')).not.toBeNull();
        expect(issue?.textContent).toContain('mindfula11y.structure.landmarks.error.duplicateSameLabel');
    });
});
