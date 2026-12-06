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

namespace MindfulMarkup\MindfulA11y\Service;

use MindfulMarkup\MindfulA11y\Domain\Model\StructureAnalysisTicket;
use MindfulMarkup\MindfulA11y\Tca\VersionedRecord;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Applies TYPO3's backend authorization model to structure-analysis capabilities. */
final readonly class StructureAnalysisAuthorizationService
{
    private const MODULE_IDENTIFIER = PermissionService::MODULE_NAME;

    public function __construct(
        private Context $context,
        private ModuleProvider $moduleProvider,
        private ModuleSettingsService $moduleSettingsService,
        private PagePreviewService $pagePreviewService,
        private RecordSnapshotService $recordSnapshotService,
        private StructureAnalysisTicketService $ticketService,
    ) {}

    /**
     * Rebuilds the issuing backend user's current access lists from the database.
     *
     * No backend session is required: the signed ticket identifies the user, and
     * setBeUserByUid() applies TYPO3's disabled/deleted/start/end-time restrictions
     * before fetchGroupData() resolves the user's current groups and permissions.
     */
    public function isTicketHolderAuthorized(StructureAnalysisTicket $ticket): bool
    {
        if ($ticket->backendUserId <= 0) {
            return false;
        }

        // fetchGroupData() can install the ticket holder on the shared frontend context.
        $previousUser = $this->context->getAspect('backend.user');
        try {
            $backendUser = GeneralUtility::makeInstance(BackendUserAuthentication::class);
            $backendUser->setBeUserByUid($ticket->backendUserId);
            if ((int)($backendUser->user['uid'] ?? 0) !== $ticket->backendUserId) {
                return false;
            }
            $backendUser->fetchGroupData();
            // Reconstruct the exact signed workspace without persisting it as
            // the user's new backend preference. Revoked membership therefore
            // invalidates the ticket before any workspace overlay is resolved.
            if (!$backendUser->setTemporaryWorkspace($ticket->workspaceId)) {
                return false;
            }

            $page = $this->authorizePage($backendUser, $ticket->pageId, $ticket->languageId, $ticket->workspaceId);
            return $page !== null && $this->matchesCurrentScope($backendUser, $ticket, $page);
        } catch (\Throwable) {
            return false;
        } finally {
            $this->context->setAspect('backend.user', $previousUser);
        }
    }

    /**
     * Runs every authorization check for issuing or redeeming a structure
     * analysis on the given page and returns the workspace-overlaid page
     * record when all of them pass — callers reuse it instead of loading the
     * page a second time.
     *
     * @return array<string, mixed>|null
     */
    public function authorizePage(
        BackendUserAuthentication $backendUser,
        int $pageId,
        int $languageId,
        int $workspaceId,
    ): ?array {
        if ((int)($backendUser->user['uid'] ?? 0) <= 0
            || $pageId <= 0
            || $languageId < 0
            || $workspaceId < 0
            || !$backendUser->isUserAllowedToLogin()
            // Requiring the exact current workspace makes a workspace switch or
            // revoked workspace membership invalidate an outstanding ticket.
            || $backendUser->workspace !== $workspaceId
            || (ExtensionManagementUtility::isLoaded('workspaces')
                && $backendUser->checkWorkspace($workspaceId) === false)
            || !$this->moduleProvider->accessGranted(self::MODULE_IDENTIFIER, $backendUser)
            || !$backendUser->checkLanguageAccess($languageId)
        ) {
            return null;
        }

        $page = BackendUtility::getRecord('pages', $pageId);
        if (!is_array($page)) {
            return null;
        }
        BackendUtility::workspaceOL('pages', $page, $workspaceId);
        if (!is_array($page)
            || VersionedRecord::isDeletePlaceholder($page)
            // TYPO3 documents DB-mount containment and the page Show bit as
            // separate requirements. Keep both checks explicit even though
            // current calcPerms() also fails pages outside a web mount.
            || !$backendUser->isInWebMount($page)
            || !$backendUser->doesUserHaveAccess($page, Permission::PAGE_SHOW)
        ) {
            return null;
        }

        if ($languageId !== 0 && !$this->hasPageTranslation($pageId, $languageId, $workspaceId)) {
            return null;
        }

        return $page;
    }

    /**
     * Whether the page has a usable translation in the ticket's workspace.
     *
     * Passes the ticket's authenticated workspace claim explicitly — ticket
     * redemption has no backend session for the lookup to fall back to — and
     * additionally rejects delete placeholders, which the preview lookup
     * leaves to its callers.
     */
    private function hasPageTranslation(int $pageId, int $languageId, int $workspaceId): bool
    {
        $translation = $this->pagePreviewService->getLocalizedPageRecord($pageId, $languageId, $workspaceId);

        return is_array($translation)
            && !VersionedRecord::isDeletePlaceholder($translation);
    }

    /**
     * Re-evaluate the mutable issuance-time TSconfig and preview URL scope.
     *
     * @param array<string, mixed> $page
     */
    private function matchesCurrentScope(
        BackendUserAuthentication $backendUser,
        StructureAnalysisTicket $ticket,
        array $page,
    ): bool
    {
        // BackendUtility's TSconfig lookup and PagePreviewService's localized
        // workspace lookup use the current backend user. Ticket redemption has
        // no backend session, so expose the already rebuilt ticket holder only
        // for these lookups and restore the frontend global afterwards.
        $hadBackendUser = array_key_exists('BE_USER', $GLOBALS);
        $previousBackendUser = $GLOBALS['BE_USER'] ?? null;
        $GLOBALS['BE_USER'] = $backendUser;
        try {
            if (!$this->moduleSettingsService->isStructureAnalysisEnabledForPage($ticket->pageId)) {
                return false;
            }

            $previewUrl = $this->pagePreviewService->buildPreviewUrl($page, $ticket->pageId, $ticket->languageId);
            $previewPage = $this->pagePreviewService->getPreviewPageRecord(
                $page,
                $ticket->pageId,
                $ticket->languageId,
            );
            if ($previewUrl === null
                || $previewPage === null
                || !$this->recordSnapshotService->matches(
                    $ticket->pageRecordSnapshot,
                    'pages',
                    $previewPage,
                    RecordSnapshotService::PAGES_SCOPE_COLUMNS,
                )
            ) {
                return false;
            }

            return hash_equals($ticket->frontendOrigin, $this->ticketService->originFromUrl($previewUrl))
                && hash_equals($ticket->target, $this->ticketService->normalizeTarget($previewUrl));
        } catch (\Throwable) {
            return false;
        } finally {
            if ($hadBackendUser) {
                $GLOBALS['BE_USER'] = $previousBackendUser;
            } else {
                unset($GLOBALS['BE_USER']);
            }
        }
    }
}
