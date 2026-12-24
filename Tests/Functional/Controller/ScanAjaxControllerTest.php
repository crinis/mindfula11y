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

namespace MindfulMarkup\MindfulA11y\Tests\Functional\Controller;

use MindfulMarkup\MindfulA11y\Controller\ScanAjaxController;
use MindfulMarkup\MindfulA11y\Domain\Model\CreateScanDemand;
use MindfulMarkup\MindfulA11y\Service\BackendUserProvider;
use MindfulMarkup\MindfulA11y\Service\DemandSignatureService;
use MindfulMarkup\MindfulA11y\Service\ExistingScanAuthorizationService;
use MindfulMarkup\MindfulA11y\Service\ExtensionSettings;
use MindfulMarkup\MindfulA11y\Service\ModuleSettingsService;
use MindfulMarkup\MindfulA11y\Service\PagePreviewService;
use MindfulMarkup\MindfulA11y\Service\PermissionService;
use MindfulMarkup\MindfulA11y\Service\RecordSnapshotService;
use MindfulMarkup\MindfulA11y\Service\ScanApiService;
use MindfulMarkup\MindfulA11y\Service\ScanCreationService;
use MindfulMarkup\MindfulA11y\Service\ScanDemandFactory;
use MindfulMarkup\MindfulA11y\Service\ScanStateService;
use MindfulMarkup\MindfulA11y\Service\SiteLanguageService;
use MindfulMarkup\MindfulA11y\Tests\Functional\AbstractAuthorizationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Backend\Routing\PreviewUriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Authorization coverage of the accessibility-scan AJAX endpoints
 * (createAction, getAction, reportAction, cancelAction).
 *
 * The external scanner API is deliberately unconfigured in the functional
 * test instance (no ExtensionConfiguration for 'scannerApiUrl' is written by
 * any fixture) — ScanApiService::isConfigured() is therefore always false.
 * This is the suite's positive discriminator: a demand/request that clears
 * every authorization gate does not succeed (201/200), it reaches the
 * upstream-failure branch of the corresponding service:
 *  - createAction: ScanCreationService::create() throws
 *    ScanCreationException('scan.error.notConfigured', 500) as its very
 *    first statement, before touching page trees or site configuration.
 *  - getAction: ScanApiService::getScan() -> sendRequest() returns null ->
 *    controller answers errorResponse('scan.error.getFailed', 500).
 *  - cancelAction: ScanApiService::cancelScan() -> sendRequest() returns
 *    null -> controller answers errorResponse('scan.error.cancelFailed', 500).
 * Every "authorized, ends in upstream failure" assertion below targets one
 * of those three exact outcomes, never a bare "not 4xx". Tests of what the
 * scanner is sent, or of how its answers are passed on, wire a stubbed
 * scanner instead (controllerWithScannerAnswering()).
 *
 * Uses only the shared AuthorizationScenario.csv fixture (pages 10 editable,
 * 11 show-only, 12 edit-locked, 14 no-access, 15 hidden, 17 scan-disabled via
 * TSconfig, 19 aiAudit-enabled via TSconfig, 20 outside every db mount, 30 =
 * fr translation of 10; users 2 full editor, 3 no module, 6 default-language
 * only, 8 no pages tables_modify, 10 second full editor), plus
 * ScanSupplement.csv (page 500 = fr translation of the scan-disabled page 17)
 * for the translation-stored scan-id scenarios, and the AI-review pages below
 * page 19: 501 (lists single_url and url_list; child 503) and the leaf 502.
 */
final class ScanAjaxControllerTest extends AbstractAuthorizationTestCase
{
    /** @var list<array<string, mixed>> Request bodies a stubbed scanner received (see controllerWithScannerAnswering()). */
    private array $sentScannerRequestBodies = [];

    /** @var list<string> */
    private array $sentScannerRequestUris = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/ScanSupplement.csv');
        // Preview URL / site resolution is exercised by some code paths
        // reached before the scan-API-unconfigured short circuit (e.g.
        // page/language lookups), so the site must exist even though the
        // scan-creation call itself never reaches URL building.
        $this->writeDefaultSiteConfiguration();
    }

    private function controller(): ScanAjaxController
    {
        return $this->get(ScanAjaxController::class);
    }

    private function currentPreviewUrl(int $pageId, int $languageId = 0): string
    {
        $page = $languageId > 0
            ? $this->get(PagePreviewService::class)->getLocalizedPageRecord($pageId, $languageId)
            : BackendUtility::getRecordWSOL('pages', $pageId);
        self::assertIsArray($page);
        $uri = PreviewUriBuilder::create($page)->buildUri();
        self::assertNotNull($uri);

        return (string)$uri;
    }

    /**
     * @return array<string, mixed>
     */
    private function signedCreateDemandPayload(
        int $userId,
        int $pageId,
        string $previewUrl = 'https://example.com/editable',
        int $languageId = 0,
        int $workspaceId = 0,
        int $pageLevels = 0,
        bool $crawl = false,
        int $expiresAt = 0,
    ): array {
        $page = $languageId > 0
            ? $this->get(PagePreviewService::class)->getLocalizedPageRecord($pageId, $languageId)
            : BackendUtility::getRecordWSOL('pages', $pageId);
        return $this->get(DemandSignatureService::class)->serialize(new CreateScanDemand(
            userId: $userId,
            pageId: $pageId,
            previewUrl: $previewUrl,
            languageId: $languageId,
            workspaceId: $workspaceId,
            pageRecordSnapshot: is_array($page)
                ? $this->get(RecordSnapshotService::class)
                    ->fingerprint('pages', $page, RecordSnapshotService::PAGES_SCOPE_COLUMNS)
                : str_repeat('0', 64),
            pageLevels: $pageLevels,
            crawl: $crawl,
            expiresAt: $expiresAt ?: time() + CreateScanDemand::LIFETIME,
        ));
    }

    /**
     * Stamp a scan id onto a page record's scan-state fields, bypassing the
     * authorized create flow (per MECHANICS: runtime UPDATE against the
     * per-test sqlite database).
     */
    private function seedScanId(int $pageUid, string $scanId): void
    {
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            [
                ScanStateService::FIELD_SCAN_ID => $scanId,
                ScanStateService::FIELD_SCAN_UPDATED => time(),
            ],
            ['uid' => $pageUid],
        );
    }

    // ---------------------------------------------------------------
    // createAction
    // ---------------------------------------------------------------

    public function testCreateActionModuleGateDeniesUserWithoutModuleAccess(): void
    {
        $this->logInBackendUser(3);
        $payload = $this->signedCreateDemandPayload(3, 10);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.forbidden');
    }

    public function testCreateActionMalformedBodyReturns400(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->createAction($this->createJsonRequest(['not' => 'a demand']));

        $this->assertErrorResponse($response, 400, 'error.invalidRequest');
    }

    public function testCreateActionTamperedSignatureReturns400(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10);
        // Tamper a signed field after signing without recomputing the HMAC.
        $payload['previewUrl'] = 'https://example.com/tampered';

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 400, 'module.error.invalidSignature');
    }

    public function testCreateActionExpiredDemandReturns400(): void
    {
        $this->logInBackendUser(2);
        // A demand signed with an already-past expiresAt: the signature
        // itself is intact (computed over that past timestamp), but
        // DemandSignatureService::isValid()'s expiry window check fails first — same
        // error label as a tampered signature, single code path.
        $payload = $this->signedCreateDemandPayload(2, 10, expiresAt: time() - 100);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 400, 'module.error.invalidSignature');
    }

    public function testCreateActionUserPinningDeniesDemandRedeemedByAnotherUser(): void
    {
        // Demand signed for user 10, redeemed in user 2's session.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(10, 10);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.invalidUser');
    }

    public function testCreateActionWorkspacePinningDeniesSessionWorkspaceMismatch(): void
    {
        // Source 1 of error.invalidWorkspace: DemandSessionGuardTrait::requireDemandSession()
        // compares the session's live workspace (0) against the demand's
        // workspaceId (1) and rejects the mismatch before the live-workspace
        // -only gate is ever reached.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10, workspaceId: 1);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.invalidWorkspace');
    }

    public function testCreateActionLiveWorkspaceOnlyGateDeniesMatchingNonZeroWorkspace(): void
    {
        // Source 2 of error.invalidWorkspace: session workspace and demand
        // workspaceId both equal 1, so requireDemandSession()'s pinning
        // check passes — the denial instead comes from createAction()'s own
        // "if ($workspaceId !== 0)" live-workspace-only gate further down.
        // User 2 is a member of sys_workspace 1.
        $this->logInBackendUser(2, 1);
        $payload = $this->signedCreateDemandPayload(2, 10, workspaceId: 1);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.invalidWorkspace');
    }

    public function testCreateActionLanguagePinningDeniesUserWithoutLanguageAccess(): void
    {
        // User 6 (editor_lang_default, be_groups.allowed_languages = "0").
        $this->logInBackendUser(6);
        $payload = $this->signedCreateDemandPayload(6, 10, languageId: 1);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.invalidLanguage');
    }

    public function testCreateActionTsConfigGateDeniesScanDisabledPage(): void
    {
        // Page 17 overrides mod.mindfula11y_accessibility.scan.enable = 0.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 17, previewUrl: 'https://example.com/scan-disabled');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.noAccess');
    }

    public function testCreateActionAiAuditGateDeniesWhenNotEnabledOnPage(): void
    {
        // Page 10 does not enable scan.aiAudit in TSconfig.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10) + ['aiAudit' => true];

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.aiAuditNotAllowed');
    }

    public function testCreateActionAiAuditGatePassesWhenEnabledOnPage(): void
    {
        // Page 19 overrides mod.mindfula11y_accessibility.scan.aiAudit.enable = 1:
        // the aiAudit gate must let this through to the scan-API failure
        // branch, NOT deny with scan.error.aiAuditNotAllowed.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 19, previewUrl: 'https://example.com/ai-audit') + ['aiAudit' => true];

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 500, 'scan.error.notConfigured');
    }

    public function testCreateActionAiAuditRefusesScanModesNotListedInPageTsConfig(): void
    {
        // Page 19 enables the AI review without listing scan modes, so only the
        // current page (single_url) may be reviewed: a page tree would review,
        // and pay for, every page in it. Its tree (19, 501, 502) is sent as a
        // url_list — refused before anything reaches the scanner.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 19, previewUrl: $this->currentPreviewUrl(19), pageLevels: 1)
            + ['aiAudit' => true];

        $response = $this->controllerWithScannerAnswering($this->scanCreatedResponse())
            ->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.aiAuditScanModeNotAllowed');
        self::assertSame([], $this->sentScannerRequestBodies, 'the refusal happens before the scanner is called');
    }

    /**
     * MindfulAPI gates the AI review on the mode it receives, and a page
     * tree that resolves to one page is sent as a single URL. Page 502 has no
     * subpages: with page levels it still scans just itself, which page 19's
     * single_url default allows.
     */
    public function testCreateActionAiAuditGatesALeafPageTreeAsTheSinglePageItSends(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 502, previewUrl: $this->currentPreviewUrl(502), pageLevels: 1)
            + ['aiAudit' => true];

        $response = $this->controllerWithScannerAnswering($this->scanCreatedResponse())
            ->createAction($this->createJsonRequest($payload));

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(1, $this->sentScannerRequestBodies);
        self::assertSame('single_url', $this->sentScannerRequestBodies[0]['mode'] ?? null);
        self::assertArrayHasKey('aiAudit', $this->sentScannerRequestBodies[0]);
    }

    public function testCreateActionAiAuditAllowsAListedScanMode(): void
    {
        // Page 501 inherits the AI review from page 19 and lists single_url and
        // url_list: its tree (501, 503) goes out as a reviewed url_list.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 501, previewUrl: $this->currentPreviewUrl(501), pageLevels: 1)
            + ['aiAudit' => true];

        $response = $this->controllerWithScannerAnswering($this->scanCreatedResponse())
            ->createAction($this->createJsonRequest($payload));

        self::assertSame(201, $response->getStatusCode(), (string)$response->getBody());
        self::assertCount(1, $this->sentScannerRequestBodies);
        self::assertSame('url_list', $this->sentScannerRequestBodies[0]['mode'] ?? null);
        self::assertCount(2, $this->sentScannerRequestBodies[0]['urls'] ?? []);
        self::assertArrayHasKey('aiAudit', $this->sentScannerRequestBodies[0]);
    }

    public function testCreateActionNonexistentPageReturnsPageNotFound(): void
    {
        // The page lookup runs before the TSconfig gate: a uid with no
        // 'pages' row has no rootline and hence no inherited scan.enable, so
        // the reverse order answered 403 scan.noAccess for a page that simply
        // does not exist.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 99999, previewUrl: 'https://example.com/does-not-exist');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 404, 'scan.error.pageNotFound');
    }

    public function testCreateActionMissingTranslationReturnsPageNotFound(): void
    {
        // Page 11 (show-only) has no language-1 translation in the fixture.
        // The translation lookup happens BEFORE the page-edit-access check,
        // so this 404s regardless of user 2's (lack of) edit rights on page 11.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 11, previewUrl: 'https://example.com/show-only', languageId: 1);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 404, 'scan.error.pageNotFound');
    }

    public function testCreateActionExistingTranslationProceedsPastPageNotFound(): void
    {
        // Page 30 is the language-1 (fr) translation of page 10 — the
        // translation lookup succeeds, so this must NOT 404; it proceeds all
        // the way to the scan-API failure branch.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10, previewUrl: $this->currentPreviewUrl(10, 1), languageId: 1);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 500, 'scan.error.notConfigured');
    }

    /**
     * The snapshot covers only authorization-relevant columns: a concurrent
     * content edit to the translation must not invalidate the demand, so the
     * request proceeds to the terminal not-configured error like the
     * fully-authorized baseline above.
     */
    public function testCreateActionTranslatedContentChangeKeepsDemandValid(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(
            2,
            10,
            previewUrl: $this->currentPreviewUrl(10, 1),
            languageId: 1,
        );
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['title' => 'Changed translation after demand issuance'],
            ['uid' => 30],
        );

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 500, 'scan.error.notConfigured');
    }

    public function testCreateActionShowOnlyPageDeniesEditAccess(): void
    {
        // Page 11: perms_user/perms_group carry only PAGE_SHOW.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 11, previewUrl: 'https://example.com/show-only');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCreateActionRechecksReadAccessBeforeUsingIssuedDemand(): void
    {
        // Page 14 grants no PAGE_SHOW access. The explicit read check keeps the
        // redemption policy visible even though TYPO3's edit check currently
        // also fails indirectly while resolving the permitted web-mount rootline.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 14, previewUrl: 'https://example.com/no-access');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCreateActionEditLockedPageDeniesEditAccess(): void
    {
        // Page 12: full edit perms but pages.editlock = 1.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 12, previewUrl: 'https://example.com/edit-locked');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCreateActionNoPagesModifyDeniesEditAccess(): void
    {
        // User 8 (editor_no_pages_modify): be_groups.tables_modify excludes 'pages'.
        $this->logInBackendUser(8);
        $payload = $this->signedCreateDemandPayload(8, 10);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCreateActionOutsideWebmountPageDeniesEditAccess(): void
    {
        // FINDING: page 20 is a second site root (pid 0, is_siteroot 1)
        // outside every db mount of user 2's backend group
        // (db_mountpoints = "1" only), with perms 19 (PAGE_SHOW|
        // PAGE_EDIT_PAGE|PAGE_EDIT_CONTENT) and its own TSconfig enabling
        // scan.enable=1 directly (not inherited, since pid 0 has no
        // ancestor). PermissionService::checkRecordEditAccess() does not
        // check db mounts directly, but it delegates permission bits to
        // BackendUserAuthentication::calcPerms(), and TYPO3 core's calcPerms()
        // itself returns Permission::NOTHING whenever the row fails
        // isInWebMount() — so the db-mount boundary IS enforced here, just
        // indirectly via core rather than by an explicit mount check in this
        // extension. No security gap: a user mounted only at page 1 cannot
        // create a scan for a page outside every db mount.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 20, previewUrl: 'https://example.com/outside');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCreateActionHiddenPageDeniesVisibility(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 15, previewUrl: 'https://example.com/hidden');

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.pageVisible');
    }

    /**
     * The external scanner fetches pages as a public visitor. A page limited
     * to frontend user groups — directly (910) or inherited through
     * extendToSubpages (911) — is excluded from multi-page scans by
     * PagePreviewService::generatePageUrls(); a single-page scan must refuse
     * it the same way instead of scanning the login wall.
     *
     * @return array<string, array{int, string}>
     */
    public static function frontendRestrictedPageProvider(): array
    {
        return [
            'fe_group on the page' => [910, 'https://example.com/members'],
            'fe_group inherited via extendToSubpages' => [911, 'https://example.com/members/sub'],
        ];
    }

    #[DataProvider('frontendRestrictedPageProvider')]
    public function testCreateActionFrontendRestrictedPageIsRefused(int $pageId, string $previewUrl): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/PagePreviewSupplement.csv');
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, $pageId, previewUrl: $previewUrl);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.pageRestricted');
    }

    /**
     * The French translation (page 30) is visible itself, but the frontend
     * resolves it through page 10: hidden there, the scanner would get a 404.
     */
    public function testCreateActionTranslationOfAHiddenDefaultLanguagePageDeniesVisibility(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10, previewUrl: $this->currentPreviewUrl(10, 1), languageId: 1);
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['hidden' => 1], ['uid' => 10]);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.pageVisible');
    }

    /** Restricted to logged-in visitors on page 10, the translation serves the scanner a login wall. */
    public function testCreateActionTranslationOfAFrontendRestrictedDefaultLanguagePageIsRefused(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10, previewUrl: $this->currentPreviewUrl(10, 1), languageId: 1);
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['fe_group' => '-2'], ['uid' => 10]);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 403, 'scan.error.pageRestricted');
    }

    public function testCreateActionFullyAuthorizedEndsInScanApiFailure(): void
    {
        // Positive baseline: every gate above is exercised with this exact
        // user/page/language combination elsewhere in this suite, so this
        // can never pass vacuously.
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10);

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 500, 'scan.error.notConfigured');
    }

    public function testCreateActionPreviewUrlChangeInvalidatesDemand(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['slug' => '/renamed'],
            ['uid' => 10],
        );

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 400, 'module.error.invalidSignature');
    }

    public function testCreateActionPageContentChangeKeepsDemandValid(): void
    {
        $this->logInBackendUser(2);
        $payload = $this->signedCreateDemandPayload(2, 10);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['title' => 'Changed after demand issuance'],
            ['uid' => 10],
        );

        $response = $this->controller()->createAction($this->createJsonRequest($payload));

        $this->assertErrorResponse($response, 500, 'scan.error.notConfigured');
    }

    // ---------------------------------------------------------------
    // getAction / reportAction / cancelAction (existing-scan authorization)
    // ---------------------------------------------------------------

    public function testGetActionModuleGateDeniesUserWithoutModuleAccess(): void
    {
        $this->logInBackendUser(3);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'irrelevant']));

        $this->assertErrorResponse($response, 403, 'error.forbidden');
    }

    public function testGetActionNonStringScanIdIsRejectedCleanly(): void
    {
        // ?scanId[]=x passes an empty() check but must not reach the
        // string-typed page-access helper as an array (TypeError/500).
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => ['x']]));

        $this->assertErrorResponse($response, 404, 'scan.error.noScanId');
    }

    public function testReportActionNonStringScanIdIsRejectedCleanly(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->reportAction($this->createGetRequest(['scanId' => ['x'], 'format' => 'html']));

        $this->assertErrorResponse($response, 404, 'scan.error.noScanId');
    }

    public function testReportActionModuleGateDeniesUserWithoutModuleAccess(): void
    {
        $this->logInBackendUser(3);

        $response = $this->controller()->reportAction($this->createGetRequest(['scanId' => 'irrelevant', 'format' => 'html']));

        $this->assertErrorResponse($response, 403, 'error.forbidden');
    }

    public function testCancelActionModuleGateDeniesUserWithoutModuleAccess(): void
    {
        $this->logInBackendUser(3);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => 'irrelevant']));

        $this->assertErrorResponse($response, 403, 'error.forbidden');
    }

    public function testGetActionEmptyScanIdReturnsNoScanId(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => '']));

        $this->assertErrorResponse($response, 404, 'scan.error.noScanId');
    }

    public function testReportActionEmptyScanIdReturnsNoScanIdBeforeFormatCheck(): void
    {
        $this->logInBackendUser(2);

        // Deliberately also an invalid format: the empty-scanId check runs
        // first, so the response must be noScanId, not reportFormat.
        $response = $this->controller()->reportAction($this->createGetRequest(['scanId' => '', 'format' => 'bogus']));

        $this->assertErrorResponse($response, 404, 'scan.error.noScanId');
    }

    public function testCancelActionEmptyScanIdReturnsNoScanId(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => '']));

        $this->assertErrorResponse($response, 404, 'scan.error.noScanId');
    }

    public function testReportActionInvalidFormatReturnsReportFormat(): void
    {
        $this->logInBackendUser(2);

        // Format is validated before existing-scan authorization runs, so an
        // unseeded/unknown scanId does not change the outcome here.
        $response = $this->controller()->reportAction($this->createGetRequest(['scanId' => 'unknown-scan-id', 'format' => 'bogus']));

        $this->assertErrorResponse($response, 400, 'scan.error.reportFormat');
    }

    public function testGetActionUnknownScanIdReturnsNotFound(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'unknown-scan-id']));

        $this->assertErrorResponse($response, 404, 'scan.error.notFound');
    }

    public function testReportActionUnknownScanIdReturnsNotFound(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->reportAction($this->createGetRequest(['scanId' => 'unknown-scan-id', 'format' => 'html']));

        $this->assertErrorResponse($response, 404, 'scan.error.notFound');
    }

    public function testCancelActionUnknownScanIdReturnsNotFound(): void
    {
        $this->logInBackendUser(2);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => 'unknown-scan-id']));

        $this->assertErrorResponse($response, 404, 'scan.error.notFound');
    }

    public function testGetActionPageReadDenialReturnsAccessDenied(): void
    {
        // Page 14: perms_user/perms_group/perms_everybody all 0 — no read access.
        $this->seedScanId(14, 'scan-page-14');
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'scan-page-14']));

        $this->assertErrorResponse($response, 403, 'scan.error.accessDenied');
    }

    public function testGetActionTsConfigGateDeniesScanDisabledPage(): void
    {
        // Page 17: PAGE_SHOW is granted (perms 19), so read access passes;
        // the denial comes from the TSconfig scan.enable = 0 override.
        $this->seedScanId(17, 'scan-page-17');
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'scan-page-17']));

        $this->assertErrorResponse($response, 403, 'scan.noAccess');
    }

    public function testCancelActionShowOnlyPageDeniesEditGateAfterReadPasses(): void
    {
        // Page 11: PAGE_SHOW only — the shared read check passes, so the
        // existing-scan mutation policy's edit check is what denies here.
        $this->seedScanId(11, 'scan-page-11');
        $this->logInBackendUser(2);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => 'scan-page-11']));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    /**
     * A scan on a translated page stores its scan id on the translation
     * record (createAction resolves the localized row before storing), so
     * existing-scan authorization receives the translation uid. The TSconfig
     * gate must evaluate the logical page — here scan is enabled from the
     * site root — and the request must reach the upstream discriminator.
     */
    public function testGetActionTranslationStoredScanIdFullyAuthorizedEndsInUpstreamFailure(): void
    {
        $this->seedScanId(30, 'scan-page-30');
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'scan-page-30']));

        $this->assertErrorResponse($response, 500, 'scan.error.getFailed');
    }

    /**
     * TSconfig-gate parity across translations: page 17 disables scans via
     * its own TSconfig column; page 500 is its fr translation with an empty
     * TSconfig column (a state DataHandler-independent imports produce). The
     * gate must resolve TSconfig via the default-language page so the
     * translation is governed by the same switch as its parent.
     */
    public function testGetActionTranslationOfScanDisabledPageIsDeniedLikeItsParent(): void
    {
        $this->seedScanId(500, 'scan-page-500');
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'scan-page-500']));

        $this->assertErrorResponse($response, 403, 'scan.noAccess');
    }

    public function testGetActionFullyAuthorizedEndsInUpstreamFailure(): void
    {
        $this->seedScanId(10, 'scan-page-10-get');
        $this->logInBackendUser(2);

        $response = $this->controller()->getAction($this->createGetRequest(['scanId' => 'scan-page-10-get']));

        $this->assertErrorResponse($response, 500, 'scan.error.getFailed');
    }

    /**
     * MindfulAPI throttles per client IP, which every editor of the
     * installation shares. A rate-limited load is passed through as 429 with
     * the API's Retry-After, so the scan view can back off — not flattened to
     * the generic 500 it would keep re-polling into.
     */
    public function testGetActionPassesAnUpstreamRateLimitThroughWithItsRetryAfter(): void
    {
        $this->seedScanId(10, 'scan-page-10-throttled');
        $this->logInBackendUser(2);

        $response = $this->controllerWithScannerAnswering(new JsonResponse(
            ['title' => 'Too Many Requests', 'status' => 429, 'detail' => 'ThrottlerException: Too Many Requests'],
            429,
            ['Retry-After' => '17'],
        ))->getAction($this->createGetRequest(['scanId' => 'scan-page-10-throttled']));

        $this->assertErrorResponse($response, 429, 'scan.error.rateLimited');
        self::assertSame('17', $response->getHeaderLine('Retry-After'));
    }

    /**
     * A scan started on a translated site root is stored on the translation
     * row, which has no rootline of its own (pid 0). The page-URL filter must
     * still be resolved against the site and reach the scanner — without it
     * the page view would show the findings of the whole crawl.
     */
    public function testGetActionKeepsThePageUrlFilterForATranslatedSiteRoot(): void
    {
        $this->getConnectionPool()->getConnectionForTable('pages')->insert('pages', [
            'uid' => 601,
            'pid' => 0,
            'title' => 'Site Root FR',
            'doktype' => 1,
            'slug' => '/',
            'sys_language_uid' => 1,
            'l10n_parent' => 1,
        ]);
        $this->seedScanId(601, 'scan-root-fr');
        $this->logInBackendUser(1);

        $this->controllerWithScannerAnswering(new JsonResponse([], 429))->getAction($this->createGetRequest([
            'scanId' => 'scan-root-fr',
            'pageUrls' => ['https://example.com/fr/', 'https://other.example/fr/'],
        ]));

        self::assertCount(1, $this->sentScannerRequestUris);
        self::assertStringEndsWith(
            '/scans/scan-root-fr?pageUrls=' . rawurlencode('https://example.com/fr/'),
            $this->sentScannerRequestUris[0],
        );
    }

    /**
     * A scanner that does not answer is not a scanner that forgot the scan:
     * a 404 would make the scan view drop the stored id and create a new
     * scan. The 503 keeps it polling with backoff and names the cause.
     */
    public function testGetActionReportsAnUnreachableScannerAsSuch(): void
    {
        $this->seedScanId(10, 'scan-page-10-get');
        $this->logInBackendUser(2);

        $response = $this->controllerWithScannerAnswering(null)
            ->getAction($this->createGetRequest(['scanId' => 'scan-page-10-get']));

        $this->assertErrorResponse($response, 503, 'scan.error.apiNotReachable');
    }

    public function testCancelActionReportsAnUnreachableScannerAsSuch(): void
    {
        $this->seedScanId(10, 'scan-page-10-cancel');
        $this->logInBackendUser(2);

        $response = $this->controllerWithScannerAnswering(null)
            ->cancelAction($this->createJsonRequest(['scanId' => 'scan-page-10-cancel']));

        $this->assertErrorResponse($response, 503, 'scan.error.apiNotReachable');
    }

    public function testReportActionReportsAnUnreachableScannerAsSuch(): void
    {
        $this->seedScanId(10, 'scan-page-10-report');
        $this->logInBackendUser(2);

        $response = $this->controllerWithScannerAnswering(null)
            ->reportAction($this->createGetRequest(['scanId' => 'scan-page-10-report', 'format' => 'html']));

        $this->assertErrorResponse($response, 503, 'scan.error.apiNotReachable');
    }

    /** A scanner's answer to an accepted create request. */
    private function scanCreatedResponse(): ResponseInterface
    {
        return new JsonResponse(['id' => 4711, 'status' => 'pending'], 201);
    }

    /**
     * The controller wired to a scanner that answers every request with
     * $scannerResponse — the decoded JSON bodies sent to it are collected in
     * $sentScannerRequestBodies; everything else comes from the container.
     * Without a response the scanner is unreachable.
     */
    private function controllerWithScannerAnswering(?ResponseInterface $scannerResponse): ScanAjaxController
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mindfula11y']['scannerApiUrl'] = 'https://scanner.invalid';
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(
            function (string $uri, string $method, array $options) use ($scannerResponse): ResponseInterface {
                $this->sentScannerRequestUris[] = $uri;
                if (isset($options['body'])) {
                    $this->sentScannerRequestBodies[] = json_decode((string)$options['body'], true, flags: JSON_THROW_ON_ERROR);
                }

                return $scannerResponse ?? throw new \RuntimeException('cURL error 6: Could not resolve host');
            }
        );

        $scanApiService = new ScanApiService(
            new ExtensionSettings($this->get(ExtensionConfiguration::class)),
            $requestFactory,
            new NullLogger(),
        );

        return new ScanAjaxController(
            scanApiService: $scanApiService,
            demandSignatureService: $this->get(DemandSignatureService::class),
            moduleSettingsService: $this->get(ModuleSettingsService::class),
            pagePreviewService: $this->get(PagePreviewService::class),
            existingScanAuthorizationService: $this->get(ExistingScanAuthorizationService::class),
            permissionService: $this->get(PermissionService::class),
            siteLanguageService: $this->get(SiteLanguageService::class),
            scanCreationService: new ScanCreationService(
                $scanApiService,
                $this->get(ModuleSettingsService::class),
                $this->get(PagePreviewService::class),
                $this->get(SiteLanguageService::class),
                $this->get(ConnectionPool::class),
            ),
            scanDemandFactory: $this->get(ScanDemandFactory::class),
            responseFactory: $this->get(ResponseFactoryInterface::class),
            backendUserProvider: $this->get(BackendUserProvider::class),
        );
    }

    public function testWorkspaceEditorCanReadAnExistingScanButCannotCancelIt(): void
    {
        $this->seedScanId(10, 'scan-live');
        $this->logInBackendUser(2, 1);
        $authorization = $this->get(ExistingScanAuthorizationService::class);
        self::assertSame(10, (int)$authorization->authorizeRead('scan-live')['uid']);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => 'scan-live']));

        $this->assertErrorResponse($response, 403, 'error.noPageAccess');
    }

    public function testCancelActionFullyAuthorizedEndsInUpstreamFailure(): void
    {
        $this->seedScanId(10, 'scan-page-10-cancel');
        $this->logInBackendUser(2);

        $response = $this->controller()->cancelAction($this->createJsonRequest(['scanId' => 'scan-page-10-cancel']));

        $this->assertErrorResponse($response, 500, 'scan.error.cancelFailed');
    }

    /**
     * Positive anchor for the reportAction deny tests: a fully authorized
     * request must pass every gate (module, scan id, format, page read,
     * TSconfig) and reach the upstream discriminator — the unconfigured scan
     * API makes getReport() return null.
     */
    public function testReportActionFullyAuthorizedEndsInUpstreamFailure(): void
    {
        $this->seedScanId(10, 'scan-page-10-report');
        $this->logInBackendUser(2);

        $response = $this->controller()->reportAction(
            $this->createGetRequest(['scanId' => 'scan-page-10-report', 'format' => 'html'])
        );

        $this->assertErrorResponse($response, 500, 'scan.error.reportFailed');
    }
}
