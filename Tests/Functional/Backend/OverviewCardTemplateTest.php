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
 */

namespace MindfulMarkup\MindfulA11y\Tests\Functional\Backend;

use MindfulMarkup\MindfulA11y\Tests\Functional\AbstractAuthorizationTestCase;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;

/**
 * The overview card decides once whether it has anything to show and then
 * once per row; the two decisions must agree, or a row that would render is
 * hidden together with the whole card.
 */
final class OverviewCardTemplateTest extends AbstractAuthorizationTestCase
{
    /**
     * @param array<string, mixed> $variables
     */
    private function renderCard(array $variables): string
    {
        $view = $this->get(ViewFactoryInterface::class)->create(new ViewFactoryData(
            templatePathAndFilename: GeneralUtility::getFileAbsFileName(
                'EXT:mindfula11y/Resources/Private/Partials/Backend/Overview.html'
            ),
        ));
        $view->assignMultiple($variables + [
            'headingLevel' => 2,
            'hasMissingAltTextAccess' => false,
            'fileReferenceCount' => 0,
            'previewUrl' => '',
            'hasHeadingStructureAccess' => false,
            'hasLandmarkStructureAccess' => false,
            'hasScanAccess' => false,
            'scanId' => null,
            'createScanDemand' => null,
        ]);

        return $view->render();
    }

    /**
     * A stored scan stays viewable for an editor who cannot start one: in a
     * workspace (scans are live-only) or without edit rights on the page.
     */
    public function testStoredScanShowsWithoutACreateDemand(): void
    {
        $html = $this->renderCard(['hasScanAccess' => true, 'scanId' => 'scan-1', 'scanUri' => '/scan']);

        self::assertStringContainsString('<mindfula11y-scan-issue-count', $html);
        self::assertStringContainsString('scan-id="scan-1"', $html);
    }

    public function testCardIsOmittedWhenNothingApplies(): void
    {
        self::assertStringNotContainsString('callout', $this->renderCard(['hasScanAccess' => true]));
    }

    /**
     * In the page module an empty card is simply absent. The module's own
     * Overview has nothing else on the page: it asks for a notice instead of
     * rendering blank (a folder, a page with every check switched off).
     */
    public function testNothingToCheckIsSaidWhereTheCallerAsksForIt(): void
    {
        $html = $this->renderCard(['hasScanAccess' => true, 'headingLevel' => 1, 'explainEmpty' => true]);

        self::assertMatchesRegularExpression('#<h1>\s*Nothing to check on this page\s*</h1>#', $html);
    }

    /**
     * The notice also shows for a regular page whose checks are switched off
     * or withheld from this editor: it must not state that the page has no
     * frontend view or that no images were found, which nobody looked at.
     */
    public function testNothingToCheckClaimsNothingAboutThePage(): void
    {
        $html = $this->renderCard([
            'previewUrl' => 'https://example.com/page',
            'headingLevel' => 1,
            'explainEmpty' => true,
        ]);

        self::assertStringContainsString('Nothing to check on this page', $html);
        self::assertStringNotContainsString('This page has no frontend view', $html);
        self::assertStringNotContainsString('were found', $html);
    }
}
