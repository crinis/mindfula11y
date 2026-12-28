# Integrators

This section is for TYPO3 integrators and administrators configuring the extension.

## Installation

```bash
composer require mindfulmarkup/mindfula11y
vendor/bin/typo3 extension:setup
```

`extension:setup` creates or updates the database fields. Alternatively use
**Admin Tools > Maintenance > Analyze Database Structure**.

## Upgrading from 0.12.0

Every installation needs the schema update. Most sites already store headings as strings
and can skip the legacy data wizard.

1. **Check the platform.** On TYPO3 13, update Core to at least 13.4.18. The TYPO3 14 line
   starts at 14.3. The extension supports PHP 8.2 through 8.4, subject to Core's own
   requirements. After release, projects requiring `^0.12` must allow `^0.13` to install it.
   Composer resolves the HTML parser (`masterminds/html5`) together with Core.
2. **Check custom heading values before deployment.** The schema narrows
   `tt_content.tx_mindfula11y_headingtype` to a nullable `varchar(10)`. All built-in values
   fit, including existing `div` values. If an importer or site package has written custom
   values, find affected rows with the query below (use `length` on SQLite). Back up and
   resolve any returned values before applying the schema change.

   ```sql
   SELECT uid, tx_mindfula11y_headingtype
   FROM tt_content
   WHERE CHAR_LENGTH(tx_mindfula11y_headingtype) > 10;
   ```

3. **Apply the schema during deployment** with `vendor/bin/typo3 extension:setup` before
   reopening the frontend or backend. This also adds `tt_content.tx_mindfula11y_childheadingtype`.
   Existing containers use automatic child heading levels. There is no backfill to schedule.
4. **Only for installations retaining numeric heading data**, keep
   `tt_content.tx_mindfula11y_headinglevel` until the migration is verified. Once the new
   column exists, run the wizard in **Admin Tools > Upgrade** or from the CLI.

```bash
vendor/bin/typo3 upgrade:run mindfulA11yHeadingTypeStringMigration
```

The wizard fills empty targets for legacy levels 1–6 (`h1`–`h6`) and −1 (`p`).
It preserves existing choices and leaves unknown levels for manual review.

### Site packages and scanner configuration

- **Fluid overrides.** Move any use of the extension's former `Layouts/Default.html` or
  `Partials/Header/All.html` into your site package and update its `lib.contentElement`
  layout or partial paths. For backend overrides, rename `Templates/Backend/General.html`,
  `Templates/Backend/WebLayout/GeneralAccessibility.html`, and
  `Partials/Backend/GeneralAccessibility.html` to `Overview.html` in their respective
  directories. Merge the current templates into your overrides. The structure element now
  takes `page-id` and `language-id`, the scan element reads `ai-audit-scan-modes`, and the
  missing-alt ViewHelper takes the selected `languageId` for all-language references.
- **Heading and landmark markup.** An explicit `type` on `<mindfula11y:heading.descendant>`
  renders that exact type. Use `ancestorId` with `levels` for a relative heading level.
  Empty headings keep the relation and omit the tag. A header or footer rendered through
  the landmark ViewHelper now announces a landmark. Use plain HTML for an article's local
  header or footer when it should have no landmark role. See the [developer guide](../Developers/Index.md).
- **Headings and landmarks without a record.** Templates that pass `recordUid` render as
  before. Inside a content element, `<mindfula11y:heading>` without `type` and `recordUid` and
  `<mindfula11y:landmark>` without `role` and `recordUid` now take heading type, role and name
  from that element, where they rendered a fixed `h2` and a plain `div`. Pass `type="h2"` or
  `role=""` to keep those. An empty `type` counts as none, and so does an empty `ancestorId`
  on `<mindfula11y:heading.descendant>`: check templates that fill either from a variable
  that can be empty. Page templates are not affected.
- **Structure previews.** If the backend and frontend have different origins, check that
  the web server or reverse proxy permits the backend to frame the preview. For pages behind
  HTTP Basic Auth, sign in to the frontend in the browser used for the backend.
- **External scanner.** AI review defaults to `single_url`. Sites that previously reviewed
  whole trees or crawls must explicitly allow `url_list` or `crawl` in
  `mod.mindfula11y_accessibility.scan.aiAudit.scanModes` and in MindfulAPI if it restricts
  modes. Move both legacy Basic Auth settings together when adopting
  [site-level credentials](#scanning-pages-behind-http-basic-authentication).
- **AI alternative text.** Generation now calls `/v1/chat/completions`; allow that path where
  outgoing requests are filtered, and for a restricted OpenAI API key that was limited to the
  Responses API. Check `openAIChatModel`: OpenAI has shut down `gpt-5-mini`
  and `gpt-5-nano`. See [AI service for alternative text](#ai-service-for-alternative-text).
- **Custom code.** If another extension calls the backend AJAX routes, orders middleware,
  imports JavaScript clients or uses PHP services directly, review the
  [integration changes](../Developers/Index.md#updating-custom-integrations-from-0120).
  Editors who kept a backend tab open over deployment should save their work and reload to
  obtain fresh signed requests.

## Feature activation checklist

1. **Templates:** render content headings with `<mindfula11y:heading>` and landmark containers
   with `<mindfula11y:landmark>` (see the [developer guide](../Developers/Index.md)). The
   structure checks analyze any page, but editors can only fix what these ViewHelpers render.
2. **Permissions:** grant editor groups the
   [permissions checklist](#permissions-checklist).
3. **Page TSconfig:** the structure checks and Missing alternative text are on by default. Switch
   features off per page tree where they are not wanted.
4. **Optional:** configure the [AI service for alternative text](#ai-service-for-alternative-text),
   and the [scanner](#scanner-integration).
5. **Optional:** enable the
   [validation-error page-title prefix](#validation-error-page-title-prefix).

## Extension configuration

Configure in **Admin Tools > Settings > Extension Configuration**.

![TYPO3 extension configuration screen for Mindful A11y showing AI service settings and scanner API URL/token settings](../Images/integrators-extension-settings.png)

| Setting | Default | Purpose |
| --- | --- | --- |
| `openAIApiKey` | _(empty)_ | API key of the AI service for alt text generation. Empty disables generation. |
| `openAIApiUrl` | `https://api.openai.com/v1` | Base URL of the AI service: OpenAI, or any [OpenAI-compatible service](#ai-service-for-alternative-text). Empty disables generation. |
| `openAIChatModel` | `gpt-5.4-mini` | Model ID as the service names it (free text). The model must accept image input. Empty disables generation. |
| `openAIChatImageDetail` | `auto` | OpenAI's image analysis depth (`auto`, `low`, `high`) — quality vs. cost. Other services may ignore it. |
| `disableAltTextGeneration` | `0` | Turns AI generation off globally; manual alt editing stays. |
| `scannerApiUrl` | _(empty)_ | Scanner base URL: protocol, host, optional port, no path. E.g. `http://localhost:3000` (MindfulAPI Docker default) or `https://scanner.example.com`. Empty disables the scanner. |
| `scannerApiToken` | _(empty)_ | Bearer token for the scanner API, if enabled there. |
| `enableValidationErrorTitlePrefix` | `0` | Prefixes the page title with `Error:` after failed EXT:form validation. |

### Keeping secrets out of settings.php

The Settings UI writes values in plaintext to `config/system/settings.php`, which is often under
version control. Leave `openAIApiKey` and `scannerApiToken` empty in the UI and set them from
environment variables in `config/system/additional.php`:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mindfula11y']['openAIApiKey'] = getenv('OPENAI_API_KEY') ?: '';
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mindfula11y']['scannerApiToken'] = getenv('MINDFULAPI_TOKEN') ?: '';
```

`additional.php` loads after `settings.php`, so these values win at runtime. The Settings UI
still shows and saves the `settings.php` values; it does not reflect the override.

### AI service for alternative text

**Generate** uploads the image to an AI service and asks it for an alternative text. The request
is a plain OpenAI Chat Completions call (`POST <openAIApiUrl>/chat/completions` with the image as
a base64 data URL), so OpenAI and every service offering that API with image input can be used.
Set `openAIApiUrl` to the service's base URL without the `/chat/completions` path, `openAIApiKey`
to its key and `openAIChatModel` to one of its image-capable models:

| Service | `openAIApiUrl` |
| --- | --- |
| OpenAI (default) | `https://api.openai.com/v1` |
| Azure OpenAI | `https://<resource>.openai.azure.com/openai/v1` |
| Google Gemini | `https://generativelanguage.googleapis.com/v1beta/openai` |
| Anthropic Claude | `https://api.anthropic.com/v1` |
| Mistral | `https://api.mistral.ai/v1` |
| Ollama (self-hosted) | `http://<host>:11434/v1` |

These are the base URLs each provider documents for its OpenAI-compatible endpoint; other
services and gateways offering the same API work the same way.

- **Model:** `openAIChatModel` is sent as entered. Providers retire models on their own
  schedule, so check the provider's model list when generation starts failing. The model must
  answer with plain text; one that answers in content parts is not supported.
- **URL:** an empty `openAIApiUrl` disables generation instead of falling back to OpenAI, so an
  unset environment variable never sends images to a service you did not choose. Redirects are
  not followed either: enter the final URL, the one the service answers at. Use `https://`
  for every service outside your own network: over `http://` the key and the image travel
  unencrypted.
- **Key:** sent as `Authorization: Bearer <openAIApiKey>`. An empty key disables generation, so
  enter any value for a service that needs none, such as a local Ollama.
- **Data protection:** the image leaves the TYPO3 server for the configured service. Choose a
  service — a regional deployment or a self-hosted model — that matches your requirements.
- **Image formats:** Generate is offered for `jpg`, `jpeg`, `png`, `webp` and `gif` files up to
  20 MB. A service that does not accept a format or size refuses the request; the editor sees an
  error and the refusal is logged.
- **Anthropic** describes its OpenAI-compatible endpoint as meant for testing and comparison
  rather than long-term production use.

A failed generation is written to the TYPO3 log as a warning with the model and the error.

## Page TSconfig

Default options shipped by the extension:

```typoscript
mod {
    mindfula11y_accessibility {
        missingAltText {
            enable = 1
            # ignoreColumns {
            #     <table> = <column>,<column>
            # }
            ignoreFileMetadata = 0
        }
        headingStructure {
            enable = 1
        }
        landmarkStructure {
            enable = 1
        }
        scan {
            enable = 0
            autoCreate = 1
            aiAudit {
                enable = 0
                default = 0
                scanModes = single_url
                # skills = image_alt_text,page_title
            }
        }
    }

    web_layout {
        mindfula11y {
            hideInfo = 0
        }
    }
}

TCEFORM.tt_content.tx_mindfula11y_landmark {
    removeItems = main,banner,contentinfo,form
}
```

`removeItems` hides the structural landmark roles (`main`, `banner`, `contentinfo`, `form`) from
the editor's select, so editors do not duplicate landmarks the template already provides. Like
all `TCEFORM` options, it only adjusts the form; it is not an enforced restriction.

### TSconfig options explained

All `mod.*` paths below are relative to `mod.mindfula11y_accessibility` unless shown in full.

| Option | Default | Used for |
| --- | --- | --- |
| `missingAltText.enable` | `1` | Shows the Missing alternative text feature. |
| `missingAltText.ignoreColumns` | _(unset)_ | Excludes file fields from the check, per table: `ignoreColumns { <table> = <column>,<column> }`. |
| `missingAltText.ignoreFileMetadata` | `0` | `0`: editors can filter out references covered by file metadata alt text, as TYPO3's `FileReference` renders it. `1`: require alt text on every file reference. |
| `headingStructure.enable` | `1` | Enables the heading structure check. |
| `landmarkStructure.enable` | `1` | Enables the landmark structure check. |
| `scan.enable` | `0` | Enables the scanner. `0` on a page also keeps it and its subpages out of targeted scans started higher up the tree. |
| `scan.autoCreate` | `1` | Starts a new scan on module load when content changed. |
| `scan.basicAuthUsername` | _(unset)_ | Deprecated — use `mindfula11y.scan.basicAuth.username` in the site configuration ([details](#scanning-pages-behind-http-basic-authentication)). |
| `scan.basicAuthPassword` | _(unset)_ | Deprecated — use `mindfula11y.scan.basicAuth.password` in the site configuration. |
| `scan.aiAudit.enable` | `0` | Offers the "Include AI review" toggle; needs MindfulAPI's agent feature ([AI review](#ai-review-agent-audit)). |
| `scan.aiAudit.default` | `0` | Pre-selects the AI review toggle; editors can switch it off per scan. |
| `scan.aiAudit.scanModes` | `single_url` | Scan modes the AI review is offered and accepted for, as MindfulAPI names them: `single_url` (one page), `url_list` (a page with child levels that resolves to several pages), `crawl`. A scan counts as the mode it is sent with: a page without subpages scanned with child levels is `single_url`. Every scanned page is reviewed and paid for, so widen deliberately. Where MindfulAPI restricts the modes too (`AGENT_ALLOWED_SCAN_MODES`, not in a release yet), it must list them as well. |
| `scan.aiAudit.skills` | _(unset)_ | Optional comma-separated skill subset. Unset: every MindfulAPI-enabled skill. An empty value switches the AI review off: the toggle is not offered and requests are refused. |
| `mod.web_layout.mindfula11y.hideInfo` | `0` | Hides the Mindful A11y info box in the page module. |

## Permissions checklist

Grant editor groups the permissions below. Missing permissions usually show up as hidden or
disabled features, not as errors.

| Permission | Needed for | Without it |
| --- | --- | --- |
| Backend module `mindfula11y_accessibility` | Opening the module | Module not listed under **Web** (TYPO3 14: **Content**). |
| Page read access (`PAGE_SHOW`) in the relevant trees | Selecting pages | "No page selected" / empty results. |
| Allowed languages for the page's languages | Per-language checks | Language menu missing or empty. |
| File mount read access | Listing images in the alt text workflow | Images are not listed. |
| `sys_file_reference` read + field `alternative` | Missing alternative text | Feature hidden. |
| `sys_file_reference` write + field `alternative` | Editing alt text | Field read-only or saving fails. |
| `sys_file_reference` fields `tx_mindfula11y_decorative`, `alternative` and `title` | Marking images decorative (this also empties alt text and title) | Decorative toggle read-only. |
| `sys_file_metadata` field `alternative` | Considering inherited metadata alt text | Inherited alt text ignored. |
| File mount `editMeta` | AI generation on file metadata | Generation disabled for metadata. |
| Edit the page record (page permission "Edit page", `pages` modify, page type allowed, no edit lock), live workspace | Starting or cancelling scans | Existing results remain available with read access. |

Editors need no field access to the internal scanner fields `pages.tx_mindfula11y_scanid` and
`pages.tx_mindfula11y_scanupdated`.

## Heading and landmark structure analysis

The structure checks need no external service. Make sure that:

- the editor's browser can load the selected page's frontend;
- the frontend can be framed by the TYPO3 backend: web-server or reverse-proxy
  `X-Frame-Options`/CSP headers added after TYPO3 must allow the backend origin;
- templates use the [ViewHelpers](../Developers/Index.md) for editable results; other headings
  and landmarks are analyzed but read-only;
- behind HTTP Basic Authentication, you follow
  [the section below](#structure-analysis-behind-http-basic-authentication).

The module renders the real frontend in sandboxed iframes at 375 × 812 and 1280 × 900 CSS pixels.
Only the extension's analysis script runs there, so page scripts and JavaScript-generated
structure are not analyzed. Site roots on another domain work too.

Access uses a signed ticket from the backend:

- It is stateless (not stored anywhere) and valid for 15 seconds.
- It is bound to the page, language, workspace, URL, backend user and origin. Moving the page or
  changing its permissions invalidates it.
- Module, page, workspace and language permissions are re-checked when it is redeemed.
- It travels in the query string: use HTTPS and keep query strings out of proxy and monitoring
  logs.

The extension sets the required per-request CSP itself.

### Structure analysis behind HTTP Basic Authentication

The analysis loads the page in the editor's browser, inside a sandboxed frame. The scanner's
[`mindfula11y.scan.basicAuth`](#scanning-pages-behind-http-basic-authentication) setting does
**not** apply — a frame cannot carry credentials. The browser's own authentication cache is used
instead:

- **Same origin, whole host protected (recommended):** editors already signed in to reach
  `/typo3`, so the browser re-sends the credentials. Keep the backend in the same protection
  space as the frontend (one realm for the whole host).
- **Different origin, or backend excluded from protection:** the frame cannot show the sign-in
  prompt. The module offers **Open page in new tab**; sign in there, then **Retry**. The browser
  caches the sign-in per origin until it is closed.

## Scanner integration

The scanner runs automated axe-core checks in a headless browser via the external
[MindfulAPI](https://github.com/crinis/mindfulapi) service. It requires **MindfulAPI 0.7.0 or
later** (versioned `/v1` routes and AI audit fields); older releases are not supported. The
[AI review](#ai-review-agent-audit) requires **0.7.1 or later**: without a `skills` list the
extension asks for every skill the server enables, which 0.7.0 rejects.

1. Run MindfulAPI with Docker:

   ```bash
   git clone https://github.com/crinis/mindfulapi.git
   cd mindfulapi
   cp .env.example .env   # then set AUTH_TOKEN and PLAYWRIGHT_WS_PATH (see below)
   docker compose up -d
   ```

   MindfulAPI's current `main` refuses to start until `.env` sets `AUTH_TOKEN` and
   `PLAYWRIGHT_WS_PATH` to random values of your own (for example `openssl rand -hex 32`); the
   example token of earlier releases is rejected. Compose publishes the API on `127.0.0.1` only.
   When TYPO3 runs on another host, put a reverse proxy with TLS in front of the API, or set
   `BIND_ADDRESS` deliberately (see the MindfulAPI README).

2. Set `scannerApiUrl` and `scannerApiToken` (MindfulAPI's `AUTH_TOKEN`) in
   [Extension configuration](#extension-configuration).
3. Enable the scanner in Page TSconfig: `mod.mindfula11y_accessibility.scan.enable = 1`.

Without `scan.enable = 1` the scanner area is hidden. Without `scannerApiUrl` the module shows a
"not configured" notice. The module does not probe MindfulAPI in advance: connection or API
errors appear in the scan view.

![Scanner panel in TYPO3 backend after successful MindfulAPI integration, showing scan controls and status](../Images/integrators-scanner-enabled.png)

Error messages shown to editors are shortened and never contain the API token or Basic Auth
credentials. The full message is written to the TYPO3 log.

### Scan modes: Targeted scan vs Full-site crawl

- **Targeted scan:** the current page, or its child pages up to `0/1/5/10/99` levels (scan scope
  menu). Child pages whose Page TSconfig sets `scan.enable = 0` are left out, as are pages the
  public cannot see (hidden, outside their publication period, or restricted to logged-in
  visitors). The AI review is decided once per scan, by the start page's `scan.aiAudit.*`
  settings, and then covers every page of that scan — child pages' own AI-review settings do not
  narrow it, so keep `scan.aiAudit.scanModes` at `single_url` where that matters.
- **Full-site crawl:** starts at the page and follows links within the selected language's URL
  space; other languages whose URLs are nested below it (such as `/fr/` below a default language
  at `/`) are excluded. Only offered on site root pages (`is_siteroot = 1`). The extension sends
  no page or depth limits, so MindfulAPI's defaults apply: at most 250 pages, followed up to 4
  links deep from the start page.
- **Page limit:** a targeted scan covers at most 500 pages, the most MindfulAPI accepts in one
  scan. A larger page scope is refused with "Too many pages for one scan"; select fewer levels.
- Starting or cancelling scans requires page edit access in the live workspace.
  Editors with read access can view the live result from a draft workspace.
- `scan.autoCreate` only creates single-page scans.


### Scanner quality and limitations

Automated checks reliably find many technical violations, but not everything — for example
content meaning, context or editorial quality. Treat results as a technical baseline and combine
them with manual reviews.

### Scanning pages behind HTTP Basic Authentication

Add the credentials to the site configuration, `config/sites/<identifier>/config.yaml`:

```yaml
base: 'https://staging.example.com/'
rootPageId: 1
# ...
mindfula11y:
  scan:
    basicAuth:
      username: 'scanner'
      password: '%env(MINDFULA11Y_SCAN_BASIC_AUTH_PASSWORD)%'
```

- Both values are required; if one is missing, no credentials are sent.
- The extension sends them server-side to the scanner, only for pages of that site. They never
  reach the browser.
- Use TYPO3's `%env(...)%` placeholder to keep the secret out of the committed file.
- Saving the site in **Site Management > Sites** keeps the `mindfula11y` key and its
  placeholders.
- Use a low-privilege account. Resolved values are visible to administrators in
  **System > Configuration** and cached in `var/cache/code/`, like any TYPO3 configuration value.

Do not put the credentials in site settings (`settings.yaml`): TYPO3 exposes site settings as
resolved TypoScript and page TSconfig constants, so anyone who can write page TSconfig could
print the password.

> Deprecated: the Page TSconfig keys `mod.mindfula11y_accessibility.scan.basicAuthUsername` /
> `basicAuthPassword` still work as a fallback, per page tree and without `%env()%` support. Once
> either key exists in the site configuration, it takes precedence. If either value is
> missing or blank, including an empty environment variable, the scanner receives no credentials.

These credentials apply to the scanner only; for the structure analysis see
[Structure analysis behind HTTP Basic Authentication](#structure-analysis-behind-http-basic-authentication).

### AI review (agent audit)

MindfulAPI can additionally run an **AI audit**: a language model reviews image alternative text,
heading structure, link purpose, form labels and page title, and reports findings with severity,
confidence and suggestions. Findings appear in a separate "AI review" section and always need
human judgement.

1. Enable the agent feature in MindfulAPI: `AGENT_ENABLED=true` plus provider, model and API key
   (see the MindfulAPI README). `AGENT_SKILLS` whitelists the allowed skills.
2. Enable the toggle per page tree in Page TSconfig:

```
mod.mindfula11y_accessibility.scan.aiAudit {
    # Offer the "Include AI review" toggle in the scan module.
    enable = 1
    # Pre-select the toggle for new scans (editors can still switch it off per scan).
    default = 0
    # Scan modes the review may run for, as MindfulAPI names them: single_url (one
    # page, the default), url_list (a page with child levels that resolves to
    # several pages), crawl. A page without subpages scanned with child levels is
    # sent as single_url. Every scanned page is reviewed (up to MindfulAPI's
    # AGENT_MAX_UNITS_PER_SCAN), so widening this is a deliberate cost decision.
    # Where MindfulAPI restricts the modes too (AGENT_ALLOWED_SCAN_MODES), it
    # must list them as well.
    scanModes = single_url
    # Optional comma-separated subset. Leave unset to run every skill enabled
    # by MindfulAPI's AGENT_SKILLS setting. An empty value switches the AI
    # review off (the toggle is not offered).
    # skills = image_alt_text,page_title
}
```

- The audit runs **only** when an editor starts a scan with the toggle checked. Automatic scans
  (page module info box, Overview tab) never request it, so browsing the backend costs nothing.
- Each audit consumes LLM tokens on the MindfulAPI side; set `default = 1` deliberately.
- `scanModes` is checked against the mode a scan is sent with, before the request leaves TYPO3.
  MindfulAPI's own `AGENT_ALLOWED_SCAN_MODES` restriction is not part of a release yet (releases
  up to 0.7.1 allow the review for every mode); with a MindfulAPI version that has it, list the
  modes there too.
- MindfulAPI validates `skills`; its `AGENT_SKILLS` whitelist stays authoritative.
- If MindfulAPI has the feature disabled, scan creation fails and the editor sees the API's
  explanation. MindfulAPI versions newer than 0.7.1 also refuse a scan whose requested skills
  have no usable model configuration (provider, model or API key missing), instead of running
  the scan without them.

### Scanner troubleshooting

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| Scanner area not visible | `scan.enable` is `0` | Set `mod.mindfula11y_accessibility.scan.enable = 1`. |
| Connection refused / timeout | Wrong `scannerApiUrl`, MindfulAPI not running, or its port published on `127.0.0.1` only (the Compose default) while TYPO3 runs elsewhere | Check `docker compose ps` and reachability **from the TYPO3 container**; check protocol and port, omit any path. For another host use a reverse proxy or MindfulAPI's `BIND_ADDRESS`. |
| `401` / `403` from the scanner | `scannerApiToken` missing or wrong | Match it to MindfulAPI's token. |
| Scans fail or are empty on a protected site | Basic Auth credentials not set | Set **both** `mindfula11y.scan.basicAuth.username` and `.password` ([details](#scanning-pages-behind-http-basic-authentication)). |
| "Scanner not configured" notice | `scannerApiUrl` empty | Set `scannerApiUrl`. |
| Full-site crawl missing | Page is not a site root | Use Targeted scan, or select the `is_siteroot = 1` page. |
| Scan actions missing | Draft workspace, or no edit permission on the page | Switch to live; see [Permissions checklist](#permissions-checklist). |
| "Invalid request signature" when scanning or generating alt text | View or edit form open longer than 15 minutes; signed requests expired | Save changes and reload. |
| "Scan target(s) not allowed: … Private and reserved network targets are blocked" | The site's host resolves to a private address, which MindfulAPI blocks by default. On DDEV `*.ddev.site` resolves to 127.0.0.1, so this is the usual first-run failure there. | On MindfulAPI, list the hostnames in `SCAN_TARGET_ALLOW_HOSTS` (exact names, no wildcards), or set `SCAN_ALLOW_PRIVATE_TARGETS=true` when the API is not reachable by untrusted clients. See MindfulAPI's DDEV network note. |
| "Last external scan — no page could be scanned", or "N of M pages could not be scanned" | MindfulAPI could not load those pages: unreachable from its network, a rejected certificate (self-signed on DDEV), or a blocked private target. MindfulAPI versions newer than 0.7.1 also count pages answering with an HTTP error (401, 403, 404, 5xx) as failed; 0.7.1 and earlier scan the error page itself. | Check reachability from the MindfulAPI container; for DDEV certificates set `IGNORE_HTTPS_ERRORS=true` on MindfulAPI; for protected sites set the [Basic Auth credentials](#scanning-pages-behind-http-basic-authentication). |
| "Scanner busy" while a scan runs | MindfulAPI's rate limit (`THROTTLE_LIMIT` requests per `THROTTLE_TTL` seconds per client); all editors share the TYPO3 server's address | The scan view retries after a pause and stops after repeated failures; raise the limit on MindfulAPI if editors hit it regularly. |

## Validation-error page-title prefix

When an EXT:form submission fails server-side validation, Mindful A11y prefixes the page title
with a localized `Error:` (`Fehler:` in German). Screen readers announce the failure as soon as the
response loads (GOV.UK validation pattern).

Enable `enableValidationErrorTitlePrefix` in **Admin Tools > Settings > Extension Configuration**;
it is off by default and applies installation-wide, as it is frontend response policy rather than
editor behavior.

`typo3/cms-form` is optional. Without it, the feature stays inactive. With it, detection is
automatic — no Fluid partial, marker, TypoScript or JavaScript needed. Native HTML5 validation
blocks the submission in the browser without a new response, so the title correctly stays
unchanged.

## Maintenance command

```bash
vendor/bin/typo3 mindfula11y:cleanupscans
vendor/bin/typo3 mindfula11y:cleanupscans --seconds=604800
```

Removes `tx_mindfula11y_scanid` from page records whose scan is older than `--seconds` (short
`-s`; positive integer, default `2592000` = 30 days).

Schedule it via Scheduler or cron with a threshold matching MindfulAPI's
`CLEANUP_RETENTION_DAYS`, so page records do not reference deleted scans. It is housekeeping, not
a prerequisite: the module also detects scans MindfulAPI has deleted, forgets the stale ID and —
with `scan.autoCreate` — starts a fresh scan.

![TYPO3 scheduler task configuration for periodic mindfula11y scan ID cleanup command](../Images/integrators-scheduler-cleanup-task.png)
