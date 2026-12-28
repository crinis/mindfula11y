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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

/** Injectable predicate used by the analyzers and their DOM-independent tests. */
export type ElementExposurePredicate = (element: HTMLElement) => boolean;

/**
 * ARIA 1.2 global states and properties which cause browsers to ignore a
 * conflicting none/presentation role and retain the element's native role.
 */
const GLOBAL_ARIA_ATTRIBUTES = new Set([
    'aria-atomic',
    'aria-busy',
    'aria-controls',
    'aria-current',
    'aria-describedby',
    'aria-details',
    'aria-disabled',
    'aria-dropeffect',
    'aria-errormessage',
    'aria-flowto',
    'aria-grabbed',
    'aria-haspopup',
    'aria-hidden',
    'aria-invalid',
    'aria-keyshortcuts',
    'aria-label',
    'aria-labelledby',
    'aria-live',
    'aria-owns',
    'aria-relevant',
    'aria-roledescription',
]);

const isFocusable = (element: HTMLElement): boolean => {
    if (element.matches(':disabled')) {
        return false;
    }
    if (element.hasAttribute('tabindex') || element.isContentEditable) {
        return true;
    }
    return element.matches(
        'a[href], area[href], button, input:not([type="hidden"]), select, textarea, iframe, object, embed, summary, audio[controls], video[controls]',
    );
};

const hasGlobalAriaAttribute = (element: HTMLElement): boolean =>
    Array.from(element.attributes).some((attribute) => GLOBAL_ARIA_ATTRIBUTES.has(attribute.name.toLowerCase()));

/**
 * Every concrete (non-abstract) role a browser maps: WAI-ARIA 1.2 plus the
 * DPUB-ARIA 1.1 and Graphics-ARIA roles. Abstract roles (`section`,
 * `landmark`, …) and unknown tokens (`text`, typos) are absent on purpose:
 * browsers skip them when resolving a role attribute.
 */
const CONCRETE_ROLES: ReadonlySet<string> = new Set([
    'alert',
    'alertdialog',
    'application',
    'article',
    'banner',
    'blockquote',
    'button',
    'caption',
    'cell',
    'checkbox',
    'code',
    'columnheader',
    'combobox',
    'complementary',
    'contentinfo',
    'definition',
    'deletion',
    'dialog',
    'directory',
    'document',
    'emphasis',
    'feed',
    'figure',
    'form',
    'generic',
    'grid',
    'gridcell',
    'group',
    'heading',
    'img',
    'insertion',
    'link',
    'list',
    'listbox',
    'listitem',
    'log',
    'main',
    'marquee',
    'math',
    'menu',
    'menubar',
    'menuitem',
    'menuitemcheckbox',
    'menuitemradio',
    'meter',
    'navigation',
    'none',
    'note',
    'option',
    'paragraph',
    'presentation',
    'progressbar',
    'radio',
    'radiogroup',
    'region',
    'row',
    'rowgroup',
    'rowheader',
    'scrollbar',
    'search',
    'searchbox',
    'separator',
    'slider',
    'spinbutton',
    'status',
    'strong',
    'subscript',
    'superscript',
    'switch',
    'tab',
    'table',
    'tablist',
    'tabpanel',
    'term',
    'textbox',
    'time',
    'timer',
    'toolbar',
    'tooltip',
    'tree',
    'treegrid',
    'treeitem',
    'doc-abstract',
    'doc-acknowledgments',
    'doc-afterword',
    'doc-appendix',
    'doc-backlink',
    'doc-biblioentry',
    'doc-bibliography',
    'doc-biblioref',
    'doc-chapter',
    'doc-colophon',
    'doc-conclusion',
    'doc-cover',
    'doc-credit',
    'doc-credits',
    'doc-dedication',
    'doc-endnote',
    'doc-endnotes',
    'doc-epigraph',
    'doc-epilogue',
    'doc-errata',
    'doc-example',
    'doc-footnote',
    'doc-foreword',
    'doc-glossary',
    'doc-glossref',
    'doc-index',
    'doc-introduction',
    'doc-noteref',
    'doc-notice',
    'doc-pagebreak',
    'doc-pagefooter',
    'doc-pageheader',
    'doc-pagelist',
    'doc-part',
    'doc-preface',
    'doc-prologue',
    'doc-pullquote',
    'doc-qna',
    'doc-subtitle',
    'doc-tip',
    'doc-toc',
    'graphics-document',
    'graphics-object',
    'graphics-symbol',
]);

/**
 * The element's effective explicit ARIA role, normalized: the first
 * whitespace-separated token of its role attribute that names a concrete
 * role, as browsers resolve it (`role="tab heading"` is a tab). '' without a
 * role attribute or when no token is a concrete role — the element then
 * keeps its native role (`role="text"` on an h1 leaves a heading).
 */
export const explicitRole = (element: HTMLElement): string =>
    (element.getAttribute('role') ?? '')
        .trim()
        .toLowerCase()
        .split(/\s+/)
        .find((token) => CONCRETE_ROLES.has(token)) ?? '';

/**
 * Whether none/presentation actually suppresses this element's native role.
 * Browsers retain native semantics when the element is focusable or carries a
 * global ARIA state/property (presentational-role conflict resolution).
 */
export const hasPresentationalRole = (element: HTMLElement): boolean => {
    const role = explicitRole(element);
    return (role === 'none' || role === 'presentation') && !isFocusable(element) && !hasGlobalAriaAttribute(element);
};

/**
 * Composes the predicate both analyzers filter their candidates with: exposed in
 * the accessibility tree and not stripped of its native role by none/presentation.
 * Callers pass `StructureAnalysisOptions.isExposed` to substitute the exposure
 * half; the presentational-role half always applies.
 */
export const resolveExposure =
    (isExposed: ElementExposurePredicate = isElementExposed): ElementExposurePredicate =>
    (element: HTMLElement): boolean =>
        isExposed(element) && !hasPresentationalRole(element);

const isInsideVisibleSummary = (element: HTMLElement, details: HTMLDetailsElement): boolean => {
    const summary = Array.from(details.children).find((child) => child.tagName === 'SUMMARY');
    return summary?.contains(element) === true;
};

/**
 * Approximates whether an element participates in the browser accessibility tree.
 * Opacity and off-screen positioning are deliberately ignored because neither
 * removes content from assistive technology.
 */
export const isElementExposed = (element: HTMLElement): boolean => {
    let current: HTMLElement | null = element;
    const view = element.ownerDocument.defaultView;

    while (current !== null) {
        if (
            current.hidden ||
            current.hasAttribute('inert') ||
            current.getAttribute('aria-hidden')?.trim().toLowerCase() === 'true'
        ) {
            return false;
        }

        if (
            current.tagName === 'DETAILS' &&
            !current.hasAttribute('open') &&
            !isInsideVisibleSummary(element, current as HTMLDetailsElement)
        ) {
            return false;
        }

        if (view !== null) {
            const style = view.getComputedStyle(current);
            if (
                style.display === 'none' ||
                style.contentVisibility === 'hidden' ||
                (current === element && (style.visibility === 'hidden' || style.visibility === 'collapse'))
            ) {
                return false;
            }
        }
        current = current.parentElement;
    }

    return true;
};

/**
 * What an element's contents contribute to a name: its text together with the
 * alternative text of the images inside it.
 */
const nameFromContents = (element: HTMLElement): string =>
    [
        element.textContent ?? '',
        ...Array.from(element.querySelectorAll<HTMLElement>('img[alt], input[type="image"][alt]')).map(
            (image) => image.getAttribute('alt') ?? '',
        ),
    ]
        .join(' ')
        .replace(/\s+/g, ' ')
        .trim();

const resolveLabelledby = (element: HTMLElement, doc: Document): string => {
    const labelledby = element.getAttribute('aria-labelledby')?.trim() ?? '';
    if (labelledby === '') {
        return '';
    }

    return labelledby
        .split(/\s+/)
        .map((id) => {
            const target = doc.getElementById(id);
            return target === null ? '' : nameFromContents(target);
        })
        .filter((text) => text !== '')
        .join(' ');
};

const resolveAccessibleName = (element: HTMLElement, doc: Document, contentName: () => string): string =>
    resolveLabelledby(element, doc) ||
    (element.getAttribute('aria-label')?.trim() ?? '') ||
    contentName() ||
    (element.getAttribute('title')?.trim() ?? '');

/**
 * Accessible name of an element whose role is named by its author only (a
 * landmark): the contents of its aria-labelledby targets, then aria-label,
 * then title.
 */
export const resolveNameFromAttributes = (element: HTMLElement, doc: Document): string =>
    resolveAccessibleName(element, doc, () => '');

/**
 * Accessible name of an element whose role is also named from its contents (a
 * link, a heading): the contents of its aria-labelledby targets, then
 * aria-label, then its own contents, then title.
 */
export const resolveNameFromContent = (element: HTMLElement, doc: Document): string =>
    resolveAccessibleName(element, doc, () => nameFromContents(element));
