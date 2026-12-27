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

/**
 * Pure analysis of a rendered frontend document's exposed landmark structure. Consumes
 * the `data-mindfula11y-*` annotations the ViewHelpers add to structure-analysis
 * requests and returns plain serializable nodes — no element references leak out.
 */

import { createErrorCollector, groupBy } from './analysis.js';
import { extractRecord, indexStructureNodes } from './annotations.js';
import type { ElementExposurePredicate } from './element-exposure.js';
import {
    explicitRole,
    resolveExposure,
    resolveNameFromAttributes,
    resolveNameFromContent,
} from './element-exposure.js';
import type { LandmarkAnalysis, LandmarkNode, StructureAnalysisOptions } from './types.js';

const ERROR_KEYS = {
    missingMain: 'mindfula11y.structure.landmarks.error.missingMain',
    duplicateMain: 'mindfula11y.structure.landmarks.error.duplicateMain',
    duplicateBanner: 'mindfula11y.structure.landmarks.error.duplicateBanner',
    duplicateContentinfo: 'mindfula11y.structure.landmarks.error.duplicateContentinfo',
    duplicateSameLabel: 'mindfula11y.structure.landmarks.error.duplicateSameLabel',
    multipleUnlabeled: 'mindfula11y.structure.landmarks.error.multipleUnlabeledLandmarks',
    mainNotTopLevel: 'mindfula11y.structure.landmarks.error.mainNotTopLevel',
    bannerNotTopLevel: 'mindfula11y.structure.landmarks.error.bannerNotTopLevel',
    contentinfoNotTopLevel: 'mindfula11y.structure.landmarks.error.contentinfoNotTopLevel',
    roleWithoutName: 'mindfula11y.structure.landmarks.error.roleWithoutName',
} as const;

/** Roles whose landmarks must be unique per page AND sit at the top level (axe
 * `landmark-no-duplicate-*` / `landmark-*-is-top-level`, all moderate best
 * practices). Keyed by role for the duplicate/top-level loops below. */
const SINGLETON_TOP_LEVEL_ROLES = {
    main: { duplicate: ERROR_KEYS.duplicateMain, notTopLevel: ERROR_KEYS.mainNotTopLevel },
    banner: { duplicate: ERROR_KEYS.duplicateBanner, notTopLevel: ERROR_KEYS.bannerNotTopLevel },
    contentinfo: { duplicate: ERROR_KEYS.duplicateContentinfo, notTopLevel: ERROR_KEYS.contentinfoNotTopLevel },
} as const;

/** The landmark roles the analysis reports. */
const LANDMARK_ROLES: ReadonlySet<string> = new Set([
    'banner',
    'main',
    'navigation',
    'complementary',
    'contentinfo',
    'region',
    'search',
    'form',
]);

/**
 * Elements that can carry a native landmark role. Which role, if any, depends
 * on naming and nesting (nativeRole()), so the selector stays attribute- and
 * layout-independent: record-less nodes are identified by their position among
 * the candidates, and the viewports are merged by that id.
 */
const NATIVE_LANDMARK_SELECTOR = 'main, nav, aside, search, form, section, header, footer';

/** Landmark candidates: every element with a role attribute — its first concrete
 * role token decides, which no attribute selector can express (resolveRole()) —
 * plus the elements with a native landmark role. */
const LANDMARK_SELECTOR = `[role], ${NATIVE_LANDMARK_SELECTOR}`;

/** Sectioning content, native or by role, that scopes the elements nested in
 * it (HTML-AAM; the selector is the one axe-core resolves implicit roles with). */
const SECTIONING_SCOPE =
    'article:not([role]), aside:not([role]), nav:not([role]), section:not([role]), [role=article], [role=complementary], [role=navigation], [role=region]';
const SECTIONING_OR_MAIN_SCOPE = `${SECTIONING_SCOPE}, main:not([role]), [role=main]`;

const isNestedIn = (element: HTMLElement, scope: string): boolean =>
    (element.parentElement?.closest(scope) ?? null) !== null;

/**
 * The landmark role an element has without a role attribute (HTML-AAM), or ''.
 * A form or section is a landmark only with an accessible name; header and
 * footer only outside sectioning content and main; an aside inside sectioning
 * content only with a name.
 *
 * Keep in sync with AriaLandmark::element() in Classes/Enum/AriaLandmark.php
 * (that method is the inverse: role -> element).
 */
const nativeRole = (element: HTMLElement, label: string): string => {
    switch (element.tagName.toLowerCase()) {
        case 'main':
            return 'main';
        case 'nav':
            return 'navigation';
        case 'search':
            return 'search';
        case 'form':
            return label !== '' ? 'form' : '';
        case 'section':
            return label !== '' ? 'region' : '';
        case 'aside':
            return label !== '' || !isNestedIn(element, SECTIONING_SCOPE) ? 'complementary' : '';
        case 'header':
            return isNestedIn(element, SECTIONING_OR_MAIN_SCOPE) ? '' : 'banner';
        case 'footer':
            return isNestedIn(element, SECTIONING_OR_MAIN_SCOPE) ? '' : 'contentinfo';
        default:
            return '';
    }
};

/**
 * The role an element exposes, resolved like the heading analysis and the
 * browser: the first concrete role token of its role attribute (explicitRole();
 * unknown and abstract tokens are skipped). Without one — or with none /
 * presentation, which the exposure check already resolved — the native role
 * applies; an explicit role="form" / role="region" stays a landmark even
 * unnamed, as browsers expose it. Callers keep only LANDMARK_ROLES.
 */
const resolveRole = (element: HTMLElement, label: string): string => {
    const role = explicitRole(element);
    return role !== '' && role !== 'none' && role !== 'presentation' ? role : nativeRole(element, label);
};

const navigationSignature = (element: HTMLElement, doc: Document, isExposed: ElementExposurePredicate): string => {
    const links = Array.from(element.querySelectorAll<HTMLAnchorElement>('a[href]'))
        .filter(isExposed)
        .map((link) => `${resolveNameFromContent(link, doc)}\u0000${link.href}`)
        .sort();
    return links.length === 0 ? '' : JSON.stringify(links);
};

/**
 * Analyzes the document's exposed landmarks: nests them by containment (nearest landmark
 * ancestor) and detects missing main (page-level — axe `landmark-one-main`), duplicate
 * main/banner/contentinfo (per instance — axe `landmark-no-duplicate-*`), main/banner/
 * contentinfo nested inside another landmark (per instance — axe
 * `landmark-*-is-top-level`), ambiguous identical labels and multiple unlabeled
 * landmarks sharing a role (per instance — axe `landmark-unique`; the singleton
 * roles are exempt — their duplicate-role finding is strictly stronger). All are
 * moderate axe best practices.
 *
 * A record's landmark role that its element does not expose — a section or form
 * without an accessible name, an unnamed aside inside sectioning content — is
 * listed as the role the record asks for, with a finding of its own (no axe
 * rule; minor): the editor chose a landmark that has no effect. It is no
 * landmark for any other check and contains nothing.
 */
export const analyzeLandmarks = (doc: Document, options: StructureAnalysisOptions = {}): LandmarkAnalysis => {
    const viewport = options.viewport ?? 'desktop';
    const isExposed = resolveExposure(options.isExposed);
    // Labels are resolved once per element and reused by both the section
    // filter and node building below (resolving aria-labelledby walks the DOM).
    const labels = new Map<HTMLElement, string>();
    const labelOf = (element: HTMLElement): string => {
        let label = labels.get(element);
        if (label === undefined) {
            label = resolveNameFromAttributes(element, doc);
            labels.set(element, label);
        }
        return label;
    };

    // Narrowed by attributes alone before indexing: record-less nodes are
    // identified by their position among the candidates, and the viewports are
    // merged by that id — a role="button" that exists at one width only must
    // not shift the landmarks after it.
    const candidates = Array.from(doc.querySelectorAll<HTMLElement>(LANDMARK_SELECTOR)).filter((element) => {
        const role = explicitRole(element);
        return role === '' || role === 'none' || role === 'presentation'
            ? element.matches(NATIVE_LANDMARK_SELECTOR)
            : LANDMARK_ROLES.has(role);
    });
    const index = indexStructureNodes(candidates);
    const roles = new Map<HTMLElement, string>();
    const withoutEffect = new Set<HTMLElement>();
    const elements = candidates.filter((element) => {
        if (!isExposed(element)) {
            return false;
        }
        let role = resolveRole(element, labelOf(element));
        if (!LANDMARK_ROLES.has(role)) {
            // The ViewHelper states the role its record asks for.
            role = extractRecord(element)?.storedValue ?? '';
            if (!LANDMARK_ROLES.has(role)) {
                return false;
            }
            withoutEffect.add(element);
        }
        roles.set(element, role);
        return true;
    });

    const nodesByElement = new Map<HTMLElement, LandmarkNode>();
    const elementByNode = new Map<LandmarkNode, HTMLElement>();
    const flat: LandmarkNode[] = [];

    elements.forEach((element) => {
        const label = labelOf(element);
        const record = extractRecord(element);
        const node: LandmarkNode = {
            id: index.get(element)?.id ?? '',
            documentOrder: index.get(element)?.documentOrder ?? 0,
            role: roles.get(element) ?? '',
            label,
            availableRoles: {},
            record,
            viewports: [viewport],
            errors: [],
            children: [],
        };
        nodesByElement.set(element, node);
        elementByNode.set(node, element);
        if (!withoutEffect.has(element)) {
            flat.push(node);
        }
    });

    // Containment: attach each landmark to its nearest landmark ancestor.
    const rootNodes: LandmarkNode[] = [];
    const nested = new Set<LandmarkNode>();
    elements.forEach((element) => {
        const node = nodesByElement.get(element);
        if (node === undefined) {
            return;
        }
        let ancestor = element.parentElement;
        while (ancestor !== null && (!nodesByElement.has(ancestor) || withoutEffect.has(ancestor))) {
            ancestor = ancestor.parentElement;
        }
        const parent = ancestor === null ? undefined : nodesByElement.get(ancestor);
        if (parent === undefined) {
            rootNodes.push(node);
        } else {
            parent.children.push(node);
            nested.add(node);
        }
    });

    const collector = createErrorCollector(viewport);

    // Also on a page without any landmark, like the missing h1.
    if (!flat.some((node) => node.role === 'main')) {
        collector.pageError(ERROR_KEYS.missingMain, 'moderate');
    }

    for (const element of withoutEffect) {
        const node = nodesByElement.get(element);
        if (node !== undefined) {
            collector.nodeError(node, ERROR_KEYS.roleWithoutName, 'minor');
        }
    }

    if (flat.length > 0) {
        // Singleton roles: at most one exposed instance per page, and never
        // nested inside another landmark. Native header/footer inside
        // sectioning content never reach these checks: they carry no landmark
        // role there (nativeRole()).
        for (const [role, keys] of Object.entries(SINGLETON_TOP_LEVEL_ROLES)) {
            const instances = flat.filter((node) => node.role === role);
            if (instances.length > 1) {
                for (const node of instances) {
                    collector.nodeError(node, keys.duplicate, 'moderate');
                }
            }
            for (const node of instances) {
                if (nested.has(node)) {
                    collector.nodeError(node, keys.notTopLevel, 'moderate');
                }
            }
        }

        // Singleton roles are exempt from both label-based rules below: any
        // second instance is already a duplicate-role finding regardless of
        // labelling, so label chips would only restate it.
        const isSingletonRole = (role: string): boolean => role in SINGLETON_TOP_LEVEL_ROLES;
        const byRoleAndLabel = groupBy(flat, (node) =>
            node.label === '' || isSingletonRole(node.role) ? null : `${node.role}\u0000${node.label}`,
        );
        for (const group of byRoleAndLabel.values()) {
            if (group.length < 2) {
                continue;
            }
            // Responsive copies of one navigation legitimately share a label:
            // an identical, non-empty link set means identical content, not ambiguity.
            const signatures = group.every((node) => node.role === 'navigation')
                ? group.map((node) => {
                      const element = elementByNode.get(node);
                      return element === undefined ? '' : navigationSignature(element, doc, isExposed);
                  })
                : [];
            const identicalNavigation =
                signatures[0] !== undefined && signatures[0] !== '' && new Set(signatures).size === 1;
            if (!identicalNavigation) {
                for (const node of group) {
                    collector.nodeError(node, ERROR_KEYS.duplicateSameLabel, 'moderate');
                }
            }
        }

        const unlabeledByRole = groupBy(flat, (node) =>
            node.label !== '' || node.role === '' || isSingletonRole(node.role) ? null : node.role,
        );
        for (const group of unlabeledByRole.values()) {
            if (group.length < 2) {
                continue;
            }
            for (const node of group) {
                collector.nodeError(node, ERROR_KEYS.multipleUnlabeled, 'moderate');
            }
        }
    }

    return { nodes: rootNodes, errors: collector.errors };
};
