# Changelog

All notable changes to this extension are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

Releases are cut through the `Release` workflow (Actions → Release): rename
`[Unreleased]` to `[x.y.z] - date`, bump the version in `ext_emconf.php` and `extra.typo3/cms.version` in `composer.json`, push,
then dispatch the workflow with the version. It runs the full CI verification
BEFORE creating the `vx.y.z` tag (which Packagist publishes immediately), and
turns this file's version section into the GitHub release notes and the TER
upload comment. Manual `v*` tags are blocked by a repository ruleset.

## [Unreleased]

See the [upgrade guide for 0.12.0 installations](https://github.com/crinis/mindfula11y/blob/main/Documentation/Integrators/Index.md#upgrading-from-0120) for the deployment order and site-package changes.

### Added

- **Headings inside this element** (`tt_content.tx_mindfula11y_childheadingtype`): a container element can set the heading level its children render with, or leave it on the new "Automatic — next level" default. The field ships unassigned — add it to your container CTypes' `showitem` (see the developer documentation). It is editable on the container's own row in the heading-structure module, where changing it re-levels every child at once. `<mindfula11y:heading>` gained `childType`/`childTypeColumnName` to publish the setting, `<mindfula11y:heading.descendant>` gained `relationId` plus child-type arguments so hierarchies compose to any depth, its record-argument fallback applies the record's child type as well, and all heading ViewHelpers gained `renderTag` to suppress output while still anchoring descendants (for example `header_layout` "hidden"). The `div` rendering type still works for templates and existing data but is no longer offered to editors.
- `<mindfula11y:heading.descendant>` no longer needs an `ancestorId`. Without one, the heading derives from the content element it is rendered in — its stored heading type and child type — with no ids to wire between templates. That also covers uncached plugins such as login and form plugins, where a named ancestor cannot be resolved once the page is cached and the template has no record to pass.
- Elements demoted to "Paragraph" stay listed in the heading-structure module instead of disappearing, so a demotion can be reverted where it was made, and so do containers without a heading of their own that headings on the page derive from. Such rows carry a "Not part of the heading structure." note and take part in no heading checks.
- Each Missing Alternative Texts card names the image file and where it is used — the kind and title of the record and its page, for example `Used in Page Content "Our team" on page "About us"`, titles cropped to the user's title length as in the list module — and its edit link names that record ("Edit Page Content "Our team"") instead of its table name and uid. Screen readers announce each card as a group named after the file, so the identical "Alternative text" fields and **Save** buttons of a list can be told apart.
- The Overview says "Nothing to check on this page" when none of the checks available to the editor has anything to show, as for a folder without images missing alternative text. It previously rendered an empty area.
- The Missing Alternative Text view's Filter menu can optionally include references marked decorative and references that already have their own alternative text — useful for finding images misclassified as decorative. Both filters are off by default.
- The heading check advises when the heading structure opens deeper than `<h2>` — for example an `<h3>` labelling the navigation before the `<h1>`, with no `<h2>` anywhere before it (minor). Region labels preceding the `<h1>` remain accepted at `<h2>`, the W3C-recommended pattern, and produce no finding. When the deep heading derives from a hidden container, the advisory appears once on the container's row.
- The landmark check detects five more axe-core problems (all moderate): duplicate banner or contentinfo landmarks, and a main, banner or contentinfo landmark nested inside another landmark. Native `<header>`/`<footer>` inside sectioning content carry no landmark role there and are never flagged.
- The landmark structure lists a content element whose landmark role has no effect, with a finding that it needs a name (minor): a section or form without a name and an unnamed sidebar inside an article or section, none of which browsers expose as a landmark. Such an element was missing from the structure, so its role could not be changed there. This applies to elements rendered by `<mindfula11y:landmark>` with their record: the argument-free form or `recordUid`.
- Scanner HTTP Basic Auth credentials can be configured per site under `mindfula11y.scan.basicAuth.username` / `mindfula11y.scan.basicAuth.password` in the site configuration `config/sites/<identifier>/config.yaml`. The password may use TYPO3's `%env(...)%` syntax, keeping the secret out of committed configuration, and saving the site in the backend keeps both the key and its placeholders. If either site key is configured, an incomplete or blank pair sends no credentials. The deprecated Page TSconfig keys apply only when both site keys are absent. (Site settings are deliberately not used: TYPO3 publishes them as TypoScript and page TSconfig constants, which would make the password readable for anyone allowed to write page TSconfig.)
- AI alternative-text generation works with any service offering OpenAI's Chat Completions API with image input, not only OpenAI: the new extension setting `openAIApiUrl` (default `https://api.openai.com/v1`) takes the service's base URL — Azure OpenAI, Google Gemini, Anthropic Claude, Mistral, a self-hosted Ollama and others. An empty URL disables generation, and redirects are not followed, so images only go to the URL entered. The integrator documentation lists the base URLs and what to consider when choosing a service.

### Changed

- **Requires TYPO3 >= 13.4.18** on the v13 line: earlier 13.4 patch levels silently ignore the `inheritAccessFromModule` backend-route option the extension's AJAX routes rely on as their first access gate.
- **Requires the database schema update** (`vendor/bin/typo3 extension:setup`, or **Admin Tools > Maintenance > Analyze Database Structure**). It adds the `tt_content.tx_mindfula11y_childheadingtype` column of the new "Headings inside this element" setting: until it exists, `<mindfula11y:heading>` with `relationId` and `recordUid` but without `childType` fails with an SQL error, and on TYPO3 13 creating a content element fails with an SQL error. The same update redefines `tt_content.tx_mindfula11y_headingtype` from the auto-generated `VARCHAR(255) NOT NULL` to an explicit, nullable `varchar(10)`, and adds an index on `pages.tx_mindfula11y_scanid`, which the scan endpoints look pages up by.
- Heading and landmark checks analyze the rendered frontend at mobile and desktop sizes, label rows and findings that apply to one of the two layouts only, and ignore elements hidden from assistive technology in each layout. Headings are checked at the level assistive technology announces: `aria-level` overrides the tag's level, elements with `role="heading"` count as headings, and an `<h1>`–`<h6>` given another role (such as `role="tab"`) no longer does. As in browsers, the first valid role of a list such as `role="tab heading"` decides, and an unknown or abstract role (`role="text"`, `role="section"`) leaves the heading in place. A heading is also named the way assistive technology names it — by `aria-labelledby`, `aria-label` or the alternative text of the images inside it — so a heading that holds only a logo image is no longer reported as empty and shows that name in the tree, and a landmark labelled by such a heading is named by it. Landmarks resolve their role the same way: `<main role="foo">` no longer produces a false "missing main landmark" finding, `<nav role="tab">` is no longer listed as a landmark, and `role="navigation region"` is recognized as navigation; the `<search>` element counts as a search landmark, so a content element set to the Search role stays in the landmark tree, and an unnamed `<aside>` nested in an article or section does not count as a landmark, as in browsers. The analysis loads the page in sandboxed iframes through a short-lived signed request, so previews on other site-root domains work too — no MindfulAPI setup required. The frontend must therefore allow being framed by the backend: web-server or reverse-proxy `X-Frame-Options` or `Content-Security-Policy: frame-ancestors` headers added outside TYPO3 must permit the backend origin, or the checks cannot load the page (headers TYPO3 itself sends are replaced for the analysis request). The request's `mindfula11y_structure_ticket` parameter is added to `$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters']` automatically. The analysis copy suppresses automatic HTTP and HTML refreshes, and a page that only redirects — a shortcut, a link to an external URL — is reported as having no structure of its own instead of being checked through its redirect target. Analysis failures surface as specific localized messages; a page behind HTTP authentication is reported as requiring sign-in and offers an "Open page in new tab" link plus Retry.
- Structure findings are rated on the axe-core impact scale instead of the previous error/warning split: skipped heading levels, a missing `<h1>`, a missing or duplicate main landmark and ambiguous landmark labels are **moderate**; empty headings and multiple `<h1>` headings are **minor**. None of these maps to a WCAG failure, so structure findings no longer use red styling — red is reserved for real failures such as the analysis itself failing.
- The heading-structure module marks findings on the affected row rather than in separate notice rows beneath it, and the findings overview moved into its own tab above the structure. There, each kind of finding is listed once with an explanation of why it matters and what to do. The structure renders as one flat, framed list joined by a continuous dotted tree line that starts at each parent heading, branches into each of its children and ends at the last one, each row announcing and indenting by its own level; rows are mobile-first and every visual cue carries visible or screen-reader text.
- In the heading and landmark structure, a row without a text of its own — an empty heading, a landmark without a name, an element without its own heading — is followed by the content type and title of its record ("Unlabeled landmark: Text & Images – Our offers"), so several such rows can be told apart. This needs edit access to the record, like the row's controls.
- The structure result is reported as a status row in the style of the alternative-text and scan rows of the accessibility info box. In the page module the structure folds away behind that row, so the info box no longer pushes content elements down the page; the unfolded state is remembered for the pages visited next. The Accessibility module's Overview keeps showing the full structure.
- The **Decorative image** toggle (`sys_file_reference.tx_mindfula11y_decorative`) is governed by TYPO3's standard record permissions alone — table rights, page permissions and the field's exclude-field grant — like the adjacent `alternative` and `title` columns. The previous extra requirement of edit access to the parent record and its file field is gone: it was bypassable through those equally powerful columns. Switching the flag **on** additionally needs the `alternative` and `title` exclude-field grants, because that save also empties those fields; without them the save is rejected with an error instead of being half-applied, and the module does not offer the toggle. Switching it **off** needs only the decorative grant. Copies and translations of a decorative reference keep the flag; for an editor without the `alternative`/`title` grants the copy is created without it and the system log notes why, instead of showing an error. A `TCAdefaults.sys_file_reference.tx_mindfula11y_decorative = 1` default follows the same rules: a new reference it marks decorative is stored with empty alternative text and title (it previously kept the texts entered alongside), and an editor lacking any of the three grants gets the reference without the flag.
- The module's "General" feature is renamed to **Overview**; the `feature` URL and module-data value changes from `general` to `overview`. Stored states and bookmarks fall back to the Overview view automatically.
- Frontend middleware and backend AJAX route identifiers are renamed. The middlewares `mindfulmarkup/mindfula11y/disable-cache` and `…/disable-admin-panel` are now `mindfulmarkup/mindfula11y/structure-analysis-disable-cache` and `…/structure-analysis-disable-admin-panel`; `…/structure-analysis-authentication` and `…/structure-analysis-response` are new. The AJAX routes `mindfula11y_generatealttext`, `mindfula11y_createscan`, `mindfula11y_getscan` and `mindfula11y_cancelscan` are now `mindfula11y_alttext_generate`, `mindfula11y_scan_create`, `mindfula11y_scan_get` and `mindfula11y_scan_cancel`. Sites whose own `RequestMiddlewares.php` ordered against the old middleware identifiers, and scripts reading the old route names from `TYPO3.settings.ajaxUrls`, must switch to the new names.
- The page-title `Error:` prefix after failed server-side EXT:form validation is disabled by default; new installations opt in through the `enableValidationErrorTitlePrefix` extension configuration. Installations that already synced their configuration keep their stored value.
- `<mindfula11y:heading.descendant>` no longer increments an explicitly passed `type` by `levels`. An explicit `type` is used verbatim as the tag name, matching the other heading ViewHelpers and the argument's documented semantics; `levels` still applies to types resolved from an ancestor relation or a database record.
- `<mindfula11y:heading.descendant>` no longer renders the default `h2` in two cases. With an empty `ancestorId` and no record arguments it derives from the content element it is rendered in, like a descendant without `ancestorId`, and renders one level below that element's heading: check templates whose `ancestorId` variable can be empty. With record arguments naming a record that stores no heading type it renders `h3`, one level below the `h2` that record's own heading renders, as it already did when that heading was registered. Pass `type` where such a heading must keep a fixed level.
- `<mindfula11y:heading>` without `type` and `recordUid` is now the heading of the content element it is rendered in; an empty `type`, for example from an unset variable, counts as none. It renders that element's stored heading type, publishes its child type and is editable in the heading-structure module, for translated content on the translation; templates no longer pass `recordUid`, `type` and `childType` for an element's own heading. Such a heading used to render a fixed `h2` that could not be edited. This also applies inside a plugin's templates and partials for child records, which render as part of the element: give a heading that should stay fixed a `type` (`type="h2"`), and make other headings inside the element a `<mindfula11y:heading.descendant>`. Headings outside a content element, for example in page templates, are unchanged.
- `<mindfula11y:landmark>` without `role` and `recordUid` is now the landmark of the content element it is rendered in. It takes the role from the element, is editable in the landmark-structure module, for translated content on the translation, and names itself from the element's fields: with "Use heading as landmark name" by the first `<mindfula11y:heading>` the element actually rendered, otherwise by the custom landmark name. `aria-labelledby` therefore no longer points at a hidden or empty heading; the heading needs an `id` to be used as the name, and a `<mindfula11y:heading.descendant>` is never used: where that is the element's own heading, as for the children of a container, pass the name with `aria` (see the developer documentation). Templates no longer pass `recordUid`, `role` and `aria` for an element's own landmark. Such a landmark used to render a plain `div`: pass `role=""` where it must stay one.
- Heading ViewHelpers with empty content no longer render an empty heading tag (an accessibility defect). The heading relation is still registered, so a headingless container keeps anchoring its descendants' levels — templates can render `<mindfula11y:heading>` unconditionally instead of wrapping it in a header check.
- File-reference alternative-text inputs again use TYPO3's native metadata placeholder behavior for every editor allowed to edit the reference field; the extension no longer adds its own `sys_file_metadata` read gate to the inherited placeholder.
- The scan view no longer blocks module rendering on a health check against the external scanner API (up to five seconds when it was down) and drops the "API reachable" message. Unreachability now surfaces in the scan view's own error notices as "Scanner API not reachable" (HTTP 503 from the scan endpoints) instead of a general failure message, also while starting, loading or cancelling a scan and when opening a report; the stored scan is kept. `ScanApiService::checkStatus()` was removed (internal API).
- Signing of the session-bound demands (scan creation, AI alt-text generation) moved into the new `DemandSignatureService`, and the signing payload is now JSON-encoded. Demands rendered by an older version fail closed at redemption, so editors with a backend tab open across the upgrade reload the module once. Demands also expire 15 minutes after they were rendered instead of remaining redeemable indefinitely; a module view or edit form left open longer reports "Invalid request signature" and asks the editor to save unsaved changes and reload. Third-party code constructing or validating these demands directly must adapt (internal API).
- Findings hidden in an inactive tab — the scan view's other mode and the heading/landmark structures — are reachable with the browser's find-in-page search: a match reveals the panel and activates its tab. Browsers without `hidden="until-found"` support keep the previous fully-hidden behavior.
- All accessibility AJAX endpoints report failures in the same localized, structured form, and the declared HTTP methods are now actually enforced for the scan and alt-text endpoints.
- The backend module scripts assume an evergreen-browser baseline from mid-2024 (roughly Chrome/Edge 117+, Firefox 124+, Safari 17.4+). The scan and structure views no longer run on older engines.
- Status callouts, landmark region cards in the landmark structure and AI audit suggestions in scan results now share one 6px accent-bar width (previously 0.375rem, 0.25rem and 3px). The bars no longer grow with the text size.
- The AI review is only offered and accepted for the scan modes listed in the new Page TSconfig setting `mod.mindfula11y_accessibility.scan.aiAudit.scanModes`, which defaults to `single_url` (the current page) and mirrors MindfulAPI's `AGENT_ALLOWED_SCAN_MODES` vocabulary (`url_list` for a page with child levels that resolves to several pages, `crawl` for full-site crawls). A scan counts as the mode it is sent with, as MindfulAPI gates it: a page without subpages scanned with child levels is `single_url`. A review runs on every scanned page, so widening it is now an explicit decision; a request for a mode not listed is refused with "AI review not allowed for this scan mode" before it reaches MindfulAPI. Sites that relied on AI reviews of page trees or crawls must list those modes (and, where MindfulAPI restricts the modes as well, permit them there too).
- PHP code extending or calling the extension's classes must adapt to these API changes. `GeneralModuleService` is removed. Its Page TSconfig and feature gates moved to `ModuleSettingsService`, `getInlineLanguageLabels()` to `ModuleLabelService`, and `isPreviewEnabledForDoktype()`, `isPageVisible()` and `isPageFrontendAccessible()` to `PagePreviewService`, with these differences: `isFileMetadataIgnored()` is no longer public (use `ModuleSettingsService::canConsiderFileMetadataAlternative()`, which returns true when metadata is enabled and readable), `shouldInvalidateScan()` is replaced by `ScanStateService::resolveEffectiveScanId()`, `getScanBasicAuth()` takes the page id as a new first argument, and `getLanguageService()` is gone (inject `LanguageServiceFactory` and call `createFromUserPreferences()` with the backend user). `ValidationErrorTitleConfiguration` moved from the `MindfulMarkup\MindfulA11y\Configuration` to the `MindfulMarkup\MindfulA11y\Service` namespace. The middleware classes `DisableCacheMiddleware` and `DisableAdminPanelMiddleware` are now `StructureAnalysisDisableCacheMiddleware` and `StructureAnalysisDisableAdminPanelMiddleware`, the DataHandler hook `DecorativeFileReferenceGuard` is now `DecorativeFileReferenceDataHandlerGuard`, and the FormEngine data provider `MetadataAlternativePlaceholderAccessGuard` is gone. The page-module listener `WebLayoutInfo` (identifier `mindfula11y-web-layout-info`) is replaced by `AddOverviewToPageModule` (`mindfula11y-add-overview-to-page-module`) — to hide the info box, set `mod.web_layout.mindfula11y.hideInfo = 1` instead of disabling the listener. On success, `AltTextGeneratorService::generate()` returns a `GeneratedAltText` containing the text or the decorative verdict. Failure still returns `null`. `OpenAIService::respond()` takes Chat Completions messages (`image_url` content parts) instead of Responses API input items. `HeadingType::getValues()`, `isValid()` and `isHeading()` and `AriaLandmark::getValues()`, `isValid()` and `isLandmark()` are removed (use `tryFrom()` for validation, `cases()` to enumerate, `getNumericLevel() !== null` for headings, and compare to `AriaLandmark::NONE` for landmarks), `HeadingType::fromNumericLevel()` is private, and `Feature::GENERAL` is `Feature::OVERVIEW`. Subclasses of `AbstractHeadingViewHelper` must implement the new abstract `addAnalysisDataAttributes()`: the base class now implements `render()`, `resolveHeadingType()` takes no arguments (the record lookup is `resolveRecordHeadingType()`), and `getCachedRecord()`, `injectConnectionPool()`, `injectCacheManager()` and `injectContext()` are gone.
- AI alternative-text generation is told the full language tag of the site language (`pt-BR`, `de-CH`) instead of the two-letter language code alone, so regional variants are written as configured.
- The heading and landmark checks report a missing `<h1>` and a missing main landmark on pages without any heading or landmark as well. Such pages were previously reported as free of findings.
- The AI model for alternative-text generation, `openAIChatModel`, is a free-text field instead of a fixed list, so any model of the configured service can be entered and a newly released one needs no extension update. Stored values stay as they are; an empty value disables generation. Of the previously listed models OpenAI shut down `gpt-5-mini` and `gpt-5-nano` on 11 December 2026 and retires `gpt-5.4-nano` and `gpt-5.1` on 1 April 2027; installations using one of them need another model. The default stays `gpt-5.4-mini`.
- Alternative-text generation calls OpenAI's Chat Completions API (`/v1/chat/completions`) instead of the Responses API (`/v1/responses`) — relevant where outgoing requests are filtered by path, and for restricted OpenAI API keys, which must permit that endpoint. The image detail level `openAIChatImageDetail` is only sent when set to `low` or `high`. When generation fails the editor is told that the AI service returned no text, without naming OpenAI.

### Deprecated

- The Page TSconfig keys `mod.mindfula11y_accessibility.scan.basicAuthUsername` / `basicAuthPassword`: use `mindfula11y.scan.basicAuth.username` / `…password` in the site configuration instead (see Added). The TSconfig keys keep working as a fallback but will be removed in a future release; they cannot reference environment variables and apply per page tree rather than per site.

### Removed

- The unused icon identifiers `tx-mindfula11y-module-missingalttext` and `tx-mindfula11y-module-headingstructure` are no longer registered. Code that referenced them should use `tx-mindfula11y-module-accessibility`.
- The shipped example templates `Resources/Private/Layouts/Default.html` and `Resources/Private/Partials/Header/All.html` have been removed. Sites that used them must supply their own layout or partial and update `lib.contentElement.layoutRootPaths` or `partialRootPaths`. Source checkouts also lose the development site sets `mindfulmarkup/mindfula11y-dev` and `mindfulmarkup/mindfula11y-visualeditor-demo`. Composer distribution archives and TER packages already excluded both sets in 0.12.0.

### Fixed

- The Accessibility module's doc header shows the selected page: on TYPO3 14 its breadcrumb previously showed only the site root, and on TYPO3 13 the page path was missing.
- The Accessibility overview — in the module and in the page-module info box — shows a page's stored scan result to editors who cannot start a scan themselves, for example without edit rights on the page. The whole box was missing when that result was the only thing to show.
- The Missing Alternative Texts list opens on its first page. The page number was stored with the editor's module settings, so switching the page in the page tree, changing a filter or returning later reopened the list in the middle.
- A Missing Alternative Texts card offers its editing controls only where the editor may edit the file reference itself, judged on the page the reference is stored on. An image in a page's own media, for instance, showed **Save** and **Generate** to editors allowed to edit the page but not its content, and both were then refused.
- The Missing Alternative Texts list and count now reflect the editor's workspace. File references with a workspace version disappeared entirely (any draft edit of a content element with images hid its references), alternative text added or removed only in a draft was ignored, and a row could advertise live metadata alternative text as inherited when the draft had cleared it. Metadata drafts no longer bleed into other workspaces.
- Structure-editing and alt-text controls now target the rendered translation and the current workspace draft, and heading types stored on records honour the previewed workspace. Landmark changes no longer update the default-language record from a translated preview, and stale controls for deleted or foreign-workspace records are withheld.
- Heading and landmark editing controls and alternative-text saving now work in offline workspaces; an over-strict permission check previously locked them for every workspace user. Editors switched into a workspace also get the module's features back — table *read* access was wrongly denied for every workspace-capable table. Starting or cancelling a scan requires page edit access in the live workspace. From a draft workspace, editors with read access can still view the live result.
- The Missing Alternative Texts query fails closed when the user has no readable table with file fields. It previously lost its entire table and page scope in that case and enumerated image references from every table and page tree of the installation.
- Editing-related module features on page records now require the user's "Page types" (`pagetypes_select`) grant, matching FormEngine. Records locked through their edit-lock field no longer receive structure or alt-text controls, and on TYPO3 v14 backend-layout content-type restrictions are honoured — in all three cases saving was already rejected, so the controls could only fail.
- On a page that is not translated into the language selected in the accessibility module, the module shows the default language instead of an empty result. The selection is remembered across pages, and the views kept filtering by it: **Missing Alternative Texts** reported that nothing was missing and the overview showed no count, with no language menu to explain why. Language access was checked for the default language in that case while the lists filtered by the selected one, so language-restricted editors could list file references of a language they may not access. The selected language stays remembered and applies again on pages that have the translation.
- Scans on translated pages work again: loading, cancelling and streaming a report are governed by the default-language page's TSconfig, the page-module card signs its request with the default-language page id plus the language, and a page with no translation in the selected language falls back to the previewed language instead of failing with "page not found".
- `<mindfula11y:landmark>` no longer renders a self-closing tag when its content is empty — `<main />` is not valid HTML, so the browser treated it as an unclosed start tag and nested the rest of the page inside it, visibly breaking the layout.
- `<mindfula11y:landmark>` emits an explicit `role="banner"`/`role="contentinfo"` for the header and footer landmarks. HTML exposes those roles only outside sectioning content, and content elements typically render inside `main` or `section`, so the editor's choice never reached assistive technology. The same now applies to `tagName="header"` and `tagName="footer"` without a landmark `role`, which render `role="banner"`/`role="contentinfo"`: templates using these tag names for a header or footer that is not meant to be a landmark (an article header, say) should render plain HTML instead.
- `<mindfula11y:landmark>` ignores a `role` that is not a landmark role instead of writing it into the markup, and drops `aria-label`/`aria-labelledby` whenever the rendered element carries no landmark role. The heading ViewHelpers validate an explicit `type` the same way, falling back to `h2`. TYPO3 does not check a select value against its declared items when saving, so a stale record value such as `presentation` could previously remove the element from the accessibility tree.
- Passing an integer (such as `{data.uid}`) as `relationId`, `ancestorId` or `siblingId` to the heading ViewHelpers no longer causes a TypeError on TYPO3 13, and neither does a numeric string as `recordUid` or `levels`.
- Structure analysis follows TYPO3's native frontend-preview visibility: hidden content elements and content outside its start/end-time window are excluded, while a hidden page and workspace drafts stay previewable. Other hidden pages appear in the analyzed page's menus only where TYPO3's own preview shows them too. Analysis renders no longer write into shared TypoScript caches (`stdWrap.cache`), so a cached menu can no longer serve a hidden page's title and link to visitors after an analysis.
- Outstanding AI alt-text, scan-creation and structure-preview authorizations fail closed when their target becomes stale. Moving, translating, editing, replacing or reattaching a target, or changing its preview URL, now requires a reload to obtain a fresh signed request. A stale alt-text or scan request reports "Invalid request signature" and asks the editor to save unsaved changes and reload; saving a Missing Alternative Texts card withdraws its **Generate** button until the list is reloaded.
- Keyboard focus is no longer lost during asynchronous actions: buttons that generate or save alternative text and trigger or cancel scans stay focusable while the request runs, and structure-module selects stay focused and enabled while a change saves and keep showing the chosen value. Once the structure has refreshed after such a change, focus returns to the control that had it only if focus got lost meanwhile — because the refresh replaced the control or something else took focus — and is never pulled back from wherever the editor clicked or moved it. Screen-reader output was corrected throughout — two announcements in quick succession no longer swallow the first, background polls no longer re-announce a panel that already has content, retry buttons moved out of live regions, the two "View details" links are individually named, and scan-result code excerpts are focusable and named.
- The module survives malformed and hostile input instead of failing with an internal error: malformed scanner payloads, a scan status that is missing or unrecognized, out-of-range or manipulated `currentPage`/`pageLevels` parameters, an unknown or non-string `feature` parameter (such as `?feature[]=…`, which now falls back to the overview), a non-string `tableName`, a non-string `scanId`, and AJAX rejections with an empty value are all handled. `mindfula11y:cleanupscans` now requires a value for `--seconds` and accepts only positive whole seconds. A missing value, a fraction or a duration such as `30d` is rejected before any scan IDs are cleared. Omitting the option keeps the 30-day default.
- A missing or unsynced extension configuration (for example a Composer deployment before `extension:setup` has run) no longer breaks every backend and frontend request; it now reads as "generation disabled".
- The AI alt-text **Generate** button in file-reference and file-metadata forms follows the `openAIApiKey` and `disableAltTextGeneration` extension configuration immediately. Changing either setting previously took effect only after flushing the system cache.
- The Missing Alternative Texts view shows references from only the selected page by default, adds an explicit **This page** scope option, describes wider choices in terms of included subpages, and no longer fails when the list spans multiple pages (its pagination links targeted a module route that no longer exists). AI generation is withheld for file types the OpenAI vision input cannot consume, such as SVG.
- Composer installation no longer fails on current PHP 8.4 releases: the `php` constraint read `>=8.2 <=8.4`, matching only 8.4.0 exactly. It is now `>=8.2 <8.5`. TYPO3 14 displays the extension as **Accessibility Toolkit** in the extension list. Classic installations can warm their caches without a deprecation warning about the extension’s package metadata.
- Re-running the "Migrate heading type data" upgrade wizard no longer overwrites heading types migrated or set manually since; it now only fills empty target fields. The wizard works on PostgreSQL and leaves unset or unrecognized legacy levels untouched without repeatedly reporting them as pending.
- Editors with a reduced-motion preference keep the jump highlight marking the row a findings-overview jump landed on. The highlight is a pure colour fade with no motion, but the global reduced-motion rule finished it instantly, removing the cue for exactly the users who rely on it.
- The accessibility module and the page-module info box no longer flash unstyled notice text while their scripts load; should the scripts fail, the server-rendered content appears after a short timeout instead of staying lost.
- Administrators working in a workspace are no longer served scan results or reports for a page whose workspace version is marked for deletion: the page-read check applies the structural workspace checks (delete placeholder, foreign workspace version) before the administrator shortcut, as the edit check already did.
- Publishing a workspace version of a page no longer replaces the page's latest scan result with the one that was current when the draft was created, and scan views in a workspace show the live page's scan. Copying a page no longer writes a spurious "Attempt to modify internal Mindful A11y scanner state fields was blocked" entry to the system log.
- On TYPO3 v13, a `TCAdefaults` entry in page or user TSconfig for the internal scanner-state fields (for example `TCAdefaults.pages.tx_mindfula11y_scanid`) was applied to every newly created page, although direct edits of those fields are stripped. The DataHandler guard now strips the fields again after TSconfig defaults are applied. TYPO3 v14 refuses such defaults by itself. The scanner-state and decorative-image guards also respect saves cancelled by another DataHandler hook.
- On TYPO3 v14, the page module's accessibility info box follows the language selected in the page module. It always showed the default language there, because TYPO3 v14 stores the page module's language selection differently; with several translations selected side by side it still shows the default language.
- Starting a scan for a page that no longer exists reports "Page not found" instead of claiming that scanning is disabled. A single-page scan of a page the public cannot see — restricted to logged-in frontend users, or hidden or outside its publication period through a parent's "Extend to Subpages" — is no longer offered or auto-created: the **Scan** view shows a specific message instead, and a request is refused rather than scanning the login wall the external scanner is served. Multi-page scans skip such subpages and are refused the same way when the start page and all its subpages are restricted. Pages set to "Hide at login", which anonymous visitors see, count as public and are included in multi-page scans. A translation is judged through its default-language page, as the frontend resolves it: when that page is hidden, outside its publication period or restricted to logged-in visitors, the translation is treated the same way instead of being scanned as a 404 or login page. A default language switched off with "Hide default language of page" counts as not visible: the **Scan** view reports "Page not visible" for it, a scan started there is refused whether it covers the page alone, its child levels or the whole site, and multi-page scans skip such subpages.
- Targeted scans of a page with child levels leave out subpages whose Page TSconfig switches the scanner off (`mod.mindfula11y_accessibility.scan.enable = 0`). Such subtrees were scanned — and AI-reviewed — whenever a parent page was scanned with child levels.
- Scans of sites with a relative base (`base: /` in the site configuration) are scoped correctly: the crawl stays within the selected language, and a page's scan result shows that page's issues instead of the whole crawl's. The site's URL space now resolves against the host the backend is accessed on. A site crawl whose language URL space cannot be resolved is refused with "Failed to create scan" instead of running without any scope. The same applies to a scan started on the translation of a site's root page, whose page view also showed the whole crawl.
- Starting a scan — also the automatic one when a page is opened — no longer counts as an edit of the page. The scan ID was saved like an editor's change, which updated the page's modification date (and with it, for example, `lastmod` in XML sitemaps), flushed the page's caches and added an entry to its history. Scans are still refused for editors who may not edit the page.
- The **Generate** button of an image added or expanded inside a record form reports its result. Its messages reached the browser only for images that were already open when the form loaded, so the notifications of later ones appeared empty.
- The Missing Alternative Texts view no longer fails with a database error on very large page trees, where the selected scope exceeded the number of parameters a query may carry.
- The "View details" link of the Overview's alternative-text row opens the list its count was taken from — this page, all record types, without the optional filters — instead of the editor's last filter selection, which could show a different number or an empty list.
- A landmark whose role field offers no choices to the editor shows its role as a locked label instead of an empty select.
- AI alternative-text generation gives up after 60 seconds (10 seconds to connect) instead of waiting indefinitely for an unresponsive AI service.
- The Missing Alternative Texts list checks each file reference once per page view instead of twice, which noticeably speeds it up on large page trees.
- Closing the record editor opened from a Missing Alternative Texts entry or from a row of the heading or landmark structure returns to that view instead of leaving it.
- Images in content set to "All languages" are listed and counted in the Missing Alternative Texts view of every language. Their file references are stored for all languages, which the view never matched although they render in each language; such a reference attached to a record of a single language is listed for that language only, where it renders. The alternative text they inherit from file metadata is taken from the listed language, and the list's **Generate** button generates text in that language — the reference is shared, so the saved text applies wherever it renders. Generating alternative text for such an image in the file-reference form uses the site's default language instead of English.
- AI alternative-text generation no longer fills in the word "DECORATIVE" when the model judges an image purely decorative; one save stored it as the alternative text, which screen readers then announced. A message explains the verdict instead — in the Missing Alternative Texts card it points to the **Decorative image** option where the editor may use it — and marking the image decorative remains the editor's decision. The generation endpoint answers `{"decorative": true}` in that case. An empty or whitespace-only answer reports a generation failure and leaves the field untouched.
- On TYPO3 v13, an integer passed as `type` to the heading ViewHelpers no longer aborts rendering with a type error; like any other unknown type it renders the default tag.
- A scan whose pages could not be loaded is no longer reported as "no accessibility issues found". MindfulAPI completes such a scan — site unreachable, certificate rejected, target blocked, and with a MindfulAPI newer than 0.7.1 also pages answering with an HTTP error — with zero issues. The scan view, its completion announcement and the page-module info box now report a scan that scanned no page at all as "no page could be scanned", an error, and a scan that lost only some of its pages shows "N of M pages could not be scanned" as a warning instead of the green all-clear.
- The scan view no longer keeps showing "Scan scope has changed" after a fresh scan of a language root (such as `https://example.com/de/`) or of a site whose page URLs end in a slash. The selected pages are now compared with the scanned ones in the normalized form MindfulAPI stores them in.
- When loading a running scan's progress fails — MindfulAPI rate-limiting the installation, an expired backend session, a scanner error — the scan view no longer retries every five seconds indefinitely, re-announcing the error to screen readers each time and hiding the results. It keeps the last results visible under a single error notice (a running scan's progress as its last known status, without the spinner), retries after growing pauses (honouring the scanner's `Retry-After`, which the backend now passes on with an HTTP 429 instead of a generic failure), and stops after five failed attempts or on an error that retrying cannot fix; **Refresh scan** resumes. The notice is titled with the cause instead of "The last external scan failed.", and results likewise stay visible when starting or cancelling a scan fails. The page-module info box and the Overview show such a failure instead of a lasting "Scan running", with a **Retry** button for when the cause is gone (for example after signing in again).
- The AI review section of the scan results no longer contradicts itself or disappears silently. When every AI check failed — for example during an AI provider outage or with a rejected API key — it reports that the review failed instead of "The AI review found nothing to flag."; that message now appears only when checks completed without failures. A requested review that did not run is explained instead of being left out of the results.
- An explicitly empty `mod.mindfula11y_accessibility.scan.aiAudit.skills` now switches the AI review off: the toggle is not offered and a request is refused. It previously sent an empty skill list, which MindfulAPI rejects, so every scan started with the AI review failed.
- When MindfulAPI rejects a scan request, editors now see its actionable explanation: for a validation failure — such as an AI review of a scan mode the server does not allow — the field messages are shown instead of only "One or more fields failed validation.", and an over-long message is shortened in the middle, so the remedy at its end (such as how to allow private network targets) stays readable. A page tree of more than 500 pages, the most MindfulAPI accepts in one scan, is refused up front with "Too many pages for one scan" instead of failing at the scanner.
- A full-site crawl no longer also scans the pages of languages whose URLs are nested below the crawled language — for example the French pages under `/fr/` when crawling the default language at `/`.
- **Start scan** no longer starts a second scan when it is activated again while the scan view is still loading — right after starting a scan, while a stored scan loads, while the automatic scan is being created, or after the first status request of a new scan failed. The first scan kept running unseen and, with the AI review, was paid for.

### Security

- Error messages from the accessibility scanner are no longer forwarded to editors verbatim. The scanner's explanation is still shown, but any value this installation sent with the request — the scanner API token and the site's Basic Authentication credentials — is redacted and the length capped. A scanner echoing a rejected request back in its error would otherwise have disclosed those credentials to any editor able to trigger the error. The same protection covers exception messages and the TYPO3 log, including credentials quoted inside a JSON request.
- The Missing Alternative Texts view no longer escapes the record-type restriction. Tables whose type select declares `authMode` but populates its options only at render time (for example via `itemsProcFunc`) previously contributed no filter at all, and a reference whose parent record was deleted or belongs to another workspace was listed without the restriction the parent carries. The filter now mirrors `checkAuthMode()`, administrators are exempt from it entirely, and orphaned references are gone from the listing and count.
- Marking a file reference decorative no longer empties its alternative text and title when the editor may not set the decorative flag itself. The two halves of that change were judged separately, so the fields were silently wiped while the flag stayed off; the change is now applied whole or not at all, in either direction.
- Alternative-text generation skips images larger than 20 MB instead of base64-encoding them into memory first, only for the OpenAI API to reject them for exceeding its own limit.
- Disabling AI alternative-text generation — through the `disableAltTextGeneration` extension configuration or by removing `openAIApiKey` — now takes effect immediately: the generation endpoint re-checks both on every request, so generation controls rendered before the change no longer keep spending OpenAI credit or uploading images to OpenAI while their signed request remains valid.
- The inline HTML scan report is served with stricter security headers: forms and base-URL changes are blocked, the report cannot be framed, and subresource requests no longer leak the report URL — which carries the access token — through the Referer header.

### Documentation

- The integrator documentation shows how to keep `openAIApiKey` and `scannerApiToken` out of the versioned `config/system/settings.php` using environment variables in `config/system/additional.php`, explains how HTTP Basic Authentication interacts with the structure analysis (browser sign-in) as opposed to the scanner (site-configuration credentials), and lists every extension-configuration and Page TSconfig option with its shipped default.
- The integrator documentation states explicitly that the shipped landmark default (`TCEFORM.tt_content.tx_mindfula11y_landmark.removeItems` hiding `main`, `banner`, `contentinfo` and `form`) adjusts the FormEngine select only and is an editorial guardrail, not an enforced restriction.
- README and guides were brought in line with the current behavior and restructured around the heading and landmark structure checks, the core workflow: they state that the checks analyze any rendered page while fixing in the backend requires templates using the ViewHelpers, the editors' guide explains fixing heading levels and landmark roles in the structure tree, and optional features (scanner, form-error title prefix) follow the essentials. In detail: the validation-error title prefix is disabled by default (the README and the documentation landing page claimed the opposite); installation now covers the database schema update and the heading-type upgrade wizard; the permissions checklist lists the grants that actually gate scans (edit access to the page itself, live workspace), the Missing alternative text feature and the decorative toggle; the troubleshooting table points to the site configuration for Basic Auth credentials and explains the 15-minute request expiry; `mindfula11y:cleanupscans` documents its 30-day default. UI names follow the current labels (Overview, Content module on TYPO3 14), and the developer guide now leads with the heading and landmark ViewHelpers and shows how to wire the landmark name fields into `<mindfula11y:landmark aria="…">`. All screenshots were retaken on TYPO3 14; the README's scanner screenshot previously showed the overview, and the editors' guide showed a placeholder.
- The scanner documentation states that the AI review needs MindfulAPI 0.7.1 or later, that a full-site crawl uses MindfulAPI's default limits (250 pages, 4 links deep) and a targeted scan at most 500 pages, and adds troubleshooting for the private-target block (the usual first-run failure on DDEV, where `*.ddev.site` resolves to 127.0.0.1: set `SCAN_TARGET_ALLOW_HOSTS` or `SCAN_ALLOW_PRIVATE_TARGETS` on MindfulAPI), for pages that could not be scanned and for the scanner's rate limit.
- The developer documentation explains that heading relations resolve only within one render pass (uncached plugins on cached pages must pass `type` or record arguments), recommends table-prefixed `relationId` values when several tables register relations, and shows how content types registered by later-loading extensions get the Accessibility tab.

## [0.12.0] - 2026-07-12

Frontend platform release. The entire backend frontend is rewritten as
TypeScript/Lit shadow-DOM web components, scans gain an optional AI review
via MindfulAPI's agent audit, and the heading structure check now validates
the actual rendered outline with axe-core-aligned semantics.

**Requires [MindfulAPI](https://github.com/crinis/mindfulapi) v0.7.0 or
later for scanner features** — the extension now talks to the versioned
`/v1` API routes and consumes the AI agent audit fields introduced there.

### Added

- Per-reference **Decorative image** control for image references. Decorative references store an
  explicit empty alternative and title, are omitted from missing-alt counts and render as
  `alt=""` without a `title` attribute through native `f:image` and image-mode `f:media`;
  templates must not override them with non-empty explicit `alt` or `title` arguments. The
  description remains available as a visible caption.
- Optional **AI review (agent audit)** for scans: MindfulAPI (v0.7.0+) can run
  a language-model audit alongside the axe-core scan, covering image alt text,
  heading structure, link purpose, form labels and page title. Editors opt in
  per scan via an "Include AI review" toggle; findings render in a dedicated
  AI review section with severity, confidence, WCAG reference and suggestion.
  Configured via `mod.mindfula11y_accessibility.scan.aiAudit.*` Page TSconfig
  (`enable`, `default`) — automatically created scans never request
  an audit, so no LLM cost is incurred by simply browsing the backend.
- **Accessible server-side form errors.** When a TYPO3 EXT:form submission
  fails server-side validation, the final page title is prefixed with a
  localized `Error:` (`Fehler:` in German) following the GOV.UK validation
  pattern, so assistive technology announces the failure state as the response
  loads. `typo3/cms-form` is an optional dependency; detection is automatic
  with no template, marker or TypoScript integration, and native HTML5
  validation is unaffected. Toggled globally by the
  `enableValidationErrorTitlePrefix` extension configuration (on by default).
- Frontend CI (lint, typecheck, unit tests, build, committed-output
  verification); TER publication is now gated on the same verification of the
  tagged commit.

### Changed

- AI review requests now run every skill enabled by MindfulAPI's `AGENT_SKILLS`
  setting when Page TSconfig omits `aiAudit.skills`. Integrators can still
  configure a smaller subset or an empty list; TYPO3 forwards explicit lists
  unchanged so MindfulAPI remains the single validation and whitelist authority.
- **Frontend rewritten as TypeScript/Lit shadow-DOM web components.** Typed
  sources under `Resources/Private/Source/` are compiled to the shipped ES
  modules; every component renders into its own shadow root with layered CSS
  over a token bridge onto TYPO3's backend variables. The module UI follows
  the backend color scheme (including dark mode), holds its own text to WCAG
  AAA contrast, announces status changes through pre-rendered live regions,
  and is hardened for keyboard use, 200 % zoom and 320 px reflow. Scan
  polling now also resumes when a running scan's element is re-inserted into
  the DOM (e.g. after tab switches).
- **The heading structure check validates the rendered outline.** All
  `h1`–`h6` of the analyzed page are included — also headings rendered
  without record binding (or without the ViewHelper), which were previously
  invisible to the check. Missing `<h1>`, multiple `<h1>` and empty headings
  are now flagged for those as well; record-bound headings remain editable
  from the module.
- **Skipped-level detection follows axe-core's `heading-order` semantics.**
  Only an increase of more than one level against the nearest shallower
  preceding heading is an error. Headings before the first `<h1>` (e.g.
  navigation or sidebar region labels — a W3C WAI-recommended pattern) and
  decreases in level are no longer flagged.
- Alt-text generation in FormEngine moved from a custom renderType to a TCA
  `fieldControl` on core's own input element: the Generate button is now an
  icon control next to the field, and core's placeholder/override-checkbox
  behavior applies unmodified to `sys_file_reference.alternative`.
- Missing-alt cards were rebuilt with inline save/generate feedback and a
  callout showing the file-metadata fallback label where one exists.
- Development-only site sets, the visual-editor demo resources and the
  rendered `Documentation` are excluded from both dist channels
  (Packagist git archives and TER packages).

### Fixed

- The form landmark is hidden from content editors by default, alongside the
  other structural landmarks intended to be controlled at template level.
- The **Use header as landmark name** toggle no longer reloads the content
  element form; saving still selects the header or custom landmark name.
- New inline image references are no longer discarded when the decorative-image
  permission guard cannot resolve submitted relation columns. The guard resolves
  the parent file field and rejects only unauthorized decorative-state changes,
  preserving alt text, title, crop and link metadata.
- Landmark analysis no longer treats unnamed forms as landmarks or reports
  matching labels on different landmark roles as duplicates.
- The decorative-image visibility condition now composes with existing TCA
  `displayCond` rules for file-reference alternative text and titles.
- File-metadata alternative placeholders are shown only to backend users who
  may read `sys_file_metadata.alternative`.
- Decorative image changes now enforce edit access to the reference's parent record and file
  field, preventing direct DataHandler requests from bypassing the module's permissions.
- `mod.mindfula11y_accessibility.missingAltText.ignoreColumns` is now
  actually read (it was documented but never consumed); the undocumented
  legacy path `mod.mindfula11y_missingalttext.<table>` keeps working for
  existing installs. The shipped `tt_content = image` default was removed —
  it had always been inert, and activating it would have hidden the standard
  image/textpic content element references from the check.
- `mod.mindfula11y_accessibility.missingAltText.ignoreFileMetadata` is now
  implemented without changing existing missing-alt results: with `0`
  (default), the metadata fallback counts as sufficient and editors get a
  filter toggle to show covered references anyway. Set it to `1` to require
  alternative text directly on every file reference.
- Scan status polling no longer floods screen readers: the interim loading
  view and unchanged statuses stay out of the live region, which now only
  announces actual status transitions.
- Scans pruned by the scanner's retention policy no longer strand the module
  on a loading error: the backend answers 404 for a scan the scanner no
  longer knows, and the module forgets the stored id and creates a fresh
  scan (when auto-create is enabled) instead of showing a permanent error.
- Canceling a scan that finished at the same moment no longer pins a
  "Failed to cancel scan" error over the results — the conflict answer is
  resolved silently by loading the final scan state.
- A single transient poll failure while a scan is running no longer stops
  automatic updates for good: both the scan module and the compact issue-count
  callout now retry on the next interval instead of freezing on a loading
  error until manually refreshed.

### Removed

- The `mindfula11yAltText` FormEngine renderType (`InputAltElement`). TCA
  overrides referencing it must switch to the `mindfula11yGenerateAltText`
  fieldControl; the extension's own overrides for `sys_file_reference` and
  `sys_file_metadata` are migrated.
- The flat legacy modules directly under `Resources/Public/JavaScript/`.
  Modules now live under `element/`, `service/` and `lib/` paths, and
  `@mindfulmarkup/mindfula11y/` maps the whole directory — imports of the
  old flat module names must be updated.

### Documentation

- Documented the MindfulAPI v0.7.0 minimum requirement in the README, the
  docs landing page and the integrators chapter, and clarified the
  `ignoreColumns` / `ignoreFileMetadata` TSconfig semantics.

## [0.11.1] - 2026-06-30

Bugfix release. Resolves a fatal error in the heading ViewHelpers when the
heading level is resolved from the database, and clarifies how to reference
translated records from templates.

### Fixed

- Fixed a fatal `TypeError` in `mindfula11y:heading`, `mindfula11y:heading.sibling`
  and `mindfula11y:heading.descendant` when the heading type is resolved from the
  database — i.e. the ViewHelper is used with the record arguments but without an
  explicit `type`. `AbstractHeadingViewHelper::resolveHeadingType()` returned a
  string instead of the declared `HeadingType`, so the frontend rendered a 500
  error whenever the referenced record had a stored heading type. Present since
  v0.5.0.

### Documentation

- Documented resolving the localized record uid for translated content
  (`data._LOCALIZED_UID` in the classic data-array rendering, and
  `record.computedProperties.localizedUid` in the TYPO3 14 `record` / `PAGEVIEW`
  pipeline), including why the Fluid `{… ?: …}` shorthand must not be used for it.

## [0.11.0] - 2026-06-18

TYPO3 14 LTS compatibility release. Mindful A11y now supports TYPO3
14.3 LTS alongside TYPO3 13.4 LTS, with backend module adjustments,
scanner hardening, and permission-aware missing-alt results for editor
workflows.

### Added

- TYPO3 14.3 LTS compatibility alongside TYPO3 13.4 LTS.

### Changed

- Renamed the extension title to "Accessibility Toolkit" and refreshed the
  composer/EM description to cover the full feature set.
- Updated backend module selector handling for TYPO3 14 while retaining
  TYPO3 13.4 compatibility.

### Fixed

- Aligned missing-alt counts and pagination with backend user file-mount
  permissions.
- Adjusted scanner permissions so editors no longer need direct access to
  internal scan-state page fields.

### Security

- Blocked direct backend writes to internal scanner state fields.
- Validated scanner-provided URLs before rendering backend links or images.
- Made demand HMAC input construction unambiguous.

---

This changelog was introduced during 0.10.0 (beta) development. Detailed notes
for earlier releases predate it — see the git tags and GitHub Releases:

- 0.3.0 — 2025-08-19
- 0.2.1 — 2025-08-19
- 0.1.1 — 2025-06-04
