<?php
declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2025  Mindful Markup, Felix Spittel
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

namespace MindfulMarkup\MindfulA11y\ViewHelpers\Heading;

use MindfulMarkup\MindfulA11y\Domain\Model\HeadingRelation;
use MindfulMarkup\MindfulA11y\Enum\HeadingType;
use MindfulMarkup\MindfulA11y\ViewHelpers\AbstractHeadingViewHelper;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * Renders a heading tag as a descendant of an ancestor heading.
 *
 * Without an `ancestorId`, the ancestor is the content element being rendered: its stored heading type and child type
 * give the level, with no ids to wire and independent of rendering order and page cache (see resolveAncestorRelation()).
 * With an `ancestorId`, the heading relation previously registered for that ancestor is used (see
 * HeadingRelationRegistry's class docblock for the "must render before" ordering constraint this depends on). If the ancestor comes after, the heading type cannot be determined
 * from the registry, and you must provide the `type` argument or the record arguments (`recordUid`, `recordTableName`, `recordColumnName`).
 *
 * When the ancestor relation carries an explicitly configured child type (its `childType` argument or
 * tx_mindfula11y_childheadingtype column), that type names this heading's own level: it is used verbatim with the
 * default `levels` of 1 (which is also the only way a descendant can render as h1), and deeper `levels` continue
 * from it (childType + levels - 1). Otherwise the ancestor's own level is incremented by `levels` (e.g. h2 → h3).
 * If the increment would exceed h6, it falls back to <p>.
 * An explicit `type` argument is NOT incremented - it is used verbatim as the tag name, same as HeadingViewHelper and SiblingViewHelper (this matches the
 * argument's documented "the value will be rendered directly" semantics shared by all three heading ViewHelpers).
 *
 * A `relationId` argument registers this heading's own relation, so nested descendants can derive from it and the
 * hierarchy composes one level per nesting.
 *
 * During a validated structure-analysis request, a data attribute with the ancestorId — or, without one, with the record
 * the heading derives from — is added; the heading-structure module renders derived rows read-only with a jump to the
 * container row that owns the shared child-type column.
 *
 * Resolution cascade (see AbstractHeadingViewHelper::resolveHeadingType()):
 * - If the `type` argument is provided, it is validated and used directly, unincremented, as the tag name.
 * - Otherwise, if the `ancestorId` argument refers to an ancestor that appears before this ViewHelper in the template,
 *   the ancestor's configured child type (verbatim + levels - 1) or its own level (+ levels) is used as the tag name.
 * - If neither of the above applies, but record arguments are provided, the record's child type or heading type is resolved from the database by the same rule.
 * - Without an `ancestorId` and record arguments, the content element being rendered is the ancestor, by the same rule.
 * - If none of these sources are available, the default tag is used.
 *
 * Example usage:
 * <mindfula11y:heading.descendant ancestorId="{relationId}" levels="1">Content</mindfula11y:heading.descendant>
 *
 * Nested composition:
 * <mindfula11y:heading.descendant ancestorId="container-1" relationId="child-1">Child</mindfula11y:heading.descendant>
 * <mindfula11y:heading.descendant ancestorId="child-1">Grandchild, one level deeper</mindfula11y:heading.descendant>
 */
class DescendantViewHelper extends AbstractHeadingViewHelper
{
    /**
     * Whether the current render's level came from the ancestor's configured child type
     * (verbatim semantics) rather than from incrementing a resolved level.
     */
    protected bool $resolvedFromChildType = false;

    /**
     * Registers all arguments for the DescendantViewHelper, including ancestor reference and heading increment.
     *
     * @return void
     */
    public function initializeArguments(): void
    {
        parent::initializeArguments();
        $this->registerArgument('ancestorId', 'string', 'The relationId of the heading ancestor. Without it, the ancestor is the content element being rendered.', false, null);
        $this->registerArgument('levels', 'int', 'How many levels to increment the heading type.', false, 1);
        $this->registerArgument('relationId', 'string', 'Registers this heading under this identifier so nested descendant/sibling headings can derive from it.', false, null);
        $this->registerCommonHeadingArguments();
        $this->registerChildTypeArguments();
    }

    /**
     * Resets the per-render resolution state: Fluid reuses ViewHelper instances across
     * loop iterations, and resolveRelatedHeadingType() is skipped entirely when an
     * explicit `type` argument is given — stale state would leak into
     * addAnalysisDataAttributes() otherwise.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->resolvedFromChildType = false;
    }

    /**
     * Resolves the heading type from the ancestor's relation: an explicitly
     * configured child type wins (verbatim semantics, see transformResolvedType()),
     * otherwise the ancestor's own level is used (increment semantics). Null when the
     * ancestor is unknown or has no type at all.
     *
     * @return HeadingType|null
     */
    protected function resolveRelatedHeadingType(): ?HeadingType
    {
        $relation = $this->resolveAncestorRelation();

        if (null !== $relation?->childType) {
            $this->resolvedFromChildType = true;
            return $relation->childType;
        }

        return $relation?->type;
    }

    /**
     * The relation this heading derives from. Each source yields what the
     * ancestor's own heading registers, so the level does not depend on which
     * one answers:
     *
     * 1. the heading registered under `ancestorId` in this render pass;
     * 2. the record named by the record arguments — an uncached plugin on a
     *    cached page renders alone, with nothing registered;
     * 3. without an `ancestorId`, the content element being rendered.
     *
     * A named ancestor that does not resolve is not replaced by the content
     * element: a wrong id or rendering order stays visible as the default tag.
     */
    private function resolveAncestorRelation(): ?HeadingRelation
    {
        $ancestorId = $this->ancestorId();
        $relation = $ancestorId === '' ? null : $this->headingRelationRegistry->resolve($ancestorId);
        if ($relation !== null) {
            return $relation;
        }
        if ($this->hasRecordInformation()) {
            return $this->recordRelation();
        }

        return $ancestorId === '' ? $this->contentElementRelation() : null;
    }

    /**
     * The relation of the record named by the record arguments.
     */
    private function recordRelation(): HeadingRelation
    {
        return new HeadingRelation(
            // A record without a stored type renders its heading as the
            // default tag; the resolver does not tell it from a missing one.
            type: $this->resolveRecordHeadingType(
                (int)$this->arguments['recordUid'],
                (string)$this->arguments['recordTableName'],
                (string)$this->arguments['recordColumnName'],
            ) ?? HeadingType::from($this->tagName),
            childType: $this->resolveRecordChildType(),
        );
    }

    /**
     * The relation of the content element being rendered, read from the row
     * TYPO3 already loaded for it: no ids to wire between templates, no
     * rendering order and no query.
     */
    private function contentElementRelation(): ?HeadingRelation
    {
        $row = $this->contentElement()?->data;
        if ($row === null) {
            return null;
        }

        return new HeadingRelation(
            // An element without a stored type renders its heading as the default tag.
            type: HeadingType::tryFrom((string)$row[(string)$this->arguments['recordColumnName']]) ?? HeadingType::from($this->tagName),
            childType: HeadingType::tryFrom((string)($row[(string)$this->arguments['childTypeColumnName']] ?? '')),
        );
    }

    /**
     * The content element being rendered, when its row has the heading-type
     * column (`recordColumnName`) — a page template's row, for one, has not.
     */
    private function contentElement(): ?ContentObjectRenderer
    {
        $contentObject = $this->getRequest()?->getAttribute('currentContentObject');

        return $contentObject instanceof ContentObjectRenderer
            && array_key_exists((string)$this->arguments['recordColumnName'], $contentObject->data)
            ? $contentObject
            : null;
    }

    /**
     * The record this heading derives from when it names no ancestor: the
     * record arguments, else the content element being rendered. A translated
     * element counts by its translation's uid, the one its own heading is
     * annotated with.
     *
     * @return array{tableName: string, uid: int}|null
     */
    private function ancestorRecord(): ?array
    {
        if ($this->hasRecordInformation()) {
            return ['tableName' => (string)$this->arguments['recordTableName'], 'uid' => (int)$this->arguments['recordUid']];
        }
        $contentObject = $this->contentElement();
        $tableName = (string)$contentObject?->getCurrentTable();
        $row = $contentObject?->data ?? [];
        // The translation's uid as core reads it too: among the computed
        // properties of TYPO3 14's record rendering, in `_LOCALIZED_UID` of the
        // classic one.
        $uid = (int)($row['_computed']['localizedUid'] ?? $row['_LOCALIZED_UID'] ?? $row['uid'] ?? 0);

        return $tableName !== '' && $uid > 0 ? ['tableName' => $tableName, 'uid' => $uid] : null;
    }

    /**
     * Cast: Fluid 4 (TYPO3 13) passes an integer value (e.g. {data.uid}) into
     * string-typed arguments uncast; Fluid 5 (TYPO3 14) casts it.
     */
    private function ancestorId(): string
    {
        return (string)($this->arguments['ancestorId'] ?? '');
    }

    /**
     * Increments a registry- or record-resolved heading type by the `levels` argument.
     * An ancestor-configured child type names this heading's own level, so it is
     * incremented by one less (verbatim at the default levels=1). Not applied to an
     * explicit `type` argument (see resolveHeadingType()).
     *
     * @param HeadingType $type
     * @return HeadingType
     */
    protected function transformResolvedType(HeadingType $type): HeadingType
    {
        // Cast at the boundary: Fluid 4 (TYPO3 13) passes a numeric string
        // into the int-typed argument uncast.
        $levels = (int)($this->arguments['levels'] ?? 1);
        return $type->increment($this->resolvedFromChildType ? $levels - 1 : $levels);
    }

    /**
     * Adds the ancestor reference and this heading's own relation-id and
     * child-type coordinates (when it is a container itself). Derived rows carry
     * nothing editable — the ancestor's container row owns the child-type select,
     * and the ancestor reference drives the module's jump affordance: the
     * ancestor-id, or without one the ancestor's record, which the module pairs
     * with that record's own heading.
     *
     * @return void
     */
    protected function addAnalysisDataAttributes(): void
    {
        if ($this->ancestorId() !== '') {
            $this->tag->addAttribute('data-mindfula11y-ancestor-id', $this->ancestorId());
        } elseif (($ancestorRecord = $this->ancestorRecord()) !== null) {
            $this->tag->addAttribute('data-mindfula11y-ancestor-table-name', $ancestorRecord['tableName']);
            $this->tag->addAttribute('data-mindfula11y-ancestor-uid', (string)$ancestorRecord['uid']);
        }

        if ($this->publishesRelation()) {
            $this->tag->addAttribute('data-mindfula11y-relation-id', (string)$this->arguments['relationId']);
        }

        $this->addChildTypeDataAttributesTo($this->tag);
    }
}
