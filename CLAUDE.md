# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a WordPress plugin that syncs calendar events from ChurchTools to WordPress Events Manager. It depends on the [Events Manager plugin](https://wordpress.org/plugins/events-manager/) being installed and active.

## Commands

### Install dependencies
```bash
cd /path/to/wp-content/plugins/churchtools-wpcalendarsync
composer install
```

### Update dependencies
```bash
composer update
```

**PHP executable:** `c:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe` (Laragon updates the patch version in place — check `c:\laragon\bin\php\` if the path is gone)

**Composer:** not on `PATH`; run it as `& "<php.exe>" "c:\laragon\bin\composer\composer.phar" <cmd>`

## Releasing a New Version

1. Update `CHANGELOG.md`. Add a `## <YYYY-MM-DD>` section whose **first line is `- Release v1.x.y`** — the release workflow keys off that exact marker to build the GitHub release description, so the version must match the tag. Write the entries for a user reading the releases page, not just for the repo
2. Bump the version in `churchtools-wpcalendarsync.php` — update **both** the plugin header (`Version:` line) and the `CTWPSYNC_VERSION` constant (search with grep, line numbers shift over time)
3. Commit and push, then create a git tag in the form `v1.x.y`
4. GitHub Actions builds and publishes the release ZIP, and **fills the release description from that `CHANGELOG.md` section automatically** (the `- Release v1.x.y` marker line itself is stripped, and a `**Full changelog:** …/compare/<prev tag>...<tag>` link is appended). See the `Extract release notes from CHANGELOG.md` step in `.github/workflows/build-plugin.yml`
5. Check the published release. If the changelog section is missing or misnamed, the job logs a `::warning::` and publishes a bare `Release 1.x.y` — fix `CHANGELOG.md` and edit the release body (`gh release edit v1.x.y --notes-file <file>`). The release title defaults to the bare version number, so edit it (`--title`) when a headline would help
6. If the run fails (the tag must equal `v<plugin version>`, and GitHub API outages happen — every release API call is retried 5×), re-run it or start it manually for the existing tag: `gh workflow run build-plugin.yml -f tag=v1.x.y`. Don't delete/re-push the tag. A manual run rebuilds the ZIP and replaces the asset; an already existing release keeps its title and notes. Don't build the ZIP by hand on Windows — the workflow's `rsync` excludes (`tests`, `.github`, `.gitignore`, …) apply at **every** folder level including `vendor/`, and a local `git archive` yields CRLF files

### Release History

| Version | Date       | Highlights |
|---------|------------|------------|
| 1.6.2   | 2026-12-02 | Bug fixes (locations) in `getCreateLocation()`: the street of a new location was written to the non-existent `location_street` instead of `location_address` (PR #30, @danmo24); matching compared `$emLocation->town`/`->postcode`, which are **not** EM short names (only `name`, `id`, `slug`, `status`, `owner`, … are; others read as `null` via `EM_Object::__get`), so locations with a town/postcode never matched and duplicates were created — now `location_town`/`location_postcode`, reusing the lowest id among identical locations. Always use the full `location_*` property names |
| 1.6.1   | 2026-11-30 | Bug fix (description): Markdown soft breaks are spaces again (1.6.0 used Parsedown `setBreaksEnabled` → every newline a `<br>`); `\`-newline hard breaks and `<br />`-only empty lines handled, soft newlines joined so `wpautop` can't re-break them. Bug fix (flyers): `uploadFromLocalFile()` passed the event month `Y/m` as `post_data['post_date']`; WP uses it for the uploads folder but `wp_insert_post` rejects it (`invalid_date`) **after** the file was moved, so every new flyer failed each cycle (and left an orphan file). Now converted to `Y-m-01 00:00:00`; the WP_Error message/code is logged; no more doubled `.pdf.pdf` name |
| 1.6.0   | 2026-11-30 | New: the ChurchTools description is Markdown (editor formats: headings 1–3, lists, quote, code block) and was shown literally in WP; now converted to HTML via `ctwpsync_description_to_html()` (`includes/DescriptionFormatter.php`, new dependency `erusev/parsedown` 1.8.0). In-constraint dependency bumps (`guzzle` 7.15.5→7.17.0, `psr7` 2.13.1→2.13.6, `promises` 2.5.3→2.6.2, `monolog` 3.12.0→3.13.0, symfony polyfill/deprecation-contracts), `composer audit` clean, majors still blocked by the fork |
| 1.5.5   | 2026-11-25 | Bug fix (logging): the `churchtools-api` library file log was never actually off without `CTWPSYNC_DEBUG` (library default is on; PR #26, @JonFStr). `ctwpsync_configure_library_logging()` now sets it for the sync and the AJAX helpers and always disables the library's `php://stdout` handler; one-time `ctwpsync_cleanup_vendor_logs()` moves leftover vendor logs into the protected log dir |
| 1.5.4   | 2026-09-19 | Security: (1) flyer path traversal — library `File::downloadToPath()` wrote the unsanitised CT file name; replaced by `downloadFlyerToMediaLibrary()` (sanitised name, random private temp dir, cleaned up; also fixes flyers with spaces/umlauts in the name); (2) the saved API token is only reused for the saved URL (`ctwpsync_urls_match()`) in the connection/calendar/resource-type AJAX endpoints and on settings save; (3) SSRF: `ctwpsync_is_valid_remote_url()` requires a host resolving only to public IPs, opt-out `CTWPSYNC_ALLOW_PRIVATE_URLS` / filter `ctwpsync_allow_private_urls` |
| 1.5.3   | 2026-09-19 | Bug fix (images): replaced CT images never reached WP — a failed import (pre-1.5.2 auth download) or a same-filename match to the old attachment still recorded the new `ct_image_id`; now recorded only after a successful import, filename matches must be byte-identical, and events whose featured image isn't stamped with the current CT id are re-checked (self-heal). `_ctwpsync_ct_image_id` is multi-valued (`ctwpsync_get_ct_image_ids`/`ctwpsync_add_ct_image_id`); library-wide reuse by content fingerprint `_ctwpsync_image_md5`. Image sizes generated **after** the per-event transaction commits (`ctwpsync_finish_image_sizes`, `_ctwpsync_sizes_pending`, resumes via `wp_update_image_subsizes`) — host kills (~2 min limit on the reporting site) previously rolled back the attachment and caused re-uploads. Image clean-up: strict cross-name/folder pass (`ctwpsync_dedupe_identical_images`, reference check `ctwpsync_find_attachment_references`), shared-physical-file guard. Flyers: failed import no longer records the new `ct_flyer_id`. Status tab "Reset sync lock" (`ctwpsync_reset_sync_lock`). Sync Now starts an already-queued/overdue event instead of "Failed to schedule sync". `monolog` 3.12.0; tested up to WP 7.1.1 |
| 1.5.2   | 2026-09-07 | Bug fix (images): ChurchTools now requires authentication on the old `fileUrl` download link, so appointment images stopped importing and the `em_image_attr` direct-embed option served an unloadable `<img src>`. `processCalendarEntry()` now uses the image model's `getImageUrl()` (the unauthenticated REST download URL) with `?crop=original` appended for the uncropped original (PR #25, @JonFStr). Filename/extension validation, the `str_starts_with($fileURL, $ctBaseUrl)` SSRF check and image de-duplication are unaffected — they key on `getName()`/`getId()`, not the URL; flyers keep the authenticated `downloadToPath()` path. Also: the image debug log line now logs `$imageURL` so it shows the URL actually fetched (it previously omitted `?crop=original`); in-constraint dependency bumps (`guzzle` 7.15.2→7.15.5, `psr7` 2.13.0→2.13.1, `promises` 2.5.1→2.5.3, `monolog` 3.10.0→3.11.0), `composer audit` clean, majors still blocked by the fork |
| 1.5.1   | 2026-07-30 | Security (dependencies): `guzzlehttp/guzzle` 7.14.1→7.15.2 + `guzzlehttp/psr7` 2.12.5→2.13.0, clearing 4 moderate Dependabot advisories (redirect `Referer` fragment leak, unbounded response cookies, host-only cookie scope, `Proxy-Authorization` sent to origin). Major bumps (guzzle 8, psr7 3, promises 3, doctrine/cache 2) are blocked by the `5pm-hdh/churchtools-api` fork's `guzzlehttp/guzzle: ^7` / `doctrine/cache: ^1.11` constraints |
| 1.5.0   | 2026-07-15 | Media de-duplication + admin UX release. **Prevention:** the sync no longer re-downloads/re-uploads the same ChurchTools image or flyer for every event/repeating occurrence (which produced `name-1.jpg`…/`flyer-1.pdf`… copies) — attachments are stamped with `_ctwpsync_ct_image_id`/`_ctwpsync_ct_flyer_id` and reused library-wide; `wp_image_id` is now persisted. **Cleanup tools** (Tools tab): "Image de-duplication" and optional "Flyers" Scan/Clean up that collapse pre-existing duplicates — detection is filename-base + byte-identical (`md5`) hash, catching orphaned copies the mapping doesn't reference; the scan uses a single bulk query (no per-image `LIKE`, no hashing) and the cleanup runs in time-boxed auto-continuing batches so large libraries don't hit the reverse-proxy timeout. **Admin UX:** settings page reorganised into five tabs (Connection/Sync Options/Status/Tools/Logs). **Observability:** dedupe results logged to the plugin log at INFO; hardened AJAX (output buffering so PHP notices can't corrupt the JSON, memory raise, fatal-logging shutdown handler). |
| 1.4.0   | 2026-07-15 | Reliability & observability release for rate-limited/constrained hosts. **Bug fixes:** (1) sync silently stopped on rate-limited CT servers — a `429 Too many requests` aborted the whole sync every cycle (the `churchtools-api` library has no retry logic); now installs a Guzzle retry/backoff middleware (retries `429`/`5xx` up to 5×, honours `Retry-After` capped 30 s, else exponential 1/2/4/8/16 s) via `CTClient::setClient()`, with each retry logged; (2) "Sync Now" no-opped — the one-time `ctwpsync_single_sync_event` ran with no current user, now captures the admin ID and restores it via `wp_set_current_user()` like `do_this_ctwpsync_hourly`. **Robustness:** per-request Guzzle timeouts (connect 10 s / total 30 s) + 30 s image-download timeout + `set_time_limit(300)` refreshed per appointment; concurrency guard with heartbeat lease (`churchtools_wpcalendarsync_in_progress`) prevents overlapping syncs and self-heals after a kill. **New:** dashboard warnings for ≥`CTWPSYNC_FAILURE_WARN_THRESHOLD` (default 4) consecutive failures (`ctwpsync_consecutive_failures`/`ctwpsync_last_sync_error`) and for a sync aborted mid-run (`ctwpsync_last_run_aborted`, via shutdown handler + next-run start/finish-ts check), both only when `ctwpsync_is_configured()`; configurable log level (`log_level` ERROR/INFO/DEBUG, `CTWPSYNC_DEBUG` forces DEBUG, resolved by `ctwpsync_effective_log_level()`); in-admin log viewer (refresh/download/clear AJAX); timestamped log lines; sync-status times shown in the site timezone |
| 1.3.6   | 2026-07-14 | Metadata: `composer.json` PHP constraint `^8.1`→`^8.2` (matches `Requires PHP: 8.2`; `^8.1` allowed a broken install on 8.1 where `readonly` classes fatal); `Tested up to` `6.3.1`→`7.0.1` |
| 1.3.5   | 2026-07-14 | Security (dependencies): updated Guzzle stack to clear 5 Dependabot advisories — `guzzlehttp/guzzle` 7.10.0→7.14.1, `guzzlehttp/psr7` 2.8.0→2.12.5, `guzzlehttp/promises` 2.3.0→2.5.1; release ZIP installs deps from `composer.lock` at build time so the lockfile bump is the fix |
| 1.3.4   | 2026-07-14 | Security: stored XSS prevention in event description/title (`wp_kses_post`/`sanitize_text_field`); image download restricted to real image types; SSRF hardening of admin AJAX URL params; logs moved to hardened `uploads/ctwpsync-logs/` with unguessable name + rotation + one-time migration (`CTWPSYNC_DEBUG` gates library/debug logging); fixed manually-quoted `%s` in repeating query; test scripts moved to `tests/` and excluded from build |
| 1.3.3   | 2026-07-14 | Bug fix: cron cleanup used `wp_unschedule_hook()` so events scheduled with args are actually removed; user ID (not `WP_User` object) in event args; self-healing migration for duplicate/legacy events (PR #24) |
| 1.3.2   | 2026-03-04 | Bug fix: image filter skips non-EM_Event objects; guard `event_attributes` before `array_key_exists()` |
| 1.3.1   | 2026-03-02 | Bug fix: location fallback for empty `getMeetingAt()`; security fixes (XSS, SSRF, path traversal, log protection) |
| 1.3.0   | 2026-02-04 | Background sync with "Sync Now" button; sync status display; 57-min interval; AJAX token fix; EM dependency checks |
| 1.2.0   | 2025-12-06 | Option to deliver images directly from ChurchTools |
| 1.1.0   | 2025-10-29 | Events Manager 7.2+ compatibility; PHP 8+ fixes; cron deduplication |
| 1.0.x   | 2023–2025  | Initial releases: repeating events, image/flyer support, DST handling, tag support |

## Architecture

### Key Files

| File | Purpose |
|------|---------|
| `churchtools-wpcalendarsync.php` | Main plugin entry point. Registers WP hooks, cron scheduling, AJAX handlers, settings page, activation/deactivation hooks. |
| `churchtools-dosync.php` | Core sync logic (included dynamically at runtime). Fetches appointments from ChurchTools API and creates/updates WP Events Manager events. Contains `ctwpsync_getUpdatedCalendarEvents()` and `processCalendarEntry()`. |
| `includes/SyncConfig.php` | PHP 8.2 readonly class managing sync configuration. Handles de/serialization from WP options and POST data. |
| `includes/Logger.php` | PHP 8.2 readonly class `SyncLogger` with `LogLevel` enum (DEBUG/INFO/ERROR). Logs to `wpcalsync.log` in plugin dir. |
| `includes/DescriptionFormatter.php` | `ctwpsync_description_to_html()`: converts the ChurchTools Markdown description to HTML (see "Description formatting"). |
| `dashboard/dashboard_view.php` | Admin settings page UI (included from `ctwpsync_dashboard()`). Organised into five JS-switched tabs (Connection / Sync Options / Status / Tools / Logs) inside one `<form>`; a persistent bottom action bar holds Save + Sync Now. Form is `novalidate` (required fields may be on an inactive tab) with JS validation that jumps to the Connection tab on error; active tab persisted in `localStorage` (`ctwpsync_active_tab`). |

### Database

A custom mapping table `{prefix}ctwpsync_mapping` stores the CT→WP event ID mapping with columns: `ct_id`, `ct_repeating`, `wp_id`, `ct_image_id`, `wp_image_id`, `ct_flyer_id`, `wp_flyer_id`, `last_seen`, `event_start`, `event_end`. Created/migrated via `dbDelta()` in `ctwpsync_initplugin()`.

**Image de-duplication:** attachments imported for event images are stamped with a `_ctwpsync_ct_image_id` post-meta (the CT file id). Before downloading, `downloadEventImage()` looks that id up library-wide via `get_attachment_id_by_ct_image_id()` and reuses the single existing attachment (shared across all events/repeating occurrences using the same CT image, regardless of upload month) instead of letting `wp_upload_bits()` create `name-1.jpg`/`name-2.jpg` copies. `wp_image_id` is persisted in the mapping on insert/update; if the image import fails, the new `ct_image_id` is **not** recorded, so the next sync retries. The stamp is **multi-valued** (one `_ctwpsync_ct_image_id` row per CT id): the same picture uploaded to several CT appointments has several CT ids that all resolve to one attachment. Read/write it only via `ctwpsync_get_ct_image_ids()` / `ctwpsync_add_ct_image_id()` (main plugin file), never `update_post_meta` (which would collapse the ids). If no stamped attachment exists, the image is downloaded and a candidate — a sync-imported attachment with the same content fingerprint `_ctwpsync_image_md5` (library-wide; set on import, backfilled lazily via `ctwpsync_image_md5()`), the event's current featured image, or a same-name file in the month folder — is reused (and gets the id added) **only if byte-identical** (`md5`); a plain filename match used to resolve a replaced CT image to the old attachment (fixed in 1.5.3). New uploads are stamped + set as thumbnail and flagged `_ctwpsync_sizes_pending`; the sizes are generated by `ctwpsync_finish_image_sizes()` **after** `processCalendarEntry()`'s per-event `START TRANSACTION`/`COMMIT` (never inside it: a host kill would roll back the attachment and orphan its files). It generates/resumes sizes (`wp_update_image_subsizes`) and clears the flag, so a kill mid-generation is resumed instead of re-uploaded. On updates where the mapping's `ct_image_id` is unchanged, `processCalendarEntry()` still re-checks the image when the event's featured image isn't stamped with that CT id (self-heals events hit by that bug). Pre-existing duplicates (imported before this meta existed) are cleaned up on demand via the settings-page "Image de-duplication" Scan/Clean up buttons → `ctwpsync_dedupe_images()` (AJAX action `ctwpsync_dedupe_images`, in the main plugin file). Detection is **filename-base + hash**, not mapping-only: it starts from plugin image attachments (stamped, in `wp_image_id`, or a synced event's current featured image), finds siblings sharing the same base filename (strips WP `-N`/`-scaled` suffixes) in the same folder, confirms byte-identical via `md5_file`, keeps the lowest attachment id, re-points featured images + `wp_image_id`, stamps the kept one with the **union** of all members' CT image ids, and deletes the rest (skips any whose URL is in post content). This catches **orphaned** duplicates (the usual leftovers of the old re-download bug); an earlier mapping-only version missed them and reported 0. Featured images of synced events are resolved with a single SQL join (mapping → `{prefix}em_events` → `postmeta._thumbnail_id`), **not** `em_get_event()` per event (which timed out the scan on large calendars). After that same-name pass finishes, a stricter second pass `ctwpsync_dedupe_identical_images()` merges byte-identical (SHA-256) **stamped** attachments across names/folders; it deletes a copy only if `ctwpsync_find_attachment_references()` finds no reference by file path (plain + JSON-escaped) or attachment id in posts, postmeta (except `_thumbnail_id`, which is re-pointed) and options. Both passes skip attachments sharing one physical file. The clean-up is **time-boxed** (~45 s/request, `$budgetSeconds`): it returns `more => true` when it stops early and the dashboard JS auto-loops the AJAX call until done, so a proxy timeout can't kill a large clean-up mid-way.

**Flyer de-duplication:** flyers (event files with "flyer" in the name) use the same scheme with a **separate** meta key `_ctwpsync_ct_flyer_id` and `get_attachment_id_by_ct_flyer_id()` — event-file ids and appointment-image ids are different id spaces. `downloadEventImage` handles images (featured image); the flyer branch in `processCalendarEntry()` handles flyers (linked in `post_content` via `addFlyerLink()`, not set as thumbnail). `wp_flyer_id` was already persisted in the mapping; a failed flyer import does not record the new `ct_flyer_id`, and a mapped flyer stamped with a different CT id is re-imported. Pre-existing flyer duplicates are collapsed by a **separate** optional cleanup, `ctwpsync_dedupe_flyers()` (AJAX action `ctwpsync_dedupe_flyers`, "Flyers (optional)" buttons under the Image de-duplication section): per CT flyer it keeps the lowest still-existing attachment, stamps the meta, **rewrites the flyer URL in each affected event's `post_content`** to the canonical URL, sets `wp_flyer_id`, and deletes redundant attachments only when nothing (post content or featured-image) still references them. It is kept separate from the image tool because it edits published event content.

### WordPress Options

Settings stored in `ctwpsync_options` (array). Key fields:
- `url` — ChurchTools installation URL
- `apitoken` — ChurchTools API token
- `calendars` — array of `{id, name, category}` objects
- `import_past` / `import_future` — sync window in days
- `resourcetype_for_categories` — resource type ID for WP category mapping (-1 to disable)
- `em_image_attr` — Events Manager custom attribute name for referencing CT image URLs
- `enable_tag_categories` — sync CT appointment tags as WP categories
- `log_level` — plugin log verbosity: `ERROR` / `INFO` (default) / `DEBUG`. Read at sync start in `churchtools-dosync.php` to set `SyncLogger`'s `debugEnabled`/`infoEnabled`. `CTWPSYNC_DEBUG` forces `DEBUG`. Validate with `SyncConfig::sanitizeLogLevel()`

Sync-health options (standalone, not inside `ctwpsync_options`):
- `ctwpsync_consecutive_failures` — count of consecutive failed sync cycles; incremented in the `churchtools-dosync.php` catch block, reset to 0 on success. Drives the dashboard warning (`ctwpsync_admin_notice_sync_failing`) once it reaches `CTWPSYNC_FAILURE_WARN_THRESHOLD` (default 4) and `ctwpsync_is_configured()` is true
- `ctwpsync_last_sync_error` — `['message' => ..., 'time' => ...]` of the most recent failure, shown in the warning; deleted on success
- `ctwpsync_last_sync_started_ts` / `ctwpsync_last_sync_finished_ts` — unix timestamps for abort detection: a run records `started_ts` at the start and `finished_ts` on any clean end (success, caught error, or clean early return). If a later run sees `started_ts > finished_ts`, the previous run was aborted (hard kill). See `ctwpsync_check_previous_run_aborted()` + shutdown handler `ctwpsync_detect_aborted_sync()`
- `ctwpsync_last_run_aborted` — `['message' => ..., 'time' => ...]` set when an abort is detected; drives the immediate `ctwpsync_admin_notice_sync_aborted` notice (takes precedence over the consecutive-failures notice); cleared on the next successful sync

### Cron / Sync Flow

1. Plugin schedules `ctwpsync_hourly_event` every 57 minutes via `wp-cron`
2. Cron fires `do_this_ctwpsync_hourly()` → `do_action('ctwpsync_includeChurchcalSync')` → includes `churchtools-dosync.php`
3. "Sync Now" button triggers `ctwpsync_single_sync_event` as a one-time cron event and calls `spawn_cron()`
4. Sync status tracked via transients: `churchtools_wpcalendarsync_in_progress` (10-min lease with heartbeat; admins can release it early via the Status tab "Reset sync lock" button → AJAX `ctwpsync_reset_sync_lock`), `churchtools_wpcalendarsync_lastupdated`, `churchtools_wpcalendarsync_lastsyncduration`

### Logging

- Plugin log lives in `wp-content/uploads/ctwpsync-logs/wpcalsync-<hash>.log` (hardened dir with `index.php`/`.htaccess`/`web.config`; `<hash>` from `wp_hash()` makes the URL unguessable). Path via `ctwpsync_log_file()`. Rotates at 5 MB keeping one `.1` generation.
- Verbosity is controlled by the `log_level` setting (ERROR/INFO/DEBUG) on the settings page; read at sync start. `CTWPSYNC_DEBUG` (`true`) in `wp-config.php` forces DEBUG **and** additionally enables the `churchtools-api` library's own file log (fixed, non-relocatable `*.log` files in `vendor/`). Off by default.
- The library enables its file log **and** a `php://stdout` handler by default, so every use of the library must call `ctwpsync_configure_library_logging()` (main plugin file) first — the sync and the three AJAX helpers do. It sets the file log from `CTWPSYNC_DEBUG` and always disables the stdout handler. `ctwpsync_cleanup_vendor_logs()` moves vendor logs written up to 1.5.4 (when the file log was in fact always on) into the log dir once, guarded by `ctwpsync_vendor_logs_cleaned`.
- Admin log viewer on the settings page (dashboard/dashboard_view.php "Sync Log" section) with Refresh/Download/Clear, backed by AJAX actions `ctwpsync_get_log`, `ctwpsync_clear_log`, `ctwpsync_download_log` (all nonce + `manage_options`). Tail read via `ctwpsync_read_log_tail()`.
- Code outside the sync flow (e.g. the de-duplication AJAX callbacks) logs via `ctwpsync_get_logger()` in the main plugin file, which builds a `SyncLogger` at the effective log level (same file/verbosity rules as the sync). The image/flyer dedupe callbacks log an INFO result summary + any notes.
- `ctwpsync_migrate_logs()` (priority 4 on `plugins_loaded`) moves pre-1.3.4 logs from the plugin/vendor dirs into the new location once, guarded by the `ctwpsync_logs_migrated` option.

### ChurchTools API Library

Uses a fork of `5pm-hdh/churchtools-api` pinned to branch `appointment-tag-support` from `https://github.com/ref-nidau-ch/churchtools-api`. Loaded via `vendor/autoload.php`. Key namespaces used: `CTApi\CTConfig`, `CTApi\Models\Calendars\*`, `CTApi\Models\Groups\Person\PersonRequest`.

### Settings Migrations

Two migrations run automatically in `ctwpsync_migrate_settings()` (priority 5 on `plugins_loaded`):
- Old format (separate `ids`/`ids_categories` arrays) → new `calendars` array format
- Events Manager 7.1+ and 7.2+ compatibility migrations in `ctwpsync_initplugin()`

### Security notes

- **Flyer download:** never use the library's `File::downloadToPath()` — it writes `<path>/<name>` with the unsanitised CT file name (path traversal). Use `downloadFlyerToMediaLibrary()` (`churchtools-dosync.php`): `requestFileContent()` → sanitised name in a random temp dir → `uploadFromLocalFile()` → temp cleaned up.
- **Saved API token:** the AJAX helpers (`validate_connection`, `get_calendars`, `get_resource_types`) and `save_ctwpsync_settings()` only reuse the saved token when the URL matches the saved one (`ctwpsync_urls_match()`).
- **SSRF:** `ctwpsync_is_valid_remote_url()` requires http(s) and a host resolving only to public IPs (`ctwpsync_resolve_host()`); opt-out for self-hosted LAN servers via `CTWPSYNC_ALLOW_PRIVATE_URLS` / filter `ctwpsync_allow_private_urls`. Applied to the AJAX endpoints and to saving a **changed** URL (an unchanged saved URL is not re-checked).

### Description formatting (Markdown)

ChurchTools delivers the appointment description (`getInformation()`) as **Markdown** (editor formats: headings 1–3, bullet/numbered list, quote, code block, bold/italic/links; its serialiser also emits things like `&#x20;` for a leading space). `processCalendarEntry()` converts it with `ctwpsync_description_to_html()` (`includes/DescriptionFormatter.php`, Parsedown 1.8, strict mode so `#Hashtag` is no heading) **before** the `#LINK` replacement and `wp_kses_post()`. Raw HTML passes through the parser (sanitising stays with `wp_kses_post()` — don't enable Parsedown safe mode, it would escape HTML in older descriptions). The `#LINK:…:#` / `#FLYER:…:#` markers are swapped for placeholder tokens during parsing and restored verbatim. **Line breaks follow CommonMark, like ChurchTools' own display** (verified against real API data; `description` and the deprecated `information` field carry the same text): a plain newline in a paragraph is a soft break = space, the editor's Shift+Enter arrives as `\` + newline (rewritten to Parsedown's two-trailing-spaces form → `<br />`), and an empty line arrives as a paragraph containing only `<br />` (rewritten to `&nbsp;`, otherwise `wpautop` leaves a stray `</p>`). Because Events Manager runs `wpautop` at display time, which turns **any** newline left inside a paragraph into `<br />`, the function joins soft-break newlines to spaces in the generated HTML (outside `<pre>`, keeping newlines next to block tags) — don't use `setBreaksEnabled(true)` (1.6.0 did; it split "1⏎Begrüssung" over two lines). The function has no WP dependency; test with `php tests/test_description_markdown.php`.

### Special Text Markers in Event Descriptions

`churchtools-dosync.php` handles special markers in ChurchTools event descriptions:
- `#LINK:<text>:#` — replaced with a link to the ChurchTools event
- `#FLYER:<text>:#` — replaced with a link to an attached flyer file
