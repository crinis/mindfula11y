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

namespace MindfulMarkup\MindfulA11y\Service;

use MindfulMarkup\MindfulA11y\Domain\Model\CreateScanDemand;
use MindfulMarkup\MindfulA11y\Enum\ScanMode;
use MindfulMarkup\MindfulA11y\Exception\ScanApiRequestException;
use MindfulMarkup\MindfulA11y\Exception\ScanCreationException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Creates accessibility scans from validated, authorized demands.
 *
 * Owns everything between authorization and the JSON response: assembling
 * the URL list and scanner options, calling the scan API, and persisting the
 * returned scan id on the page record. Callers authorize first — this
 * service assumes the demand's signature, user, workspace, language, page
 * access (including edit access to the page: the scan id is written to its
 * row), and TSconfig gates have been verified — except for the AI review's
 * scan-mode gate, which needs the URL list assembled here.
 */
final readonly class ScanCreationService
{
    public function __construct(
        private ScanApiService $scanApiService,
        private ModuleSettingsService $moduleSettingsService,
        private PagePreviewService $pagePreviewService,
        private SiteLanguageService $siteLanguageService,
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * @param array<string, mixed> $page Workspace-overlaid (and, for translations, localized) page record.
     * @param array<string, mixed> $pageTsConfig Converted Page TSconfig of the demand's page.
     * @param bool $aiAuditRequested Whether the editor asked for the AI review (hasAiAuditAccess() already checked).
     * @param list<string>|null $aiAuditSkills Skill selection when an AI audit was requested and allowed.
     * @return array{scanId: string, status: string}
     * @throws ScanCreationException Carries the label key, HTTP status, and optional description for the error response.
     */
    public function create(
        CreateScanDemand $demand,
        array $page,
        array $pageTsConfig,
        bool $aiAuditRequested,
        ?array $aiAuditSkills,
    ): array {
        if (!$this->scanApiService->isConfigured()) {
            throw new ScanCreationException('scan.error.notConfigured', 500);
        }

        $scanUrls = $this->buildScanUrls($demand, $page);

        // MindfulAPI rejects a longer url_list with a bare validation error;
        // refused here with a message that tells the editor what to change.
        if (count($scanUrls) > ScanApiService::MAX_URL_LIST_URLS) {
            throw new ScanCreationException('scan.error.tooManyPages', 400);
        }

        // Page TSconfig lists the scan modes the AI review may run for, and
        // MindfulAPI gates the review on the mode it receives — which depends
        // on the URLs the scope resolved to (a page tree of one page goes out
        // as single_url). Checked on exactly that mode, before the API call.
        if ($aiAuditRequested && !in_array(
            ScanMode::forRequest($demand->getCrawl(), count($scanUrls)),
            $this->moduleSettingsService->getAiAuditScanModes($pageTsConfig),
            true,
        )) {
            throw new ScanCreationException('scan.error.aiAuditScanModeNotAllowed', 403);
        }

        $crawlOptions = [];
        if ($demand->getCrawl()) {
            // Restrict the crawl to the selected language's URL space via a glob pattern.
            // The base URL is derived from the TYPO3 site configuration — not user-supplied input.
            // Without a resolvable base the crawl is refused (fail closed): an unscoped
            // crawl would follow links anywhere the start page leads.
            $base = $this->siteLanguageService->getAbsoluteLanguageBase($demand->getPageId(), $demand->getLanguageId());
            if ($base === null) {
                throw new ScanCreationException('scan.error.createFailed', 500);
            }
            $crawlOptions['globs'] = [self::escapeGlob($base) . '/**'];
            // That glob also matches other languages whose bases are nested
            // below this one (`/fr/` under a default language at `/`), so their
            // URL spaces are excluded. maxPages/maxDepth stay unset: MindfulAPI's
            // defaults apply.
            $nestedBases = $this->siteLanguageService->getNestedLanguageBases($demand->getPageId(), $demand->getLanguageId());
            if ($nestedBases !== []) {
                $crawlOptions['excludeGlobs'] = [self::nestedBasesGlob($base, $nestedBases)];
            }
        }

        // Read basic auth credentials from the site configuration / PageTS (server-side only,
        // never from client input).
        $scanOptions = [];
        $basicAuth = $this->moduleSettingsService->getScanBasicAuth($demand->getPageId(), $pageTsConfig);
        if ($basicAuth !== null) {
            $scanOptions['basicAuth'] = $basicAuth;
        }

        try {
            $scanData = $this->scanApiService->createScan(
                $scanUrls,
                $demand->getCrawl(),
                $crawlOptions,
                $scanOptions,
                $aiAuditRequested,
                $aiAuditSkills,
            );
        } catch (ScanApiRequestException $exception) {
            if ($exception->isUnreachable()) {
                throw new ScanCreationException('scan.error.apiNotReachable', 503);
            }
            // Surface the API's own explanation (e.g. "AI audit is not enabled
            // on this server.") so editors see an actionable message.
            $status = $exception->getStatusCode() >= 400 && $exception->getStatusCode() < 500 ? 400 : 500;
            $description = $exception->getProblemDetail() !== '' ? $exception->getProblemDetail() : null;
            throw new ScanCreationException('scan.error.createFailed', $status, $description);
        }

        if (null === $scanData || !isset($scanData['id'])) {
            throw new ScanCreationException('scan.error.createFailed', 500);
        }

        $scanId = (string)$scanData['id'];
        if (!$this->storeScanId((int)$page['uid'], $scanId)) {
            throw new ScanCreationException('scan.error.storeFailed', 500);
        }

        return [
            'scanId' => $scanId,
            'status' => (string)($scanData['status'] ?? 'pending'),
        ];
    }

    /**
     * One crawl glob matching the nested language bases and everything below
     * them: `https://example.com/fr{,/**}` for one, `https://example.com/{fr,de}{,/**}`
     * for several — a single pattern, as MindfulAPI accepts at most 20 exclude
     * globs. `{,/**}` matches the bare base as well as the paths below it.
     *
     * @param non-empty-list<string> $nestedBases Absolute bases below $base, without trailing slash.
     */
    private static function nestedBasesGlob(string $base, array $nestedBases): string
    {
        $paths = array_map(
            static fn(string $nestedBase): string => self::escapeGlob(substr($nestedBase, strlen($base) + 1)),
            $nestedBases,
        );

        return self::escapeGlob($base) . '/' . (count($paths) === 1 ? $paths[0] : '{' . implode(',', $paths) . '}') . '{,/**}';
    }

    /**
     * $text as a literal in a crawl glob. MindfulAPI matches globs with
     * minimatch, where these characters are pattern syntax — a comma in a
     * language base (valid in a URL path, and left unencoded by TYPO3) would
     * otherwise split a brace alternative and exclude the wrong URL spaces.
     * minimatch takes a backslash as escape.
     */
    private static function escapeGlob(string $text): string
    {
        return addcslashes($text, '\\*?[]{}(),!+@');
    }

    /**
     * @param array<string, mixed> $page
     * @return list<string>
     * @throws ScanCreationException
     */
    private function buildScanUrls(CreateScanDemand $demand, array $page): array
    {
        if ($demand->getCrawl()) {
            // For crawl mode the API discovers pages from the start URL - only valid on site root pages
            if (!(bool)($page['is_siteroot'] ?? false)) {
                throw new ScanCreationException('scan.error.crawlNotRootPage', 403);
            }
            return [$demand->getPreviewUrl()];
        }

        $scanUrls = [];
        if ($demand->getPageLevels() > 0) {
            $scanUrls = $this->pagePreviewService->generatePageUrls(
                $demand->getPageId(),
                $demand->getLanguageId(),
                $demand->getPageLevels(),
            );
            // generatePageUrls() skips frontend-restricted pages. When nothing
            // is left and the start page itself is restricted, falling back to
            // its preview URL would scan the login wall — refuse it like the
            // single-page gate in ScanAjaxController::createAction().
            if (empty($scanUrls) && !$this->pagePreviewService->isPageFrontendAccessible($page)) {
                throw new ScanCreationException('scan.error.pageRestricted', 403);
            }
        }

        // Always include the current page's preview URL
        return empty($scanUrls) ? [$demand->getPreviewUrl()] : $scanUrls;
    }

    /**
     * Store the scan id on the page row — written directly, not through
     * DataHandler: it is the scan feature's bookkeeping, and with
     * `scan.autoCreate` it happens when an editor merely opens the page. A
     * DataHandler save would count as an edit of the page (new `tstamp`,
     * flushed caches, a history entry in the editor's name).
     */
    private function storeScanId(int $pageUid, string $scanId): bool
    {
        return $this->connectionPool->getConnectionForTable('pages')->update(
            'pages',
            [
                ScanStateService::FIELD_SCAN_ID => $scanId,
                ScanStateService::FIELD_SCAN_UPDATED => time(),
            ],
            ['uid' => $pageUid],
            [
                ScanStateService::FIELD_SCAN_ID => Connection::PARAM_STR,
                ScanStateService::FIELD_SCAN_UPDATED => Connection::PARAM_INT,
            ],
        ) === 1;
    }
}
