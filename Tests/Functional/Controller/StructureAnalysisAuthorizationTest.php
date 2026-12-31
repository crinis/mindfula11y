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

use MindfulMarkup\MindfulA11y\Controller\StructureAnalysisEnrichmentAjaxController;
use MindfulMarkup\MindfulA11y\Controller\StructureAnalysisTicketAjaxController;
use MindfulMarkup\MindfulA11y\Domain\Model\StructureAnalysisTicket;
use MindfulMarkup\MindfulA11y\Service\StructureAnalysisAuthorizationService;
use MindfulMarkup\MindfulA11y\Service\StructureAnalysisTicketService;
use MindfulMarkup\MindfulA11y\Tests\Functional\AbstractAuthorizationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;

/**
 * Authorization coverage for structure-analysis ticket issuance
 * (StructureAnalysisTicketAjaxController + StructureAnalysisAuthorizationService)
 * and session-less ticket-holder redemption
 * (StructureAnalysisAuthorizationService::isTicketHolderAuthorized), plus the
 * gates guarding StructureAnalysisEnrichmentAjaxController.
 *
 * Imports a suite-local supplementary fixture on top of the shared scenario:
 *  - page 600 "No Structure Access": inside the webmount, full perms, but its
 *    own Page TSconfig disables both headingStructure and landmarkStructure
 *    (overriding root's enable = 1) — exercises the issuance-time TSconfig gate.
 *  - page 601 "No Translation": inside the webmount, full perms, inherits
 *    root's TSconfig (both features enabled), but has no sys_language_uid = 1
 *    counterpart — exercises the page-translation-existence gate independently
 *    of language access.
 *  - page 602 "No Structure Access FR": the language-1 translation of page
 *    600, carrying no TSconfig of its own — exercises that translated page
 *    records are gated by their default-language page's TSconfig.
 */
final class StructureAnalysisAuthorizationTest extends AbstractAuthorizationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/StructureSupplement.csv');
        $this->writeDefaultSiteConfiguration();
    }

    private function ticketController(): StructureAnalysisTicketAjaxController
    {
        return $this->get(StructureAnalysisTicketAjaxController::class);
    }

    private function enrichmentController(): StructureAnalysisEnrichmentAjaxController
    {
        return $this->get(StructureAnalysisEnrichmentAjaxController::class);
    }

    private function authorizationService(): StructureAnalysisAuthorizationService
    {
        return $this->get(StructureAnalysisAuthorizationService::class);
    }

    /** @param array<string, mixed> $overrides */
    private function insertContentWorkspaceVersion(int $liveUid, int $versionUid, array $overrides = []): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $liveRecord = $connection->select(['*'], 'tt_content', ['uid' => $liveUid])->fetchAssociative();
        self::assertIsArray($liveRecord);

        $connection->insert('tt_content', array_replace($liveRecord, [
            'uid' => $versionUid,
            't3ver_oid' => $liveUid,
            't3ver_wsid' => 1,
            't3ver_state' => VersionState::DEFAULT_STATE->value,
            't3ver_stage' => 0,
        ], $overrides));
    }

    /**
     * A ticket issued through the real ticket endpoint for the given user,
     * decoded from the returned preview URL.
     */
    private function issueTicketFor(
        int $backendUserId,
        int $pageId = 10,
        int $languageId = 0,
        int $workspaceId = 0,
    ): StructureAnalysisTicket {
        $this->logInBackendUser($backendUserId, $workspaceId);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => $pageId, 'languageId' => $languageId])
        );
        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        $query = [];
        parse_str((string)parse_url((string)($body['url'] ?? ''), PHP_URL_QUERY), $query);
        $ticket = $this->get(StructureAnalysisTicketService::class)->validate(
            (string)($query[StructureAnalysisTicketService::TICKET_QUERY_PARAMETER] ?? '')
        );
        self::assertInstanceOf(StructureAnalysisTicket::class, $ticket);

        return $ticket;
    }

    /**
     * A ticket the endpoint would never issue (e.g. for a nonexistent user),
     * built directly to probe the post-issuance checks.
     */
    private function forgeTicket(
        int $backendUserId,
        int $pageId = 10,
        int $languageId = 0,
        int $workspaceId = 0,
    ): StructureAnalysisTicket {
        return new StructureAnalysisTicket(
            requestId: bin2hex(random_bytes(16)),
            pageId: $pageId,
            languageId: $languageId,
            workspaceId: $workspaceId,
            pageRecordSnapshot: str_repeat('a', 64),
            backendUserId: $backendUserId,
            backendOrigin: 'https://typo3-testing.local',
            frontendOrigin: 'https://example.com',
            target: '/editable',
            expiresAt: time() + 15,
        );
    }

    // -----------------------------------------------------------------
    // ticketAction: positive baseline (A)
    // -----------------------------------------------------------------

    public function testAllowedBaselineIssuesTicketForDefaultLanguage(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => 0])
        );

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertArrayHasKey('url', $body);
        self::assertArrayHasKey('requestId', $body);
        self::assertIsString($body['url']);
        self::assertNotSame('', $body['url']);
    }

    public function testAllowedBaselineIssuesTicketForTranslatedLanguage(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => 1])
        );

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertArrayHasKey('url', $body);
        self::assertArrayHasKey('requestId', $body);
    }

    // -----------------------------------------------------------------
    // ticketAction: module gate (B)
    // -----------------------------------------------------------------

    public function testModuleAccessDeniedForUserWithoutModule(): void
    {
        $this->logInBackendUser(3);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => 0])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // ticketAction: page permissions (C)
    // -----------------------------------------------------------------

    public function testPagePermissionDeniedForNoAccessPage(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 14, 'languageId' => 0])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * Page 11 grants PAGE_SHOW (only) via perms_everybody = 1. authorizePage()
     * requires nothing stronger than PAGE_SHOW for structure-analysis
     * (read-only), and the page inherits root's headingStructure/
     * landmarkStructure enable = 1 and builds a valid preview URL, so the real
     * outcome is an issued ticket — unlike StructureAnalysisEnrichmentAjaxController's
     * per-record edit checks, which do require PAGE_EDIT_CONTENT (see the
     * enrichAction tests below, which deny writes on this same page).
     */
    public function testShowOnlyPageIsAuthorizedForTicketIssuance(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 11, 'languageId' => 0])
        );

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertArrayHasKey('url', $body);
    }

    // -----------------------------------------------------------------
    // ticketAction: webmount containment (D)
    // -----------------------------------------------------------------

    /**
     * Page 20 is a second page-tree root (pid = 0, is_siteroot = 1) with wide
     * open perms_everybody = 19 — PAGE_SHOW would pass on permission bits
     * alone. It is denied because it is outside every db_mountpoints entry of
     * the user's group (group 1 only mounts page 1), and authorizePage()
     * checks isInWebMount() explicitly and independently of calcPerms().
     */
    public function testWebmountDeniedForPageOutsideMount(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 20, 'languageId' => 0])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // ticketAction: language access and translation existence (E)
    // -----------------------------------------------------------------

    public function testLanguageAccessDeniedForDefaultLanguageOnlyUser(): void
    {
        $this->logInBackendUser(6);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => 1])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * Page 601 (supplementary fixture) has no sys_language_uid = 1
     * counterpart. The full editor is allowed every language
     * (allowed_languages is empty for group 1), so this isolates
     * hasPageTranslation() failing on its own, independent of
     * checkLanguageAccess().
     */
    public function testLanguageDeniedForPageWithoutTranslation(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 601, 'languageId' => 1])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // ticketAction: TSconfig issuance gate (F)
    // -----------------------------------------------------------------

    /**
     * Page 600 (supplementary fixture) overrides both
     * mod.mindfula11y_accessibility.headingStructure.enable and
     * .landmarkStructure.enable to 0, so isStructureAnalysisEnabled() denies
     * issuance even though authorizePage() itself would succeed (full perms,
     * inside the mount).
     */
    public function testTsConfigGateDeniesIssuanceWhenBothStructureFeaturesDisabled(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 600, 'languageId' => 0])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // ticketAction: invalid input (G)
    // -----------------------------------------------------------------

    public function testInvalidPageIdIsDenied(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 0, 'languageId' => 0])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    public function testNegativeLanguageIdIsDenied(): void
    {
        $this->logInBackendUser(2);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => -1])
        );

        self::assertSame(403, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // ticketAction / authorizePage: workspace (H)
    // -----------------------------------------------------------------

    /**
     * User 2 is a member of sys_workspace 1. Logging into that workspace
     * (which AbstractAuthorizationTestCase does via setWorkspace()) succeeds,
     * page 10 carries no workspace version, and every other gate already
     * passes for this user/page pair — so the real outcome is a normally
     * issued ticket from within the offline workspace.
     */
    public function testWorkspaceMemberIsAuthorizedInNonLiveWorkspace(): void
    {
        $this->logInBackendUser(2, 1);
        $response = $this->ticketController()->ticketAction(
            $this->createJsonRequest(['pageId' => 10, 'languageId' => 0])
        );

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertArrayHasKey('url', $body);
    }

    /**
     * User 6 is not a member of sys_workspace 1. BackendUserAuthentication::
     * setWorkspace(1) (called by logInBackendUser()) silently falls back to
     * the user's default workspace (0) when setTemporaryWorkspace()'s own
     * checkWorkspace() call fails — so logging in "into" workspace 1 through
     * the normal session path can never actually reproduce a mismatched
     * session. To exercise authorizePage()'s own
     * `$backendUser->checkWorkspace($workspaceId) === false` branch directly,
     * the public $workspace property is forced to 1 after login (simulating
     * a signed ticket claiming a workspace the caller's live session isn't
     * in), then authorizePage() is called directly with workspaceId = 1.
     */
    public function testWorkspaceNonMemberIsDeniedByCheckWorkspace(): void
    {
        $backendUser = $this->logInBackendUser(6);
        $backendUser->workspace = 1;

        $page = $this->authorizationService()->authorizePage($backendUser, 10, 0, 1);

        self::assertNull($page);
    }

    // -----------------------------------------------------------------
    // isTicketHolderAuthorized: session-less ticket redemption (I, J, K, L)
    // -----------------------------------------------------------------

    public function testTicketHolderIsAuthorizedForValidTicket(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2, pageId: 10, languageId: 0, workspaceId: 0);

        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsAuthorizedForExactTranslatedRecord(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2, languageId: 1);

        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    /**
     * The snapshot binds the ticket to the columns redemption consumes for
     * authorization — content columns are not among them: the preview renders
     * the live record anyway, so a concurrent title edit must not kill an
     * in-flight analysis of the translated page.
     */
    public function testTicketHolderRemainsAuthorizedWhenTranslatedContentChanges(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2, languageId: 1);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['title' => 'Changed translation after ticket issuance'],
            ['uid' => 30],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsAuthorizedInExactSignedWorkspace(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2, workspaceId: 1);

        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedWhenWorkspaceMembershipIsRevoked(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2, workspaceId: 1);
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update(
            'sys_workspace',
            ['members' => ''],
            ['uid' => 1],
        );

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    /**
     * setBeUserByUid() applies TYPO3's enable-fields restrictions (disabled/
     * deleted/start/end-time), so a user disabled after the ticket was issued
     * cannot redeem it even within the ticket's short lifetime.
     */
    public function testTicketHolderIsDeniedForDisabledUser(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('be_users')
            ->update('be_users', ['disable' => 1], ['uid' => 2]);

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedForDeletedUser(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('be_users')
            ->update('be_users', ['deleted' => 1], ['uid' => 2]);

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedForNonexistentUser(): void
    {
        $ticket = $this->forgeTicket(backendUserId: 999999);

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedForZeroBackendUserId(): void
    {
        $ticket = new StructureAnalysisTicket(
            requestId: bin2hex(random_bytes(16)),
            pageId: 10,
            languageId: 0,
            workspaceId: 0,
            pageRecordSnapshot: str_repeat('a', 64),
            backendUserId: 0,
            backendOrigin: 'https://typo3-testing.local',
            frontendOrigin: 'https://example.com',
            target: '/editable',
            expiresAt: time() + 15,
        );

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    /**
     * isTicketHolderAuthorized() rebuilds the backend user (and its group
     * data) from scratch on every call — no cached session — so a module
     * grant revoked between issuance and redemption is honored immediately.
     */
    public function testTicketHolderIsDeniedWhenModuleAccessRevoked(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('be_groups')
            ->update('be_groups', ['groupMods' => ''], ['uid' => 1]);

        $context = $this->get(Context::class);
        $previousUser = $context->getAspect('backend.user');
        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
        self::assertSame($previousUser, $context->getAspect('backend.user'));
    }

    public function testTicketHolderIsDeniedWhenStructureFeaturesAreDisabledAfterIssuance(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['TSconfig' => "mod.mindfula11y_accessibility.headingStructure.enable = 0\nmod.mindfula11y_accessibility.landmarkStructure.enable = 0"],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedWhenPreviewUrlChangesAfterIssuance(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['slug' => '/changed-after-ticket-issuance'],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderRemainsAuthorizedWhenPageContentChangesAfterIssuance(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['title' => 'Changed after ticket issuance'],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        $context = $this->get(Context::class);
        $context->unsetAspect('backend.user');
        $anonymousUser = $context->getAspect('backend.user');
        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
        self::assertSame($anonymousUser, $context->getAspect('backend.user'));
    }

    /**
     * The exact race behind "Page structure could not be rendered" on first
     * module load: the scan auto-create persists its bookkeeping on the pages
     * row (DataHandler also bumps tstamp) and core frontend rendering updates
     * SYS_LASTCHANGED — all while the analysis tickets are in flight. None of
     * these columns is an authorization input, so an outstanding ticket must
     * survive them.
     */
    public function testTicketHolderRemainsAuthorizedAfterScanBookkeepingWrite(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            [
                'tx_mindfula11y_scanid' => '186',
                'tx_mindfula11y_scanupdated' => time(),
                'tstamp' => time(),
                'SYS_LASTCHANGED' => time(),
            ],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertTrue($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedWhenPageIsHiddenAfterIssuance(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['hidden' => 1],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    public function testTicketHolderIsDeniedWhenPagePermissionsChangeAfterIssuance(): void
    {
        $ticket = $this->issueTicketFor(backendUserId: 2);
        $this->getConnectionPool()->getConnectionForTable('pages')->update(
            'pages',
            ['perms_everybody' => 0],
            ['uid' => 10],
        );
        GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime')->flush();

        self::assertFalse($this->authorizationService()->isTicketHolderAuthorized($ticket));
    }

    // -----------------------------------------------------------------
    // StructureAnalysisEnrichmentAjaxController::enrichAction
    // -----------------------------------------------------------------

    public function testEnrichActionDeniesUserWithoutModuleAccess(): void
    {
        $this->logInBackendUser(3);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 101],
        ]]));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testEnrichActionPositiveBaselineReturnsMetadataForEditableRecord(): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 101],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertCount(1, $body['records']);
        self::assertSame('tt_content', $body['records'][0]['tableName']);
        self::assertSame('tx_mindfula11y_headingtype', $body['records'][0]['columnName']);
        self::assertSame(101, $body['records'][0]['uid']);
    }

    /**
     * A row without a text of its own — an element that renders no heading, a
     * landmark without a name — is told apart by what its record is: the
     * content type and the record title, as the list module shows them.
     */
    public function testEnrichActionNamesTheRecordByContentTypeAndTitle(): void
    {
        $this->logInBackendUser(2);
        $label = fn(): string => (string)($this->decodeJsonResponse(
            $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
                ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 101],
            ]]))
        )['records'][0]['label'] ?? '');

        self::assertMatchesRegularExpression('/^\S.* – Plain text content$/u', $label());

        // Without a title the content type alone names it — never "[No title]".
        $this->getConnectionPool()->getConnectionForTable('tt_content')->update('tt_content', ['header' => ''], ['uid' => 101]);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        $typeOnly = $label();
        self::assertNotSame('', $typeOnly);
        self::assertStringNotContainsString(' – ', $typeOnly);
        self::assertStringNotContainsString('[', $typeOnly);
    }

    /**
     * Column names only. An unknown *table* is dropped downstream anyway (no
     * record resolves), so it would not exercise the check under test.
     *
     * @return array<string, array{string}>
     */
    public static function undefinedColumnProvider(): array
    {
        return [
            'unknown column' => ['tx_not_a_column'],
            'empty column' => [''],
            'sql-ish column' => ['uid) OR 1=1 --'],
        ];
    }

    /**
     * The TCA lookup in groupColumnsByRecord() is the whole validation: a column
     * name that resolves to no defined column is dropped whatever it contains,
     * so nothing reaches an identifier position on the strength of its
     * characters. Pinned because a character allowlist that used to sit in front
     * of it was removed as redundant — this is the check that has to keep
     * holding, and it had no coverage of its own before.
     */
    #[DataProvider('undefinedColumnProvider')]
    public function testEnrichActionDropsReferencesToUndefinedTcaColumns(string $columnName): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => $columnName, 'uid' => 101],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->decodeJsonResponse($response)['records']);
    }

    public function testEnrichActionCompilesSelectItemsFromCurrentWorkspaceVersion(): void
    {
        // Live uid 100 is textmedia; its workspace version is text. Different
        // columnsOverrides make the FormEngine row used by enrichment visible
        // in the response without coupling this test to a private method.
        $this->insertContentWorkspaceVersion(100, 900, ['CType' => 'text']);
        $originalTextType = $GLOBALS['TCA']['tt_content']['types']['text'];
        $originalTextmediaType = $GLOBALS['TCA']['tt_content']['types']['textmedia'];
        try {
            $GLOBALS['TCA']['tt_content']['types']['text']['columnsOverrides']['tx_mindfula11y_headingtype']['config']['items'] = [
                ['label' => 'Draft-only option', 'value' => 'draft-only'],
            ];
            $GLOBALS['TCA']['tt_content']['types']['textmedia']['columnsOverrides']['tx_mindfula11y_headingtype']['config']['items'] = [
                ['label' => 'Live-only option', 'value' => 'live-only'],
            ];

            $this->logInBackendUser(2, 1);
            $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
                ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 100],
            ]]));

            self::assertSame(200, $response->getStatusCode());
            $body = $this->decodeJsonResponse($response);
            self::assertCount(1, $body['records']);
            self::assertSame(100, $body['records'][0]['uid'], 'the response key stays at the annotated live uid');
            self::assertSame(
                'Draft-only option',
                $body['records'][0]['availableValues']['draft-only'] ?? null,
                'FormEngine metadata must be compiled from workspace uid 900 rather than live uid 100'
            );
            self::assertArrayNotHasKey('live-only', $body['records'][0]['availableValues']);
        } finally {
            $GLOBALS['TCA']['tt_content']['types']['text'] = $originalTextType;
            $GLOBALS['TCA']['tt_content']['types']['textmedia'] = $originalTextmediaType;
        }
    }

    public function testEnrichActionFiltersWorkspaceDeletePlaceholder(): void
    {
        $this->insertContentWorkspaceVersion(101, 901, [
            't3ver_state' => VersionState::DELETE_PLACEHOLDER->value,
        ]);
        $this->logInBackendUser(2, 1);

        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 101],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->decodeJsonResponse($response)['records']);
    }

    /**
     * Record-level gate: checkRecordEditAccess() requires PAGE_EDIT_CONTENT
     * on the record's page. Content 103 sits on page 11, whose
     * perms_everybody = 1 grants PAGE_SHOW only. The module gate already
     * passed (full editor), so this isolates the per-record permission
     * check: it silently filters the record out of the response rather than
     * failing the whole request.
     */
    public function testEnrichActionFiltersOutRecordWithoutEditContentPermission(): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 103],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertSame([], $body['records']);
    }

    /**
     * Record-level gate: checkRecordEditAccess() also checks
     * checkLanguageAccess() for the record's own sys_language_uid. Content
     * 102 is language 1 on page 10 (otherwise fully editable); user 6 is
     * restricted to language 0 (allowed_languages = "0"). The module gate
     * passes for this user, isolating the language check.
     */
    public function testEnrichActionFiltersOutRecordInDisallowedLanguage(): void
    {
        $this->logInBackendUser(6);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 102],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJsonResponse($response);
        self::assertSame([], $body['records']);
    }

    /**
     * DB-mount gate: content 106 sits on page 20, the second site root
     * outside every db mount but with full perms_everybody (19). The mount
     * dimension is enforced indirectly — calcPerms() yields NOTHING for
     * out-of-webmount pages — so this pins that checkRecordEditAccess()
     * stays mount-safe for the direct-POST enrichment path.
     */
    public function testEnrichActionFiltersOutRecordOutsideWebmount(): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 106],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->decodeJsonResponse($response)['records']);
    }

    /**
     * TSconfig gate parity with ticket issuance: page 600 disables both
     * structure features, so its records must yield no editing metadata even
     * for the full editor (page perms 19, all record dimensions granted —
     * only the TSconfig differs from the positive baseline on page 10).
     * Without this gate, a direct POST bypasses the feature switch that
     * ticketAction enforces.
     */
    public function testEnrichActionFiltersOutRecordOnStructureDisabledPage(): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'tt_content', 'columnName' => 'tx_mindfula11y_headingtype', 'uid' => 600],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->decodeJsonResponse($response)['records']);
    }

    /**
     * Page TSconfig belongs to the default-language page: a translated page
     * record has no rootline of its own to inherit it from. Page 602 is the
     * language-1 translation of structure-disabled page 600 and must be gated
     * like it; page 30 (translation of the enabled page 10) is the baseline.
     *
     * @return array<string, array{int, bool}>
     */
    public static function translatedPageRecordProvider(): array
    {
        return [
            'translation of an enabled page' => [30, true],
            'translation of a structure-disabled page' => [602, false],
        ];
    }

    #[DataProvider('translatedPageRecordProvider')]
    public function testEnrichActionGatesTranslatedPageRecordsByTheDefaultLanguagePage(int $uid, bool $expectMetadata): void
    {
        $this->logInBackendUser(2);
        $response = $this->enrichmentController()->enrichAction($this->createJsonRequest(['records' => [
            ['tableName' => 'pages', 'columnName' => 'title', 'uid' => $uid],
        ]]));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount($expectMetadata ? 1 : 0, $this->decodeJsonResponse($response)['records']);
    }
}
