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

namespace MindfulMarkup\MindfulA11y\ViewHelpers;

/**
 * Heading ViewHelper to allow editing heading types using the heading structure module.
 *
 * This ViewHelper renders a heading element and adds data attributes with DB information
 * in case we use the heading structure backend module. The `relationId` argument can be used to cache and reference
 * the heading type for use by sibling or descendant headings.
 *
 * Use it unconditionally in templates: when the content is empty or `renderTag` is false
 * (e.g. header_layout "hidden"), nothing is output but the relation is still registered,
 * so the element keeps its logical heading level for descendants. The `childType`
 * argument (or the record's tx_mindfula11y_childheadingtype column) explicitly configures
 * the level descendant headings use verbatim — the only way a descendant can be an h1.
 *
 * Usage examples:
 *
 * The heading of the content element being rendered. Without `type` and `recordUid`, the
 * record (the translation's uid for translated content), the heading type and the child
 * type come from the row TYPO3 rendered the element from. Use it for one heading per
 * element, the element's own:
 * <mindfula11y:heading relationId="{data.uid}">{data.header}</mindfula11y:heading>
 *
 * The heading of another record, with the type passed from template data (saves a database query):
 * <mindfula11y:heading recordUid="{record.uid}" recordTableName="tx_myext_records" recordColumnName="headingtype" type="{record.headingtype}">{record.title}</mindfula11y:heading>
 *
 * A fixed heading that cannot be edited from the module:
 * <mindfula11y:heading type="h2">{data.header}</mindfula11y:heading>
 *
 * Container element publishing an explicit level for its children (renders nothing when
 * the header is empty, but children still derive their level):
 * <mindfula11y:heading relationId="{data.uid}" recordUid="{data.uid}" type="{data.tx_mindfula11y_headingtype}" childType="{data.tx_mindfula11y_childheadingtype}">{data.header}</mindfula11y:heading>
 *
 * Example using relationId for referencing in siblings/descendants:
 * <mindfula11y:heading relationId="mainHeading" type="h2">Main heading</mindfula11y:heading>
 * <mindfula11y:heading.sibling siblingId="mainHeading">Sibling at same level</mindfula11y:heading.sibling>
 * <mindfula11y:heading.descendant ancestorId="mainHeading" levels="1">Child heading</mindfula11y:heading.descendant>
 */
class HeadingViewHelper extends AbstractHeadingViewHelper
{
    /**
     * Initialize the ViewHelper arguments.
     */
    public function initializeArguments(): void
    {
        parent::initializeArguments();
        $this->registerArgument('relationId', 'string', 'The relation identifier for this heading (used for rendering related headings).', false, null);
        $this->registerCommonHeadingArguments();
        $this->registerChildTypeArguments();
    }

    /**
     * Renders the heading, as the content element's own one when the template
     * names neither a type nor a record (see adoptContentElement()).
     */
    public function render(): string
    {
        $this->adoptContentElement();

        return parent::render();
    }

    /**
     * Without a `type` and a record, this is the heading of the content element
     * being rendered: its record, heading type and child type stand in for the
     * arguments, read from the row TYPO3 already loaded. An explicit `type`
     * alone stays a static heading that names no record, and a row without the
     * heading-type column (a page's, for one) is no such element.
     */
    private function adoptContentElement(): void
    {
        if (!empty($this->arguments['type']) || !empty($this->arguments['recordUid'])) {
            return;
        }
        $record = $this->contentElementRecord();
        $relation = $this->contentElementRelation();
        if ($record === null || $relation === null) {
            return;
        }

        $this->arguments['recordTableName'] = $record['tableName'];
        $this->arguments['recordUid'] = $record['uid'];
        $this->arguments['type'] = $relation->type?->value;
        // An empty child type counts as given and means automatic.
        $this->arguments['childType'] ??= $relation->childType?->value ?? '';
    }

    /**
     * Makes the rendered heading known under its record, provided it carries an
     * `id` a landmark could point at.
     */
    protected function registerRenderedHeading(): void
    {
        $id = trim((string)$this->tag->getAttribute('id'));
        if ($id !== '' && $this->hasRecordInformation()) {
            $this->headingRelationRegistry->registerRenderedHeading(
                (string)$this->arguments['recordTableName'],
                (int)$this->arguments['recordUid'],
                $id,
            );
        }
    }

    /**
     * Adds the relationId and record coordinate data attributes for a validated
     * structure-analysis request.
     *
     * @return void
     */
    protected function addAnalysisDataAttributes(): void
    {
        if ($this->publishesRelation()) {
            $this->tag->addAttribute('data-mindfula11y-relation-id', (string)$this->arguments['relationId']);
        }

        $this->addRecordDataAttributes();
        $this->addChildTypeDataAttributesTo($this->tag);
    }
}
