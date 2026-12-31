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

import Notification from '@typo3/backend/notification.js';
import { lll } from '@typo3/core/lit-helper.js';
import type { CSSResultGroup, TemplateResult } from 'lit';
import { html, nothing } from 'lit';
import { customElement } from 'lit/decorators.js';
import { repeat } from 'lit/directives/repeat.js';
import '@typo3/backend/element/icon-element.js';
import { impactState, renderViewportBadges, worstSeverity } from '../../lib/status-render.js';
import type { HeadingNode, StructureError } from '../../lib/structure/types.js';
import { HEADING_ERROR_KEYS } from '../../lib/structure/types.js';
import { type StructureIssueRenderOptions, StructureView } from '../structure-view/structure-view.js';
import componentStyles from './heading-structure.css.js';
import { computeTreeLines, type LaneState } from './tree-lines.js';

type HeadingIssueKind = 'page' | 'missing-level';

/** What a list item of the flat tree list is made of. */
interface ListItem {
    /** How many tree depths the row is inset by (a heading's level minus one); written to `--mindfula11y-heading-structure-indent`. */
    depth: number;
    content: TemplateResult;
    issueKind?: HeadingIssueKind | undefined;
    focusLabelId?: string | undefined;
}

/** A row of the tree, keyed for `repeat()`. */
interface TreeEntry extends ListItem {
    key: string;
}

interface HeadingRowOptions {
    errors: StructureError[];
    content?: TemplateResult | undefined;
    nodeId?: string | undefined;
    relationId?: string | undefined;
    container?: boolean | undefined;
    demoted?: boolean | undefined;
    issueId?: string | undefined;
    issueOptions?: ((error: StructureError) => StructureIssueRenderOptions) | undefined;
}

/**
 * Heading structure of the analyzed page: one aligned level chip per heading
 * (editable select, locked display or relation jump button), finding cues
 * inside the affected row and issue-only placeholder rows for skipped levels.
 *
 * The analyzer's tree renders FLATTENED into a single list (see
 * flattenTree()): every row announces its own heading level, so nested lists
 * would only double-book — and, around skips and containers, contradict —
 * that information; indentation is a purely visual, level-derived aid.
 * Everything renders in this component's single shadow root so every
 * aria-describedby pairing stays inside one root. The analyzer properties,
 * issue rendering, focus plumbing and save flow come from the shared
 * `StructureView` base.
 */
@customElement('mindfula11y-heading-structure')
export class HeadingStructure extends StructureView<HeadingNode> {
    static override styles: CSSResultGroup[] = [...StructureView.viewStyles, componentStyles];

    protected override readonly controlSelector: string = '[data-control="level"], [data-control="child-level"]';
    protected override readonly emptyLabelKey: string = 'mindfula11y.structure.headings.noHeadings';
    protected override readonly labelPrefix: string = 'mindfula11y.structure.headings';

    /**
     * Relation ids of headings actually present in the analyzed document,
     * rebuilt per render: a suppressed container heading registers a relation
     * without leaving a DOM node, so a jump affordance targeting it would
     * dead-end in an "Ancestor not found" notice — such targets get no jump.
     */
    private knownRelationIds: ReadonlySet<string> = new Set();

    /**
     * Node ids of publishers some rendered element derives its level FROM,
     * rebuilt per render: a container not in this set anchors no headings yet,
     * and its row says so instead of presenting a setting with no visible
     * effect. Tracked per publisher NODE, not per relation id: a duplicated id
     * (the same container rendered twice via shortcut records) resolves each
     * relation to its nearest preceding occurrence, so only that occurrence
     * counts as anchored.
     */
    private anchoredNodeIds: ReadonlySet<string> = new Set();

    protected override renderNodes(nodes: HeadingNode[]): TemplateResult {
        const known = new Set<string>();
        const publishers = new Map<string, HeadingNode[]>();
        const derivers: HeadingNode[] = [];
        this.collectRelationNodes(nodes, known, publishers, derivers);
        this.knownRelationIds = known;
        this.anchoredNodeIds = this.resolveAnchoredNodes(publishers, derivers);
        return this.renderTree(nodes);
    }

    /** Heading page errors render as rows in the same flat list as node errors. */
    protected override renderPageErrors(): TemplateResult | typeof nothing {
        // A page without any heading has no list: its findings (the missing
        // h1) fall back to the shared placement above the empty state.
        return this.nodes.length === 0 ? super.renderPageErrors() : nothing;
    }

    /**
     * One document walk collecting the relation participants: the ids some
     * node publishes (`known` — a jump target that resolves to a rendered
     * row), every publisher node per id, and every node deriving its level
     * from a relation.
     */
    private collectRelationNodes(
        nodes: HeadingNode[],
        known: Set<string>,
        publishers: Map<string, HeadingNode[]>,
        derivers: HeadingNode[],
    ): void {
        for (const node of nodes) {
            if (node.relationId !== '') {
                known.add(node.relationId);
                const list = publishers.get(node.relationId) ?? [];
                list.push(node);
                publishers.set(node.relationId, list);
            }
            if ((node.relation?.targetRelationId ?? '') !== '') {
                derivers.push(node);
            }
            this.collectRelationNodes(node.children, known, publishers, derivers);
        }
    }

    /**
     * Resolves each deriving node to its publisher the way relations actually
     * bind — the nearest PRECEDING publisher of the id, matching the
     * analyzer's registry mirror and handleRelationJump()'s target pick (first
     * occurrence as the fallback) — and returns the ids of publishers at least
     * one node resolved to.
     */
    private resolveAnchoredNodes(publishers: Map<string, HeadingNode[]>, derivers: HeadingNode[]): Set<string> {
        for (const list of publishers.values()) {
            list.sort((a, b) => a.documentOrder - b.documentOrder);
        }
        const anchored = new Set<string>();
        for (const deriver of derivers) {
            const list = publishers.get(deriver.relation?.targetRelationId ?? '') ?? [];
            const resolved = list.filter((node) => node.documentOrder < deriver.documentOrder).at(-1) ?? list.at(0);
            if (resolved !== undefined) {
                anchored.add(resolved.id);
            }
        }
        return anchored;
    }

    /** Whether any rendered element currently derives its level from this container occurrence. */
    private anchorsHeadings(node: HeadingNode): boolean {
        return this.anchoredNodeIds.has(node.id);
    }

    private relationTargetExists(node: HeadingNode): boolean {
        const targetId = node.relation?.targetRelationId ?? '';
        return targetId !== '' && this.knownRelationIds.has(targetId);
    }

    /**
     * The tree lines are computed over the finished flat list (see
     * computeTreeLines()), so the rows are collected first and rendered into
     * their list items second. Page-level findings precede the tree as
     * unindented rows that take no part in it.
     */
    private renderTree(nodes: HeadingNode[]): TemplateResult {
        const entries = this.flattenTree(nodes, 0);
        // One lane list per entry, in order — the fallback only satisfies the
        // index check; it never applies.
        const lanesByRow = computeTreeLines(entries.map((entry) => entry.depth));
        const rows = entries.map((entry, index) => ({ entry, lanes: lanesByRow[index] ?? [] }));
        return html`<ol class="surface tree">
            ${this.pageErrors.map((error) => this.renderPageIssueItem(error))}
            ${repeat(
                rows,
                (row) => row.entry.key,
                (row) => this.renderListItem(row.entry, row.lanes),
            )}
        </ol>`;
    }

    /** A page-level heading finding has no affected node, so it becomes its own unindented issue row outside the tree. */
    private renderPageIssueItem(error: StructureError): TemplateResult {
        return this.renderListItem(
            {
                depth: 0,
                content: this.renderHeadingRow({ errors: [error], issueOptions: () => ({ pageScope: true }) }),
                issueKind: 'page',
            },
            [],
        );
    }

    /**
     * Pre-order flattening of the analyzer's tree into ONE list: nesting depth
     * would double-book (and in skip/container/pre-H1 cases contradict) the
     * heading level every row already announces, so hierarchy is conveyed by
     * the per-row level text and the indentation is purely visual, derived
     * from the heading level itself. Missing-level placeholders precede their
     * skipping heading at the absent levels' indents.
     */
    private flattenTree(nodes: HeadingNode[], parentLevel: number): TreeEntry[] {
        const entries: TreeEntry[] = [];
        for (const node of nodes) {
            for (let missingLevel = node.level - node.skippedLevels; missingLevel < node.level; missingLevel++) {
                entries.push(this.placeholderEntry(node, missingLevel));
            }
            const level = node.kind === 'heading' ? node.level : this.containerLevel(node, parentLevel);
            entries.push({
                key: node.id,
                depth: Math.max(0, level - 1),
                content: this.renderRow(node),
                focusLabelId: this.rowLabelId(node.id),
            });
            entries.push(...this.flattenTree(node.children, level));
        }
        return entries;
    }

    /**
     * The level a container or demoted row is placed at expresses its parental
     * role, one above the level its children derive: the explicitly stored
     * child type when set, else the automatic derivation base — its own
     * (unrendered) level, or the tree parent when it has none. Its stored level
     * itself is communicated by the row's level select, not by indentation.
     */
    private containerLevel(node: HeadingNode, parentLevel: number): number {
        const childType = /^h([1-6])$/.exec(node.childTypeRecord?.storedValue ?? '');
        if (childType !== null) {
            return Number.parseInt(childType[1] ?? '0', 10) - 1;
        }
        return node.level > 0 ? node.level : parentLevel + 1;
    }

    /** Visible row content that names the native list-item focus fallback. */
    private rowLabelId(nodeId: string): string {
        return `heading-row-label-${nodeId}`;
    }

    /**
     * The single list-item shell used by every ordinary and issue-only row:
     * the tree lines, then the row. The depth the stylesheet insets the row
     * by is a runtime value, so it rides on the style attribute. The list is
     * flat, so what each lane of the tree lines shows cannot be derived from
     * nesting — it comes from computeTreeLines(), one lane element per state;
     * an empty lane (nothing to draw at that depth) carries no attribute.
     *
     * The lanes are purely decorative and hidden from assistive technology:
     * every row already announces its heading level, which carries the
     * hierarchy. Lanes never hold DOM state, so a positional map suffices.
     */
    private renderListItem(item: ListItem, lanes: LaneState[]): TemplateResult {
        return html`<li
            class="node"
            data-issue-kind=${item.issueKind ?? nothing}
            data-focus-fallback=${item.focusLabelId ?? nothing}
            style="--mindfula11y-heading-structure-indent: ${item.depth}"
        >
            <span class="lanes" aria-hidden="true">
                ${lanes.map((state) => html`<span class="lane" data-line=${state === 'none' ? nothing : state}></span>`)}
            </span>
            ${item.content}
        </li>`;
    }

    /**
     * Issue-only stand-in row for one skipped heading level, indented at the
     * missing level's own step. The level directly above the skipping heading
     * carries the `skip-…` id its describedby references.
     */
    private placeholderEntry(node: HeadingNode, missingLevel: number): TreeEntry {
        const error = node.errors.find((candidate) => candidate.key === HEADING_ERROR_KEYS.skippedLevel) ?? {
            key: HEADING_ERROR_KEYS.skippedLevel,
            severity: 'moderate' as const,
            nodeId: node.id,
            viewports: node.viewports,
        };
        return {
            key: `${node.id}#missing-${missingLevel}`,
            depth: missingLevel - 1,
            content: this.renderHeadingRow({
                errors: [error],
                issueId: missingLevel === node.level - 1 ? `skip-${node.id}` : undefined,
                issueOptions: () => ({
                    labelKey: 'mindfula11y.structure.headings.error.skippedLevel.inline',
                    labelArguments: [missingLevel],
                }),
            }),
            issueKind: 'missing-level',
        };
    }

    /**
     * Errors rendered as cues inside the affected row itself. Every node
     * finding renders in-row except a skipped level that placeholder rows
     * show: the missing-level placeholder (see placeholderEntry()) already IS
     * the finding, placed where the missing level belongs, so an in-row chip
     * would only duplicate it. Without placeholders the finding stays in the
     * row — on a container, which never renders them, and on a heading that
     * skips a level at one viewport only (the merged node carries the other
     * viewport's gap-free position).
     */
    private inRowErrors(node: HeadingNode): StructureError[] {
        if (node.skippedLevels === 0) {
            return node.errors;
        }
        return node.errors.filter((error) => error.key !== HEADING_ERROR_KEYS.skippedLevel);
    }

    /**
     * References everything describing the row's state: the "Not part of the
     * heading structure." note every non-heading row carries
     * (`structure-note-…`), the in-row error cues (`issue-…`) and, for an
     * unattributed skip, the innermost missing-level placeholder's message
     * (`skip-…`) — so the select announces "Missing heading level N …"
     * instead of a generic chip.
     */
    protected override describedby(node: HeadingNode): string | typeof nothing {
        const ids: string[] = [];
        if (node.kind !== 'heading') {
            ids.push(`structure-note-${node.id}`);
        }
        if (this.inRowErrors(node).length > 0) {
            ids.push(`issue-${node.id}`);
        }
        if (node.skippedLevels > 0) {
            ids.push(`skip-${node.id}`);
        }
        return ids.length > 0 ? ids.join(' ') : nothing;
    }

    private renderRow(node: HeadingNode): TemplateResult {
        const isContainer = node.kind === 'container';
        const isDemoted = node.kind === 'demoted';
        const label =
            node.label !== ''
                ? node.label
                : this.placeholderLabel(
                      isContainer
                          ? 'mindfula11y.structure.headings.container'
                          : 'mindfula11y.structure.headings.unlabeled',
                      node.record ?? node.childTypeRecord,
                  );
        const editable = node.record !== null && node.record.editLink !== '';
        const inRowErrors = this.inRowErrors(node);

        const content = html`<div class="heading" id=${this.rowLabelId(node.id)}>
                ${this.renderLevelControl(node, label, editable)}
                <span class="text" ?data-empty=${node.label === ''}>
                    ${label}${
                        // Every row that renders no heading of its own — demoted
                        // tags and containers alike — carries the same state
                        // note. It rides on text, not styling: read in the row's
                        // flow and referenced by the row controls'
                        // aria-describedby (see describedby()).
                        node.kind !== 'heading'
                            ? html`<span class="note" id="structure-note-${node.id}"
                                  >${lll('mindfula11y.structure.headings.notInStructure')}</span
                              >`
                            : nothing
                    }${
                        // A container that anchors nothing yet explains itself:
                        // without this note the row is a setting with no visible
                        // effect anywhere near it.
                        isContainer && !this.anchorsHeadings(node)
                            ? html`<span class="note">${lll('mindfula11y.structure.headings.container.empty')}</span>`
                            : nothing
                    }
                </span>
            </div>
            ${this.renderChildLevelControl(node, label)} ${this.renderMeta(node, label, editable)}`;

        return this.renderHeadingRow({
            errors: inRowErrors,
            content,
            nodeId: node.id,
            relationId: node.relationId,
            container: isContainer,
            demoted: isDemoted,
            issueId: `issue-${node.id}`,
            issueOptions: (error: StructureError) => ({ showViewports: !this.hasSameViewports(error, node) }),
        });
    }

    /**
     * The row's trailing cell: layout badges and actions. Left out when it
     * would be empty — a grid item without content still takes a row gap.
     */
    private renderMeta(node: HeadingNode, label: string, editable: boolean): TemplateResult | typeof nothing {
        const badges = renderViewportBadges(node.viewports);
        const editLink = editable && this.hasRecord(node) ? this.renderEditLink(node, label) : nothing;
        const spinner = this.renderBusySpinner(node);
        if (badges === nothing && editLink === nothing && spinner === nothing) {
            return nothing;
        }
        return html`<div class="meta">
            ${badges}
            <span class="actions">${editLink} ${spinner}</span>
        </div>`;
    }

    /** The single row shell used by issue-only, ordinary heading and hidden-container rows. */
    private renderHeadingRow(options: HeadingRowOptions): TemplateResult {
        // The row surface takes the notice state of its worst finding, so the
        // border accent always matches the inline severity notices it carries.
        const worst = worstSeverity(options.errors, (error) => error.severity);
        return html`<div
            class="row"
            data-node-id=${options.nodeId ?? nothing}
            data-relation-id=${options.relationId ?? nothing}
            ?data-container=${options.container ?? false}
            ?data-demoted=${options.demoted ?? false}
            data-issue-state=${worst === undefined ? nothing : impactState(worst)}
        >
            ${options.content ?? nothing}
            ${
                options.errors.length > 0
                    ? this.renderIssueGroup(options.errors, {
                          className: 'row-issues',
                          id: options.issueId,
                          issueOptions: options.issueOptions,
                      })
                    : nothing
            }
        </div>`;
    }

    /** Whether issue viewport badges would merely repeat the affected row's badges. */
    private hasSameViewports(error: StructureError, node: HeadingNode): boolean {
        return (
            error.viewports.length === node.viewports.length &&
            error.viewports.every((viewport) => node.viewports.includes(viewport))
        );
    }

    private renderLevelControl(node: HeadingNode, label: string, editable: boolean): TemplateResult {
        // A relation owns the level even if unexpected record metadata is
        // present on the derived heading: never offer a misleading local edit.
        if (node.relation !== null) {
            const hasTarget = this.relationTargetExists(node);
            const content = this.renderRelationLevelContent(node, hasTarget);
            if (!hasTarget) {
                // The referenced publisher is not in this document, so retain
                // the explicit read-only explanation without a dead-end action.
                return html`<span class="chip level" data-relation data-relation-kind=${node.relation.kind}>${content}</span>`;
            }
            return html`<button
                type="button"
                class="chip level"
                data-relation
                data-relation-kind=${node.relation.kind}
                data-control="level"
                aria-describedby=${this.describedby(node)}
                @click=${(): void => this.handleRelationJump(node)}
            >
                ${content}
            </button>`;
        }

        // No availableTypes means the column is missing from the record type's showitem
        // (enrichment strips it) — an optionless select would be broken, fall through.
        if (editable && node.record !== null && Object.keys(node.availableTypes).length > 0) {
            const currentValue = node.record.storedValue ?? `h${node.level}`;
            return this.renderValueSelect(node, {
                id: `level-${node.id}`,
                className: 'level',
                ariaLabel: `${lll('mindfula11y.structure.headings.type')}: ${label}`,
                currentValue,
                options: this.buildLevelOptions(node.availableTypes, currentValue, node.level > 0 ? node.level : null),
            });
        }

        return html`<span class="chip level" data-locked>${this.renderLockedChip(this.levelChipLabel(node))}</span>`;
    }

    /**
     * Display text for a read-only level chip: the level label for headings;
     * for level-0 container/demoted rows the rendered non-heading type's label
     * (e.g. "Paragraph — not a heading"), falling back to the stored record
     * value — record-less relation-derived rows only carry the former — and to
     * a neutral dash when neither is known.
     */
    private levelChipLabel(node: HeadingNode): string {
        if (node.level > 0) {
            return this.headingLevelLabel(node.level);
        }
        const type = node.nonHeadingType ?? node.record?.storedValue ?? '';
        const typeLabel = type === '' ? '' : lll(`mindfula11y.structure.headings.level.${type}`);
        return typeLabel || '—';
    }

    /**
     * A derived level reads as the level plus an icon: a link when its source
     * is in this list (the chip is then a jump button), a lock when it is not.
     * The chip carries no visible explanation — it would repeat on every
     * derived row and crowd out the heading title, which is what an editor
     * scans for.
     *
     * Core renders icons `aria-hidden`, so the icon alone would say nothing.
     * The screen-reader text is therefore the only carrier of what the icon
     * means and must stay equivalent to it: which kind of source the level
     * comes from, that it cannot be changed here, and — only where the chip is
     * actually actionable — that activating it jumps to that source.
     */
    private renderRelationLevelContent(node: HeadingNode, hasTarget: boolean): TemplateResult {
        const relationKey =
            node.relation?.kind === 'ancestor'
                ? 'mindfula11y.structure.headings.relation.descendant'
                : 'mindfula11y.structure.headings.relation.sibling';
        return html`${this.levelChipLabel(node)}
            <typo3-backend-icon
                identifier=${hasTarget ? 'actions-link' : 'actions-lock'}
                size="small"
                aria-hidden="true"
            ></typo3-backend-icon>
            <span class="sr-only">
                ${lll(relationKey)}
                ${hasTarget ? lll('mindfula11y.structure.headings.relation.jump') : nothing}
            </span>`;
    }

    /**
     * Select writing the container-owned child-type column, rendered on the row
     * of the element that stores it: changing the children's level is visibly an
     * action on the container, and every derived row stays read-only with a jump
     * here. Omitted without editable coordinates (no perms, column not in the
     * record type's showitem, custom table without the column).
     */
    private renderChildLevelControl(node: HeadingNode, label: string): TemplateResult | typeof nothing {
        if (!this.hasChildLevelControl(node)) {
            return nothing;
        }
        const record = node.childTypeRecord;
        if (record === null) {
            return nothing;
        }
        const currentValue = record.storedValue ?? '';
        const childLevel = node.level > 0 ? node.level + 1 : null;
        // One field group: the visible label stays associated with the select
        // while the group changes from a mobile stack to a wider inline row.
        return html`<span class="child-control">
            <label id="child-level-label-${node.id}" class="child-label" for="child-level-${node.id}"
                >${lll('mindfula11y.structure.headings.childType')}</label
            >
            <span id="child-level-context-${node.id}" class="sr-only">: ${label}</span>
            ${this.renderValueSelect(node, {
                id: `child-level-${node.id}`,
                className: 'child-level',
                ariaLabelledby: `child-level-label-${node.id} child-level-context-${node.id}`,
                currentValue,
                options: this.buildLevelOptions(node.availableChildTypes, currentValue, childLevel),
                record,
                describedby: `child-level-note-${node.id}`,
            })}
            <span id="child-level-note-${node.id}" class="sr-only"
                >${lll('mindfula11y.structure.headings.childType.applies')}</span
            >
        </span>`;
    }

    private hasChildLevelControl(node: HeadingNode): boolean {
        return (
            node.childTypeRecord !== null &&
            node.childTypeRecord.editLink !== '' &&
            Object.keys(node.availableChildTypes).length > 0
        );
    }

    /** Same localized level label used by FormEngine options and every module badge. */
    private headingLevelLabel(level: number): string {
        return lll(`mindfula11y.structure.headings.level.h${level}`);
    }

    /**
     * Maps a level/child-type option map to display labels via levelOptionLabel(),
     * shared by the level and child-type selects (they differ only in the source
     * map and the effective level passed to the "automatic" option).
     */
    private buildLevelOptions(
        available: Record<string, string>,
        currentValue: string,
        effectiveLevel: number | null,
    ): Record<string, string> {
        return Object.fromEntries(
            Object.entries(available).map(([type, typeLabel]) => [
                type,
                this.levelOptionLabel(type, typeLabel, currentValue, effectiveLevel),
            ]),
        );
    }

    /**
     * Select option labels use the intent-based, translated TCA labels. A currently
     * selected "automatic" option carries the
     * effective level (own level for the level select, own level + 1 for the
     * child-type select), so the level stays visible in the collapsed select.
     * An effective level past H6 shows the paragraph label: HeadingType::increment() overflows
     * derived levels beyond h6 to a paragraph, so an H6 container's automatic
     * children must never be promised an "H7".
     */
    private levelOptionLabel(
        type: string,
        typeLabel: string,
        currentValue: string,
        effectiveLevel: number | null,
    ): string {
        if (type === '' && currentValue === '' && effectiveLevel !== null) {
            const effectiveLabel =
                effectiveLevel > 6
                    ? lll('mindfula11y.structure.headings.level.p')
                    : this.headingLevelLabel(effectiveLevel);
            return `${typeLabel}: ${effectiveLabel}`;
        }
        return typeLabel;
    }

    private handleRelationJump(node: HeadingNode): void {
        const targetId = node.relation?.targetRelationId ?? '';
        const rows =
            targetId === ''
                ? []
                : Array.from(
                      this.renderRoot.querySelectorAll<HTMLElement>(`[data-relation-id="${CSS.escape(targetId)}"]`),
                  );
        // A relation resolves to its nearest PRECEDING publisher — duplicate
        // relation ids re-register (HeadingRelationRegistry semantics, mirrored
        // by the analyzer) — so land on the last matching row above this
        // heading's own row, not the first match on the page.
        const own = this.renderRoot.querySelector(`[data-node-id="${CSS.escape(node.id)}"]`);
        const target =
            rows
                .filter(
                    (row) =>
                        own === null || (row.compareDocumentPosition(own) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
                )
                .at(-1) ??
            rows.at(0) ??
            null;
        if (target === null) {
            Notification.warning(
                lll('mindfula11y.structure.headings.relation.notFound'),
                lll('mindfula11y.structure.headings.relation.notFound.description'),
            );
            return;
        }
        // Descendants are controlled by the publisher's "Headings inside"
        // field when available; siblings derive from its own level field.
        this.focusRow(target, {
            preferredControl: node.relation?.kind === 'ancestor' ? 'child-level' : 'level',
            fallbackToOtherControls: false,
        });
    }
}

declare global {
    interface HTMLElementTagNameMap {
        'mindfula11y-heading-structure': HeadingStructure;
    }
}
