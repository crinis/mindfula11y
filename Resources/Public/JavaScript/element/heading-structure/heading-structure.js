var __defProp = Object.defineProperty;
var __getOwnPropDesc = Object.getOwnPropertyDescriptor;
var __decorateClass = (decorators, target, key, kind) => {
  var result = kind > 1 ? void 0 : kind ? __getOwnPropDesc(target, key) : target;
  for (var i = decorators.length - 1, decorator; i >= 0; i--)
    if (decorator = decorators[i])
      result = (kind ? decorator(target, key, result) : decorator(result)) || result;
  if (kind && result) __defProp(target, key, result);
  return result;
};
import Notification from "@typo3/backend/notification.js";
import { lll } from "@typo3/core/lit-helper.js";
import { html, nothing } from "lit";
import { customElement } from "lit/decorators.js";
import { repeat } from "lit/directives/repeat.js";
import "@typo3/backend/element/icon-element.js";
import { impactState, renderViewportBadges, worstSeverity } from "../../lib/status-render.js";
import { HEADING_ERROR_KEYS } from "../../lib/structure/types.js";
import { StructureView } from "../structure-view/structure-view.js";
import componentStyles from "./heading-structure.css.js";
import { computeTreeLines } from "./tree-lines.js";
let HeadingStructure = class extends StructureView {
  constructor() {
    super(...arguments);
    this.controlSelector = '[data-control="level"], [data-control="child-level"]';
    this.emptyLabelKey = "mindfula11y.structure.headings.noHeadings";
    this.labelPrefix = "mindfula11y.structure.headings";
    /**
     * Relation ids of headings actually present in the analyzed document,
     * rebuilt per render: a suppressed container heading registers a relation
     * without leaving a DOM node, so a jump affordance targeting it would
     * dead-end in an "Ancestor not found" notice — such targets get no jump.
     */
    this.knownRelationIds = /* @__PURE__ */ new Set();
    /**
     * Node ids of publishers some rendered element derives its level FROM,
     * rebuilt per render: a container not in this set anchors no headings yet,
     * and its row says so instead of presenting a setting with no visible
     * effect. Tracked per publisher NODE, not per relation id: a duplicated id
     * (the same container rendered twice via shortcut records) resolves each
     * relation to its nearest preceding occurrence, so only that occurrence
     * counts as anchored.
     */
    this.anchoredNodeIds = /* @__PURE__ */ new Set();
  }
  renderNodes(nodes) {
    const known = /* @__PURE__ */ new Set();
    const publishers = /* @__PURE__ */ new Map();
    const derivers = [];
    this.collectRelationNodes(nodes, known, publishers, derivers);
    this.knownRelationIds = known;
    this.anchoredNodeIds = this.resolveAnchoredNodes(publishers, derivers);
    return this.renderTree(nodes);
  }
  /** Heading page errors render as rows in the same flat list as node errors. */
  renderPageErrors() {
    return this.nodes.length === 0 ? super.renderPageErrors() : nothing;
  }
  /**
   * One document walk collecting the relation participants: the ids some
   * node publishes (`known` — a jump target that resolves to a rendered
   * row), every publisher node per id, and every node deriving its level
   * from a relation.
   */
  collectRelationNodes(nodes, known, publishers, derivers) {
    for (const node of nodes) {
      if (node.relationId !== "") {
        known.add(node.relationId);
        const list = publishers.get(node.relationId) ?? [];
        list.push(node);
        publishers.set(node.relationId, list);
      }
      if ((node.relation?.targetRelationId ?? "") !== "") {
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
  resolveAnchoredNodes(publishers, derivers) {
    for (const list of publishers.values()) {
      list.sort((a, b) => a.documentOrder - b.documentOrder);
    }
    const anchored = /* @__PURE__ */ new Set();
    for (const deriver of derivers) {
      const list = publishers.get(deriver.relation?.targetRelationId ?? "") ?? [];
      const resolved = list.filter((node) => node.documentOrder < deriver.documentOrder).at(-1) ?? list.at(0);
      if (resolved !== void 0) {
        anchored.add(resolved.id);
      }
    }
    return anchored;
  }
  /** Whether any rendered element currently derives its level from this container occurrence. */
  anchorsHeadings(node) {
    return this.anchoredNodeIds.has(node.id);
  }
  relationTargetExists(node) {
    const targetId = node.relation?.targetRelationId ?? "";
    return targetId !== "" && this.knownRelationIds.has(targetId);
  }
  /**
   * The tree lines are computed over the finished flat list (see
   * computeTreeLines()), so the rows are collected first and rendered into
   * their list items second. Page-level findings precede the tree as
   * unindented rows that take no part in it.
   */
  renderTree(nodes) {
    const entries = this.flattenTree(nodes, 0);
    const lanesByRow = computeTreeLines(entries.map((entry) => entry.depth));
    const rows = entries.map((entry, index) => ({ entry, lanes: lanesByRow[index] ?? [] }));
    return html`<ol class="surface tree">
            ${this.pageErrors.map((error) => this.renderPageIssueItem(error))}
            ${repeat(
      rows,
      (row) => row.entry.key,
      (row) => this.renderListItem(row.entry, row.lanes)
    )}
        </ol>`;
  }
  /** A page-level heading finding has no affected node, so it becomes its own unindented issue row outside the tree. */
  renderPageIssueItem(error) {
    return this.renderListItem(
      {
        depth: 0,
        content: this.renderHeadingRow({ errors: [error], issueOptions: () => ({ pageScope: true }) }),
        issueKind: "page"
      },
      []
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
  flattenTree(nodes, parentLevel) {
    const entries = [];
    for (const node of nodes) {
      for (let missingLevel = node.level - node.skippedLevels; missingLevel < node.level; missingLevel++) {
        entries.push(this.placeholderEntry(node, missingLevel));
      }
      const level = node.kind === "heading" ? node.level : this.containerLevel(node, parentLevel);
      entries.push({
        key: node.id,
        depth: Math.max(0, level - 1),
        content: this.renderRow(node),
        focusLabelId: this.rowLabelId(node.id)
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
  containerLevel(node, parentLevel) {
    const childType = /^h([1-6])$/.exec(node.childTypeRecord?.storedValue ?? "");
    if (childType !== null) {
      return Number.parseInt(childType[1] ?? "0", 10) - 1;
    }
    return node.level > 0 ? node.level : parentLevel + 1;
  }
  /** Visible row content that names the native list-item focus fallback. */
  rowLabelId(nodeId) {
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
  renderListItem(item, lanes) {
    return html`<li
            class="node"
            data-issue-kind=${item.issueKind ?? nothing}
            data-focus-fallback=${item.focusLabelId ?? nothing}
            style="--mindfula11y-heading-structure-indent: ${item.depth}"
        >
            <span class="lanes" aria-hidden="true">
                ${lanes.map((state) => html`<span class="lane" data-line=${state === "none" ? nothing : state}></span>`)}
            </span>
            ${item.content}
        </li>`;
  }
  /**
   * Issue-only stand-in row for one skipped heading level, indented at the
   * missing level's own step. The level directly above the skipping heading
   * carries the `skip-…` id its describedby references.
   */
  placeholderEntry(node, missingLevel) {
    const error = node.errors.find((candidate) => candidate.key === HEADING_ERROR_KEYS.skippedLevel) ?? {
      key: HEADING_ERROR_KEYS.skippedLevel,
      severity: "moderate",
      nodeId: node.id,
      viewports: node.viewports
    };
    return {
      key: `${node.id}#missing-${missingLevel}`,
      depth: missingLevel - 1,
      content: this.renderHeadingRow({
        errors: [error],
        issueId: missingLevel === node.level - 1 ? `skip-${node.id}` : void 0,
        issueOptions: () => ({
          labelKey: "mindfula11y.structure.headings.error.skippedLevel.inline",
          labelArguments: [missingLevel]
        })
      }),
      issueKind: "missing-level"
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
  inRowErrors(node) {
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
  describedby(node) {
    const ids = [];
    if (node.kind !== "heading") {
      ids.push(`structure-note-${node.id}`);
    }
    if (this.inRowErrors(node).length > 0) {
      ids.push(`issue-${node.id}`);
    }
    if (node.skippedLevels > 0) {
      ids.push(`skip-${node.id}`);
    }
    return ids.length > 0 ? ids.join(" ") : nothing;
  }
  renderRow(node) {
    const isContainer = node.kind === "container";
    const isDemoted = node.kind === "demoted";
    const label = node.label !== "" ? node.label : this.placeholderLabel(
      isContainer ? "mindfula11y.structure.headings.container" : "mindfula11y.structure.headings.unlabeled",
      node.record ?? node.childTypeRecord
    );
    const editable = node.record !== null && node.record.editLink !== "";
    const inRowErrors = this.inRowErrors(node);
    const content = html`<div class="heading" id=${this.rowLabelId(node.id)}>
                ${this.renderLevelControl(node, label, editable)}
                <span class="text" ?data-empty=${node.label === ""}>
                    ${label}${// Every row that renders no heading of its own — demoted
    // tags and containers alike — carries the same state
    // note. It rides on text, not styling: read in the row's
    // flow and referenced by the row controls'
    // aria-describedby (see describedby()).
    node.kind !== "heading" ? html`<span class="note" id="structure-note-${node.id}"
                                  >${lll("mindfula11y.structure.headings.notInStructure")}</span
                              >` : nothing}${// A container that anchors nothing yet explains itself:
    // without this note the row is a setting with no visible
    // effect anywhere near it.
    isContainer && !this.anchorsHeadings(node) ? html`<span class="note">${lll("mindfula11y.structure.headings.container.empty")}</span>` : nothing}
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
      issueOptions: (error) => ({ showViewports: !this.hasSameViewports(error, node) })
    });
  }
  /**
   * The row's trailing cell: layout badges and actions. Left out when it
   * would be empty — a grid item without content still takes a row gap.
   */
  renderMeta(node, label, editable) {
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
  renderHeadingRow(options) {
    const worst = worstSeverity(options.errors, (error) => error.severity);
    return html`<div
            class="row"
            data-node-id=${options.nodeId ?? nothing}
            data-relation-id=${options.relationId ?? nothing}
            ?data-container=${options.container ?? false}
            ?data-demoted=${options.demoted ?? false}
            data-issue-state=${worst === void 0 ? nothing : impactState(worst)}
        >
            ${options.content ?? nothing}
            ${options.errors.length > 0 ? this.renderIssueGroup(options.errors, {
      className: "row-issues",
      id: options.issueId,
      issueOptions: options.issueOptions
    }) : nothing}
        </div>`;
  }
  /** Whether issue viewport badges would merely repeat the affected row's badges. */
  hasSameViewports(error, node) {
    return error.viewports.length === node.viewports.length && error.viewports.every((viewport) => node.viewports.includes(viewport));
  }
  renderLevelControl(node, label, editable) {
    if (node.relation !== null) {
      const hasTarget = this.relationTargetExists(node);
      const content = this.renderRelationLevelContent(node, hasTarget);
      if (!hasTarget) {
        return html`<span class="chip level" data-relation data-relation-kind=${node.relation.kind}>${content}</span>`;
      }
      return html`<button
                type="button"
                class="chip level"
                data-relation
                data-relation-kind=${node.relation.kind}
                data-control="level"
                aria-describedby=${this.describedby(node)}
                @click=${() => this.handleRelationJump(node)}
            >
                ${content}
            </button>`;
    }
    if (editable && node.record !== null && Object.keys(node.availableTypes).length > 0) {
      const currentValue = node.record.storedValue ?? `h${node.level}`;
      return this.renderValueSelect(node, {
        id: `level-${node.id}`,
        className: "level",
        ariaLabel: `${lll("mindfula11y.structure.headings.type")}: ${label}`,
        currentValue,
        options: this.buildLevelOptions(node.availableTypes, currentValue, node.level > 0 ? node.level : null)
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
  levelChipLabel(node) {
    if (node.level > 0) {
      return this.headingLevelLabel(node.level);
    }
    const type = node.nonHeadingType ?? node.record?.storedValue ?? "";
    const typeLabel = type === "" ? "" : lll(`mindfula11y.structure.headings.level.${type}`);
    return typeLabel || "\u2014";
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
  renderRelationLevelContent(node, hasTarget) {
    const relationKey = node.relation?.kind === "ancestor" ? "mindfula11y.structure.headings.relation.descendant" : "mindfula11y.structure.headings.relation.sibling";
    return html`${this.levelChipLabel(node)}
            <typo3-backend-icon
                identifier=${hasTarget ? "actions-link" : "actions-lock"}
                size="small"
                aria-hidden="true"
            ></typo3-backend-icon>
            <span class="sr-only">
                ${lll(relationKey)}
                ${hasTarget ? lll("mindfula11y.structure.headings.relation.jump") : nothing}
            </span>`;
  }
  /**
   * Select writing the container-owned child-type column, rendered on the row
   * of the element that stores it: changing the children's level is visibly an
   * action on the container, and every derived row stays read-only with a jump
   * here. Omitted without editable coordinates (no perms, column not in the
   * record type's showitem, custom table without the column).
   */
  renderChildLevelControl(node, label) {
    if (!this.hasChildLevelControl(node)) {
      return nothing;
    }
    const record = node.childTypeRecord;
    if (record === null) {
      return nothing;
    }
    const currentValue = record.storedValue ?? "";
    const childLevel = node.level > 0 ? node.level + 1 : null;
    return html`<span class="child-control">
            <label id="child-level-label-${node.id}" class="child-label" for="child-level-${node.id}"
                >${lll("mindfula11y.structure.headings.childType")}</label
            >
            <span id="child-level-context-${node.id}" class="sr-only">: ${label}</span>
            ${this.renderValueSelect(node, {
      id: `child-level-${node.id}`,
      className: "child-level",
      ariaLabelledby: `child-level-label-${node.id} child-level-context-${node.id}`,
      currentValue,
      options: this.buildLevelOptions(node.availableChildTypes, currentValue, childLevel),
      record,
      describedby: `child-level-note-${node.id}`
    })}
            <span id="child-level-note-${node.id}" class="sr-only"
                >${lll("mindfula11y.structure.headings.childType.applies")}</span
            >
        </span>`;
  }
  hasChildLevelControl(node) {
    return node.childTypeRecord !== null && node.childTypeRecord.editLink !== "" && Object.keys(node.availableChildTypes).length > 0;
  }
  /** Same localized level label used by FormEngine options and every module badge. */
  headingLevelLabel(level) {
    return lll(`mindfula11y.structure.headings.level.h${level}`);
  }
  /**
   * Maps a level/child-type option map to display labels via levelOptionLabel(),
   * shared by the level and child-type selects (they differ only in the source
   * map and the effective level passed to the "automatic" option).
   */
  buildLevelOptions(available, currentValue, effectiveLevel) {
    return Object.fromEntries(
      Object.entries(available).map(([type, typeLabel]) => [
        type,
        this.levelOptionLabel(type, typeLabel, currentValue, effectiveLevel)
      ])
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
  levelOptionLabel(type, typeLabel, currentValue, effectiveLevel) {
    if (type === "" && currentValue === "" && effectiveLevel !== null) {
      const effectiveLabel = effectiveLevel > 6 ? lll("mindfula11y.structure.headings.level.p") : this.headingLevelLabel(effectiveLevel);
      return `${typeLabel}: ${effectiveLabel}`;
    }
    return typeLabel;
  }
  handleRelationJump(node) {
    const targetId = node.relation?.targetRelationId ?? "";
    const rows = targetId === "" ? [] : Array.from(
      this.renderRoot.querySelectorAll(`[data-relation-id="${CSS.escape(targetId)}"]`)
    );
    const own = this.renderRoot.querySelector(`[data-node-id="${CSS.escape(node.id)}"]`);
    const target = rows.filter(
      (row) => own === null || (row.compareDocumentPosition(own) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
    ).at(-1) ?? rows.at(0) ?? null;
    if (target === null) {
      Notification.warning(
        lll("mindfula11y.structure.headings.relation.notFound"),
        lll("mindfula11y.structure.headings.relation.notFound.description")
      );
      return;
    }
    this.focusRow(target, {
      preferredControl: node.relation?.kind === "ancestor" ? "child-level" : "level",
      fallbackToOtherControls: false
    });
  }
};
HeadingStructure.styles = [...StructureView.viewStyles, componentStyles];
HeadingStructure = __decorateClass([
  customElement("mindfula11y-heading-structure")
], HeadingStructure);
export {
  HeadingStructure
};
