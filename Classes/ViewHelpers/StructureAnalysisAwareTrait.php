<?php

declare(strict_types=1);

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

namespace MindfulMarkup\MindfulA11y\ViewHelpers;

use MindfulMarkup\MindfulA11y\Domain\Model\StructureAnalysisTicket;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3Fluid\Fluid\Core\ViewHelper\TagBuilder;

/**
 * Shared structure-analysis request handling for tag-based ViewHelpers.
 *
 * Requires the consuming class to extend (or otherwise provide) TYPO3Fluid's
 * AbstractTagBasedViewHelper: uses `$this->tag`, `$this->arguments` and
 * `$this->renderingContext` inherited from there.
 */
trait StructureAnalysisAwareTrait
{
    /**
     * Registers the record coordinate arguments (recordUid, recordTableName,
     * recordColumnName) read by hasRecordInformation()/addRecordDataAttributes(),
     * shared by all structure-analysis aware ViewHelpers.
     *
     * @param string $columnDescription Family-specific description of the recordColumnName argument.
     * @param string $columnDefault Family-specific default value of the recordColumnName argument.
     */
    protected function registerRecordArguments(string $columnDescription, string $columnDefault): void
    {
        $this->registerArgument('recordUid', 'int', 'The UID of the record that is being rendered.', false, null);
        $this->registerArgument('recordTableName', 'string', 'Database table name of the record being rendered. (Defaults to tt_content)', false, 'tt_content');
        $this->registerArgument('recordColumnName', 'string', $columnDescription, false, $columnDefault);
    }

    /**
     * Returns the current PSR-7 request from the rendering context, if available.
     *
     * @return ServerRequestInterface|null The current request or null if not available.
     */
    protected function getRequest(): ?ServerRequestInterface
    {
        if ($this->renderingContext->hasAttribute(ServerRequestInterface::class)) {
            return $this->renderingContext->getAttribute(ServerRequestInterface::class);
        }
        return null;
    }

    /**
     * Checks if this request carries a validated structure-analysis capability.
     *
     * @return bool True for an authenticated structure analysis request, false otherwise.
     */
    protected function isStructureAnalysisRequest(): bool
    {
        $request = $this->getRequest();
        return $request !== null && StructureAnalysisTicket::fromRequest($request) !== null;
    }

    /**
     * The content element being rendered, when its row has the column this
     * ViewHelper stores its value in (`recordColumnName`) — a page template's
     * row, for one, has not.
     */
    protected function contentElement(): ?ContentObjectRenderer
    {
        $contentObject = $this->getRequest()?->getAttribute('currentContentObject');

        return $contentObject instanceof ContentObjectRenderer
            && array_key_exists((string)$this->arguments['recordColumnName'], $contentObject->data)
            ? $contentObject
            : null;
    }

    /**
     * Table and uid of the content element being rendered. A translated
     * element counts by its translation's uid, the one editing has to target.
     *
     * @return array{tableName: string, uid: int}|null
     */
    protected function contentElementRecord(): ?array
    {
        $contentObject = $this->contentElement();
        $tableName = (string)$contentObject?->getCurrentTable();
        $row = $contentObject?->data ?? [];
        // The translation's uid as core reads it too (FileCollector): among the
        // computed properties of a row that comes from a Record object, else
        // in `_LOCALIZED_UID` of an overlaid database row.
        $uid = (int)($row['_computed']['localizedUid'] ?? $row['_LOCALIZED_UID'] ?? $row['uid'] ?? 0);

        return $tableName !== '' && $uid > 0 ? ['tableName' => $tableName, 'uid' => $uid] : null;
    }

    /**
     * Check if data to fetch the record information is available.
     *
     * @return bool True if record information is available, false otherwise.
     */
    protected function hasRecordInformation(): bool
    {
        return !empty($this->arguments['recordUid'])
            && !empty($this->arguments['recordTableName'])
            && !empty($this->arguments['recordColumnName']);
    }

    /**
     * Adds the record coordinate data attributes (table name, column name, UID) to the
     * given tag (defaulting to $this->tag), if record information is available. Used by
     * structure-analysis requests to resolve edit links and TCA options for the rendered
     * element.
     *
     * @param TagBuilder|null $tag Target tag; defaults to the ViewHelper's own $this->tag.
     * @return void
     */
    protected function addRecordDataAttributes(?TagBuilder $tag = null): void
    {
        if ($this->hasRecordInformation()) {
            $tag ??= $this->tag;
            $tag->addAttribute('data-mindfula11y-record-table-name', $this->arguments['recordTableName']);
            $tag->addAttribute('data-mindfula11y-record-column-name', $this->arguments['recordColumnName']);
            $tag->addAttribute('data-mindfula11y-record-uid', $this->arguments['recordUid']);
        }
    }
}
