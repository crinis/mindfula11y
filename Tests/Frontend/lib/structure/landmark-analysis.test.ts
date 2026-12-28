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

import { beforeEach, describe, expect, it } from 'vitest';
import { analyzeLandmarks } from '../../../../Resources/Private/Source/lib/structure/landmark-analysis.js';
import type { LandmarkNode, StructureError } from '../../../../Resources/Private/Source/lib/structure/types.js';

const flatten = (nodes: LandmarkNode[]): LandmarkNode[] => nodes.flatMap((node) => [node, ...flatten(node.children)]);

describe('analyzeLandmarks', () => {
    beforeEach(() => {
        document.body.replaceChildren();
    });

    it('omits unnamed native forms but keeps explicit form roles', () => {
        document.body.innerHTML = `
            <main></main>
            <form><input name="search"></form>
            <form><input name="login"></form>
            <div role="form"><input name="contact"></div>
        `;

        const analysis = analyzeLandmarks(document);
        expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main', 'form']);
        expect(analysis.errors).toEqual([]);
    });

    it('includes forms named by aria-label, aria-labelledby, or title', () => {
        document.body.innerHTML = `
            <main></main>
            <form aria-label="Search"></form>
            <h2 id="login-title">Login</h2><form aria-labelledby="login-title"></form>
            <form title="Contact"></form>
        `;

        const forms = flatten(analyzeLandmarks(document).nodes).filter((node) => node.role === 'form');
        expect(forms.map((node) => node.label)).toEqual(['Search', 'Login', 'Contact']);
    });

    it('uses aria-labelledby before aria-label for landmark names', () => {
        document.body.innerHTML = `
            <main></main>
            <h2 id="products-title">Referenced products</h2>
            <nav aria-label="Literal products" aria-labelledby="products-title"></nav>
        `;

        const navigation = flatten(analyzeLandmarks(document).nodes).find((node) => node.role === 'navigation');
        expect(navigation?.label).toBe('Referenced products');
    });

    it('names a landmark by the alternative text of an image in the element it is labelled by', () => {
        document.body.innerHTML = `
            <main>
                <section aria-labelledby="partners-title">
                    <h2 id="partners-title"><img src="partners.svg" alt="Our partners"></h2>
                </section>
                <section aria-labelledby="decorative-title">
                    <h2 id="decorative-title"><img src="line.svg" alt=""></h2>
                </section>
            </main>
        `;

        const analysis = analyzeLandmarks(document);
        expect(flatten(analysis.nodes).map((node) => [node.role, node.label])).toEqual([
            ['main', ''],
            ['region', 'Our partners'],
        ]);
    });

    it('allows the same label on different landmark roles', () => {
        document.body.innerHTML = `
            <main></main>
            <nav aria-label="Products"></nav>
            <section aria-label="Products"></section>
        `;

        const analysis = analyzeLandmarks(document);
        expect(analysis.errors).toEqual([]);
    });

    it('warns when same-labelled navigation landmarks represent different content', () => {
        document.body.innerHTML = `
            <main></main>
            <nav aria-label="Products"><a href="/first">First</a></nav>
            <nav aria-label="Products"><a href="/second">Second</a></nav>
        `;

        const analysis = analyzeLandmarks(document);
        expect(analysis.errors).toHaveLength(2);
        expect(analysis.errors.every((error) => error.key.endsWith('duplicateSameLabel'))).toBe(true);
        expect(analysis.errors.every((error) => error.severity === 'moderate')).toBe(true);
    });

    it('allows the same label for navigation landmarks with identical non-empty links', () => {
        document.body.innerHTML = `
            <main></main>
            <nav aria-label="Primary"><a href="/one">One</a><a href="/two">Two</a></nav>
            <nav aria-label="Primary"><a href="/two">Two</a><a href="/one">One</a></nav>
        `;

        expect(analyzeLandmarks(document).errors).toEqual([]);
    });

    it('uses aria-labelledby before aria-label when comparing navigation links', () => {
        document.body.innerHTML = `
            <main></main>
            <span id="first-link-name">First destination</span>
            <span id="second-link-name">Second destination</span>
            <nav aria-label="Primary">
                <a href="/one" aria-label="Same literal" aria-labelledby="first-link-name">Ignored text</a>
            </nav>
            <nav aria-label="Primary">
                <a href="/one" aria-label="Same literal" aria-labelledby="second-link-name">Ignored text</a>
            </nav>
        `;

        const errors = analyzeLandmarks(document).errors;
        expect(errors).toHaveLength(2);
        expect(errors.every((error) => error.key.endsWith('duplicateSameLabel'))).toBe(true);
    });

    it('retains native landmarks when none is ignored for focusability or global ARIA', () => {
        document.body.innerHTML = `
            <main role="none" tabindex="-1"></main>
            <nav role="presentation" aria-describedby="navigation-description"></nav>
            <p id="navigation-description">Description</p>
        `;

        expect(flatten(analyzeLandmarks(document).nodes).map((node) => node.role)).toEqual(['main', 'navigation']);
    });

    it('keeps a native landmark whose role names no concrete ARIA role', () => {
        // Browsers skip an unknown token and fall back to the native role:
        // reading role="foo" as the role would report a false missing main.
        document.body.innerHTML = `
            <main role="foo"></main>
            <section role="section" aria-label="Labelled region"></section>
        `;

        const analysis = analyzeLandmarks(document);
        expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main', 'region']);
        expect(analysis.errors).toEqual([]);
    });

    it('drops a native landmark whose explicit role is a concrete non-landmark role', () => {
        document.body.innerHTML = `
            <main></main>
            <nav role="tab"><a href="/a">A</a></nav>
            <form role="search foo" aria-label="Site search"></form>
            <div role="foo"></div>
        `;

        expect(flatten(analyzeLandmarks(document).nodes).map((node) => node.role)).toEqual(['main', 'search']);
    });

    it('identifies record-less landmarks independently of non-landmark roles', () => {
        // The viewports are merged by node id: script-inserted roles that differ
        // per width (slider bullets, a menu button) must not shift the ids.
        const idsWith = (buttons: number): string[] => {
            document.body.innerHTML = `
                <main>${'<span role="button"></span>'.repeat(buttons)}</main>
                <aside></aside>
                <nav><a href="/a">A</a></nav>
            `;
            return flatten(analyzeLandmarks(document).nodes).map((node) => node.id);
        };

        expect(idsWith(4)).toEqual(idsWith(2));
    });

    it('takes the first concrete role of a role token list', () => {
        document.body.innerHTML = `
            <main></main>
            <div role="navigation region" aria-label="Primary"><a href="/a">A</a></div>
            <div role="foo complementary"></div>
            <section role="tab region" aria-label="Not a region"></section>
        `;

        expect(flatten(analyzeLandmarks(document).nodes).map((node) => node.role)).toEqual([
            'main',
            'navigation',
            'complementary',
        ]);
    });

    it('keeps stable ids when responsive duplicates are filtered independently', () => {
        document.body.innerHTML = `
            <main></main>
            <nav data-viewport="mobile" data-mindfula11y-record-table-name="tt_content"
                data-mindfula11y-record-column-name="landmark" data-mindfula11y-record-uid="10"></nav>
            <nav data-viewport="desktop" data-mindfula11y-record-table-name="tt_content"
                data-mindfula11y-record-column-name="landmark" data-mindfula11y-record-uid="10"></nav>
        `;

        const isMobile = (element: HTMLElement): boolean => element.dataset.viewport !== 'desktop';
        const isDesktop = (element: HTMLElement): boolean => element.dataset.viewport !== 'mobile';
        const mobile = flatten(analyzeLandmarks(document, { viewport: 'mobile', isExposed: isMobile }).nodes);
        const desktop = flatten(analyzeLandmarks(document, { viewport: 'desktop', isExposed: isDesktop }).nodes);

        expect(mobile.map((node) => node.id)).toContain('tt_content:10:landmark');
        expect(desktop.map((node) => node.id)).toContain('tt_content:10:landmark#1');
    });

    it('flags missingMain when no main landmark is present', () => {
        document.body.innerHTML = `
            <nav aria-label="Primary"></nav>
        `;

        const analysis = analyzeLandmarks(document);
        expect(analysis.errors).toHaveLength(1);
        expect(analysis.errors[0]?.key.endsWith('missingMain')).toBe(true);
        expect(analysis.errors[0]?.severity).toBe('moderate');
        expect(analysis.errors[0]?.nodeId).toBeNull();
    });

    it('flags missingMain on a page without any landmark', () => {
        document.body.innerHTML = `
            <div>Text only</div>
        `;

        const analysis = analyzeLandmarks(document);
        expect(analysis.nodes).toEqual([]);
        expect(analysis.errors.map((error) => error.key.split('.').pop())).toEqual(['missingMain']);
    });

    it('flags duplicateMain once per extra main landmark', () => {
        document.body.innerHTML = `
            <main></main>
            <main></main>
        `;

        const analysis = analyzeLandmarks(document);
        const duplicateMainErrors = analysis.errors.filter((error) => error.key.endsWith('duplicateMain'));
        expect(duplicateMainErrors).toHaveLength(2);
        expect(duplicateMainErrors.every((error) => error.severity === 'moderate')).toBe(true);
        expect(duplicateMainErrors.every((error) => error.nodeId !== null)).toBe(true);
    });

    it('flags multipleUnlabeled for unlabeled landmarks sharing a role, even with different content', () => {
        document.body.innerHTML = `
            <main></main>
            <nav><a href="/a">A</a></nav>
            <nav><a href="/b">B</a></nav>
        `;

        const analysis = analyzeLandmarks(document);
        const multipleUnlabeledErrors = analysis.errors.filter((error) =>
            error.key.endsWith('multipleUnlabeledLandmarks'),
        );
        expect(multipleUnlabeledErrors).toHaveLength(2);
        expect(multipleUnlabeledErrors.every((error) => error.severity === 'moderate')).toBe(true);
    });

    it('flags duplicateBanner once per banner instance', () => {
        document.body.innerHTML = `
            <main></main>
            <div role="banner">First header</div>
            <div role="banner">Second header</div>
        `;

        const analysis = analyzeLandmarks(document);
        const duplicateBannerErrors = analysis.errors.filter((error) => error.key.endsWith('duplicateBanner'));
        expect(duplicateBannerErrors).toHaveLength(2);
        expect(duplicateBannerErrors.every((error) => error.severity === 'moderate')).toBe(true);
        expect(duplicateBannerErrors.every((error) => error.nodeId !== null)).toBe(true);
    });

    it('flags duplicateContentinfo once per contentinfo instance', () => {
        document.body.innerHTML = `
            <main></main>
            <div role="contentinfo">First footer</div>
            <div role="contentinfo">Second footer</div>
        `;

        const analysis = analyzeLandmarks(document);
        const duplicateErrors = analysis.errors.filter((error) => error.key.endsWith('duplicateContentinfo'));
        expect(duplicateErrors).toHaveLength(2);
        expect(duplicateErrors.every((error) => error.severity === 'moderate')).toBe(true);
    });

    it('does not restate singleton duplicates through the label rules', () => {
        // Two unlabeled banners are exactly one problem (duplicateBanner) —
        // multipleUnlabeled must not double-flag them; likewise two banners
        // sharing a label stay out of duplicateSameLabel.
        document.body.innerHTML = `
            <main></main>
            <div role="banner">First</div>
            <div role="banner">Second</div>
            <div role="contentinfo" aria-label="Legal">First</div>
            <div role="contentinfo" aria-label="Legal">Second</div>
        `;

        const analysis = analyzeLandmarks(document);
        const keys = analysis.errors.map((error) => error.key);
        expect(keys.some((key) => key.endsWith('multipleUnlabeledLandmarks'))).toBe(false);
        expect(keys.some((key) => key.endsWith('duplicateSameLabel'))).toBe(false);
        expect(keys.filter((key) => key.endsWith('duplicateBanner'))).toHaveLength(2);
        expect(keys.filter((key) => key.endsWith('duplicateContentinfo'))).toHaveLength(2);
    });

    it('accepts a single top-level banner and contentinfo without findings', () => {
        document.body.innerHTML = `
            <div role="banner">Header</div>
            <main></main>
            <div role="contentinfo">Footer</div>
        `;

        expect(analyzeLandmarks(document).errors).toEqual([]);
    });

    it('flags main nested inside another landmark as mainNotTopLevel', () => {
        document.body.innerHTML = `
            <div role="banner">Header</div>
            <div role="region" aria-label="Wrapper"><main></main></div>
        `;

        const analysis = analyzeLandmarks(document);
        const notTopLevelErrors = analysis.errors.filter((error) => error.key.endsWith('mainNotTopLevel'));
        expect(notTopLevelErrors).toHaveLength(1);
        expect(notTopLevelErrors[0]?.severity).toBe('moderate');
        const main = flatten(analysis.nodes).find((node) => node.role === 'main');
        expect(notTopLevelErrors[0]?.nodeId).toBe(main?.id);
    });

    it('flags banner and contentinfo nested inside another landmark', () => {
        document.body.innerHTML = `
            <main>
                <div role="banner">Nested header</div>
                <div role="contentinfo">Nested footer</div>
            </main>
        `;

        const analysis = analyzeLandmarks(document);
        expect(analysis.errors.filter((error) => error.key.endsWith('bannerNotTopLevel'))).toHaveLength(1);
        expect(analysis.errors.filter((error) => error.key.endsWith('contentinfoNotTopLevel'))).toHaveLength(1);
        // A single nested banner is nested, not duplicated.
        expect(analysis.errors.some((error) => error.key.includes('duplicate'))).toBe(false);
    });

    it('exposes header and footer as banner and contentinfo only outside sectioning content', () => {
        // HTML-AAM: nested in article, aside, main, nav or section (the
        // element or the matching role) a header/footer is generic.
        document.body.innerHTML = `
            <header>Page header</header>
            <main><header>Header in main</header></main>
            <article><footer>Footer in article</footer></article>
            <section aria-label="Section label"><header>Header in section</header></section>
            <aside><footer>Footer in aside</footer></aside>
            <nav aria-label="Nav"><header>Header in nav</header></nav>
            <div role="region" aria-label="Role region"><header>Header in a region by role</header></div>
            <div role="article"><footer>Footer in an article by role</footer></div>
            <footer>Page footer</footer>
        `;

        const analysis = analyzeLandmarks(document);
        expect(flatten(analysis.nodes).map((node) => node.role)).toEqual([
            'banner',
            'main',
            'region',
            'complementary',
            'navigation',
            'region',
            'contentinfo',
        ]);
        expect(analysis.errors.map((error) => error.key)).toEqual([]);
    });

    it('scopes header and footer by exposed sectioning roles, not by tag alone', () => {
        // A section given another role no longer scopes; a div given the main
        // role does.
        document.body.innerHTML = `
            <div role="main"><header>Title block</header></div>
            <section role="presentation"><footer>Page footer</footer></section>
        `;

        expect(flatten(analyzeLandmarks(document).nodes).map((node) => node.role)).toEqual(['main', 'contentinfo']);
    });

    it('recognizes the search element as a search landmark', () => {
        document.body.innerHTML = `
            <main></main>
            <search><form><input name="q"></form></search>
        `;

        const analysis = analyzeLandmarks(document);
        expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main', 'search']);
        expect(analysis.errors).toEqual([]);
    });

    it('treats an unnamed aside inside sectioning content as generic', () => {
        // HTML-AAM: scoped to sectioning content an aside is complementary
        // only with an accessible name; scoped to body or main it always is.
        document.body.innerHTML = `
            <main>
                <aside>Sidebar</aside>
                <article><aside>Pull quote</aside></article>
                <article><aside>Pull quote</aside></article>
                <section><aside aria-label="Related">Related</aside></section>
            </main>
        `;

        const analysis = analyzeLandmarks(document);
        const asides = flatten(analysis.nodes).filter((node) => node.role === 'complementary');
        expect(asides.map((node) => node.label)).toEqual(['', 'Related']);
        expect(analysis.errors).toEqual([]);
    });

    describe('a landmark role of a record that the element does not expose', () => {
        const record = (uid: number, role: string): string =>
            `data-mindfula11y-record-table-name="tt_content" data-mindfula11y-record-column-name="tx_mindfula11y_landmark" data-mindfula11y-record-uid="${uid}" data-mindfula11y-record-value="${role}"`;
        const finding = (uid: number): StructureError => ({
            key: 'mindfula11y.structure.landmarks.error.roleWithoutName',
            severity: 'minor',
            nodeId: `tt_content:${uid}:tx_mindfula11y_landmark`,
            viewports: ['desktop'],
        });

        it('lists an unnamed region and form with a finding, as the role the record asks for', () => {
            document.body.innerHTML = `
                <main>
                    <section ${record(1, 'region')}>Offers</section>
                    <form ${record(2, 'form')}><input name="q"></form>
                </main>
            `;

            const analysis = analyzeLandmarks(document);
            const nodes = flatten(analysis.nodes);
            expect(nodes.map((node) => [node.role, node.label])).toEqual([
                ['main', ''],
                ['region', ''],
                ['form', ''],
            ]);
            expect(nodes[1]?.record).toMatchObject({ tableName: 'tt_content', uid: 1, storedValue: 'region' });
            expect(analysis.errors).toEqual([finding(1), finding(2)]);
            expect(nodes[1]?.errors).toEqual([finding(1)]);
        });

        it('lists an unnamed complementary area inside sectioning content', () => {
            document.body.innerHTML = `
                <main>
                    <article><aside ${record(3, 'complementary')}>Pull quote</aside></article>
                </main>
            `;

            const analysis = analyzeLandmarks(document);
            expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main', 'complementary']);
            expect(analysis.errors).toEqual([finding(3)]);
        });

        it('reports nothing once the element has a name', () => {
            document.body.innerHTML = `
                <main><section ${record(1, 'region')} aria-label="Offers">Offers</section></main>
            `;

            const analysis = analyzeLandmarks(document);
            expect(flatten(analysis.nodes).map((node) => [node.role, node.label])).toEqual([
                ['main', ''],
                ['region', 'Offers'],
            ]);
            expect(analysis.errors).toEqual([]);
        });

        it('keeps a section of a record without a landmark role out of the structure', () => {
            // tagName="section" on an element whose editor chose no landmark,
            // and a value that names no landmark role.
            const coordinates = record(1, 'region').replace(/ data-mindfula11y-record-value="[^"]*"/, '');
            document.body.innerHTML = `
                <main>
                    <section ${coordinates}>Plain</section>
                    <section ${record(2, '')}>Plain</section>
                    <section ${record(3, 'presentation')}>Plain</section>
                </main>
            `;

            const analysis = analyzeLandmarks(document);
            expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main']);
            expect(analysis.errors).toEqual([]);
        });

        it('does not list an element that is not exposed', () => {
            document.body.innerHTML = `
                <main><section hidden ${record(1, 'region')}>Offers</section></main>
            `;

            const isVisible = (element: HTMLElement): boolean => !element.hasAttribute('hidden');
            const analysis = analyzeLandmarks(document, { isExposed: isVisible });
            expect(flatten(analysis.nodes).map((node) => node.role)).toEqual(['main']);
            expect(analysis.errors).toEqual([]);
        });

        it('is no landmark for the other checks: it contains nothing and counts for no label rule', () => {
            document.body.innerHTML = `
                <section ${record(1, 'region')}>
                    <main></main>
                </section>
                <section ${record(2, 'region')}>More</section>
                <div role="region">Unnamed, but a region by its role attribute</div>
            `;

            const analysis = analyzeLandmarks(document);
            // The main landmark stays top level, and the single real unnamed
            // region is not one of several.
            expect(analysis.nodes.map((node) => [node.role, node.children.length])).toEqual([
                ['region', 0],
                ['main', 0],
                ['region', 0],
                ['region', 0],
            ]);
            expect(analysis.errors).toEqual([finding(1), finding(2)]);
        });
    });
});
