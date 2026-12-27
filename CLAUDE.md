# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What This Plugin Does

WordPress plugin that measures which ads generate leads. Each ad gets a tracking URL (`/ad/<hash>`, prefix configurable via `kntnt_ad_attr_url_prefix` filter). Clicks are recorded individually in a custom table (bots, speculative prefetches, internal traffic such as logged-in staff, and repeats of an already recorded unique platform click ID are not; test clicks via `?kntnt_ad_attr_test=1` are, flagged as tests), a first-party cookie stores the hash with a timestamp, and when a form submission triggers a conversion via the `kntnt_ad_attr_conversion` action, the most recent click receives full attribution (filterable via `kntnt_ad_attr_attribution` to support multi-touch models).

## Naming Conventions

All machine-readable names use `kntnt-ad-attr` (hyphens) / `kntnt_ad_attr` (underscores) as prefix. The PHP namespace remains `Kntnt\Ad_Attribution`. The GitHub URL (`kntnt-ad-attribution`) is the only exception.

| Context | Name |
|---------|------|
| Text domain | `kntnt-ad-attr` |
| Post type | `kntnt_ad_attr_url` |
| Custom tables | `{prefix}kntnt_ad_attr_clicks`, `{prefix}kntnt_ad_attr_conversions`, `{prefix}kntnt_ad_attr_click_ids`, `{prefix}kntnt_ad_attr_queue`; classes get them from the `Table` enum (`Table::Clicks->prefixed()`), migrations and `uninstall.php` spell them out |
| Capability | `kntnt_ad_attr` |
| DB version option | `kntnt_ad_attr_version` |
| Settings option | `kntnt_ad_attr_settings` |
| Cron hooks | `kntnt_ad_attr_daily_cleanup`, `kntnt_ad_attr_process_queue`, `kntnt_ad_attr_recover_queue` |
| REST namespace | `kntnt-ad-attribution/v1` |
| REST CPT base | `kntnt-ad-attr-urls` |
| All filters/actions | `kntnt_ad_attr_*` |
| Namespace | `Kntnt\Ad_Attribution` |
| Cookies | `_ad_clicks`, `_aah_pending`, `_ad_last_conv` |

## Architecture

**Singleton bootstrap:** `kntnt-ad-attribution.php` loads `autoloader.php` (PSR-4 for `Kntnt\Ad_Attribution\*` → `classes/*.php`), then `Plugin::get_instance()` creates the singleton which instantiates all components and registers hooks. A PHP 8.3 version check aborts with an admin notice if the requirement is not met.

**Component instantiation order in `Plugin::__construct()`:**

1. `Updater` — GitHub-based update checker
2. `Migrator` — database migration runner
3. `Settings` — centralized settings manager
4. `Logger(Settings)` — shared diagnostic logger
5. `Post_Type` — CPT registration
6. `Cookie_Manager` — cookie read/write operations (stateless)
7. `Consent` — three-state consent resolution
8. `Bot_Detector` — User-Agent filtering
9. `Speculation_Detector` — prefetch/prerender detection (v1.10.0)
10. `Internal_Detector` — internal traffic detection, registers the default `kntnt_ad_attr_is_internal` callback (v1.10.0)
11. `Click_ID_Store` — platform-specific click ID storage (v1.2.0)
12. `Queue(Settings)` — async job queue with configurable retry (v1.2.0)
13. `Queue_Processor(Queue, Logger)` — queue job dispatcher (v1.2.0)
14. `Click_Handler(Cookie_Manager, Consent, Bot_Detector, Click_ID_Store, Speculation_Detector, Logger)` — click processing & redirect
15. `Conversion_Handler(Cookie_Manager, Consent, Bot_Detector, Click_ID_Store, Queue, Queue_Processor, Logger)` — conversion attribution
16. `Cron(Click_ID_Store, Queue, Logger)` — scheduled cleanup tasks
17. `Admin_Page(Queue, Queue_Processor, Settings, Logger, Conversion_Store)` — admin UI orchestration; `Conversion_Store` (v1.10.0) holds the SQL of the conversion actions
18. `Rest_Endpoint(Cookie_Manager, Consent)` — REST API routes
19. `Settings_Page(Settings, Logger)` — settings page under Settings > Ad Attribution

**Lifecycle files (not autoloaded):**

- `install.php` — activation: grants `kntnt_ad_attr` capability to admin/editor, runs Migrator, registers CPT, flushes rewrite rules, schedules daily cron, creates log directory (`wp-content/uploads/kntnt-ad-attribution/`) with `.htaccess` protection.
- `uninstall.php` — complete data removal. Runs outside the plugin's namespace (no autoloader available), uses raw `$wpdb` queries. Drops all four custom tables, deletes CPT posts, removes capability from all roles, clears options (including `kntnt_ad_attr_settings`)/transients/cron, removes log directory.
- `Plugin::deactivate()` — clears cron (`kntnt_ad_attr_daily_cleanup`, `kntnt_ad_attr_process_queue` and `kntnt_ad_attr_recover_queue`), transients, and rewrite rules. Preserves data.

**Migrator pattern:** Version-based migrations in `migrations/X.Y.Z.php`. Each file returns `function(\wpdb $wpdb): void`. Migrator compares `kntnt_ad_attr_version` option with the plugin header version on `plugins_loaded` and runs pending files in order.

**Data model:** Tracking URLs are stored as CPT `kntnt_ad_attr_url` (with meta `_hash`, `_target_post_id`, `_utm_source`, `_utm_medium`, `_utm_campaign`). Individual clicks are stored in `{prefix}kntnt_ad_attr_clicks` with per-click UTM fields (`utm_content`, `utm_term`, `utm_id`, `utm_source_platform`) and a test flag `is_test` (v1.10.0, `TINYINT(1) NOT NULL DEFAULT 0`; a conversion inherits it through its click, so conversions have no flag of their own). Conversions are stored in `{prefix}kntnt_ad_attr_conversions` linked to specific clicks via `click_id`, with fractional attribution values and a `conversion_ref` (v1.10.0, `VARCHAR(36)`, indexed): `Conversion_Handler` generates one `wp_generate_uuid4()` per conversion and writes it on every row of it, so the rows a multi-touch model writes are one conversion; rows from before 1.10.0 got their own row ID as reference in the migration. Platform-specific click IDs are stored per click in `{prefix}kntnt_ad_attr_click_ids` (v1.10.0): composite PK `(click_id, platform)` where `click_id` is the click row's ID (as in conversions) and `value` is the platform's ID, plus an index on `(platform, value)` for the "click ID already recorded for this tracking URL?" lookup (`Click_ID_Store::find_original_click()`). Click IDs live exactly as long as their click row: `Cron` sweeps orphans after its click cleanups (`Click_ID_Store::delete_orphans()`) and `Admin_Page::permanently_delete_url()` deletes them with the clicks; there is no age-based cleanup. Async report jobs are stored in `{prefix}kntnt_ad_attr_queue` with auto-increment PK and status-based processing (`Job_Status` enum: pending, processing, done, failed; older SQL spells the statuses out); `conversion_ref` (v1.10.0, indexed, NULL for jobs from before 1.10.0) names the conversion a job reports, passed by `Conversion_Handler` as `Queue::enqueue()`'s last argument (reporters' item format unchanged).

**Shared utility methods (v1.5.1):** `Post_Type::get_valid_hashes(array $hashes)` returns hashes with published tracking URL posts (used by both `Conversion_Handler` and `Rest_Endpoint`). `Post_Type::get_distinct_meta_values(string $meta_key)` returns sorted distinct meta values for filter dropdowns (used by `Campaign_List_Table`).

**Adapter infrastructure (v1.2.0):** Click_ID_Store, Queue, and Queue_Processor are instantiated in Plugin constructor and injected into Click_Handler (Click_ID_Store), Conversion_Handler (Consent, Bot_Detector, Click_ID_Store, Queue, Queue_Processor), Cron (Click_ID_Store, Queue, Logger), and Admin_Page (Queue, Queue_Processor, Settings, Logger). Two new filters: `kntnt_ad_attr_click_id_capturers` and `kntnt_ad_attr_conversion_reporters`. Queue processing via `kntnt_ad_attr_process_queue` cron hook. If no adapters are registered, zero overhead.

**Settings and Logger (v1.8.0):** `Settings` manages plugin-wide configuration in a single `kntnt_ad_attr_settings` option with filter-based defaults: cookie_lifetime, dedup_seconds, enable_logging, log file sizes, and queue retry parameters. `Logger` writes timestamped diagnostic entries to `wp-content/uploads/kntnt-ad-attribution/kntnt-ad-attribution.log`, shared by core and add-on plugins. Log methods: `info(string $prefix, string $message)`, `warning(string $prefix, string $message)` (v1.10.0) and `error(string $prefix, string $message)`. File auto-rotation between configurable max/min KB limits. `Settings_Page` under Settings > Ad Attribution provides UI for log file size limits, cookie, and queue retry settings. Logging toggle and log file management (download, clear) are on the Tools > Ad Attribution page (`Admin_Page`).

**Queue management UI (v1.8.0, updated v1.9.0):** `Queue_List_Table` (WP_List_Table subclass) displays active and recently completed queue jobs with columns: Reporter, Description (label), Created, Last Attempt, Status. Status column shows human-readable messages: "Pending", "Attempt N ready/running/at [time]", "Success after N attempts", "Failed after N attempts". Row actions: "Run Now" (via `Queue_Processor::process_single()`, hidden for done jobs) and "Delete" (via `Queue::delete()`). The `Queue::enqueue()` method accepts optional `label`, per-job `retry_params` (attempts_per_round, retry_delay, max_rounds, round_delay), and `not_before` (Unix timestamp for deferred processing). Conversion reporters return structured items with `payload`, optional `label`, optional `retry_params`, and optional `not_before` keys.

**Conversion list (v1.10.0):** `Conversion_List_Table(Queue, date_start, date_end)`, rendered by `Admin_Page::render_conversions()` below the CSV export on the main (publish) view, lists one row per `conversion_ref`, newest first, for conversions with an attributed click in the page's date range (on `clicked_at`, like the main view), 20 per page with its own page argument `conversions_paged`. Per-click columns (tracking URL as source / medium / campaign, click time, content, term, weight, test) show one line per attributed click; Report Jobs shows `Queue::count_jobs_for_conversions()`. Row and bulk actions `conversion_delete`, `conversion_mark_test`, `conversion_unmark_test` (the `Conversion_Action` enum, with label and notice key; selection `conversion[]`; nonces `{action}_{ref}` and `bulk-conversions`; `Plugin::authorize()`) go to `Admin_Page::handle_conversion_action()`, which keeps to nonces, capability, the action and its notice and leaves the SQL to `Conversion_Store` (`count()`, `sharing_clicks()`, `delete()`, `flag_clicks_as_test()`): Delete removes the conversion's rows and keeps its clicks; Mark/Unmark set `clicks.is_test` on its attributed clicks (so the single exclusion in `Campaign_List_Table::build_from_where()` drops or restores them; other conversions on the same click follow, so Mark/Unmark affect, and the notice counts, every conversion on those clicks). Delete and Mark also call `Queue::delete_unfinished_for_conversions()` for the affected conversions (pending and failed deleted, processing counted and reported in a warning notice, done untouched). See `docs/admin-ui.md` "Conversions".

**Deferred queue processing (v1.9.0):** Jobs can specify a `not_before` Unix timestamp via `Queue::enqueue()`. The `dequeue()` method filters out jobs where `not_before` is in the future (NULL = immediately eligible). "Run Now" bypasses `not_before`. The `last_attempt_at` column tracks when each job was last processed, displayed in the admin queue table. `get_next_retry_time()` returns when the first pending job is ready (the later of its `retry_after` and `not_before`), in the past if one is ready now (v1.11.1). `schedule_at()` keeps a run that is due at or before the wanted time and replaces a later one. The Google Ads add-on also schedules `kntnt_ad_attr_process_queue` itself, when it resets failed jobs.

**Queue recovery (v1.11.1):** `Queue_Processor::recover()`, on the hourly `kntnt_ad_attr_recover_queue` event, processes ready jobs (`Queue::count_ready()`, same condition as `dequeue()`) when no `kntnt_ad_attr_process_queue` event is due, and logs a warning. It calls `process()` directly rather than scheduling, returns silently without reporters, and leaves `processing` jobs alone (risk of sending twice). The event is scheduled on `init` by `ensure_recovery_scheduled()`, not in `install.php`, so updated sites get it and a lost one is recreated.

**Click ID structured format (v1.9.0):** Reporters receive click IDs as structured arrays `['id' => string, 'captured_at' => int]` per platform instead of bare click ID strings. This is a breaking change for consumers of the `kntnt_ad_attr_conversion_reporters` filter that access click IDs.

**Per-click click IDs (v1.10.0):** `Click_Handler` reads click IDs before the click insert (for the repeat check) and stores them after it, keyed by `$wpdb->insert_id` (`Click_ID_Store::store( $click_row_id, $platform, $value )`). If the insert fails, the request records nothing else (no click IDs, `kntnt_ad_attr_click`, cookie entry or transport) and only redirects, so the invariant below holds. `Conversion_Handler` passes its `$linked_clicks` map (hash ⇒ attributed click row ID) to `Click_ID_Store::get_for_clicks()` and `get_campaign_data()`, so reporters get the click IDs and per-click fields (`utm_content`, `utm_term`, `utm_id`, `utm_source_platform`) of the attributed click, with `captured_at` = that click's `clicked_at`; a hash whose click carried no ID for a platform gets no entry for it. `get_for_hashes()` and `cleanup()` were removed. Multi-table `DELETE x FROM … JOIN …` statements, and deletes whose subquery contains a JOIN, silently delete nothing in Playground's SQLite translator; every delete in `Cron`, `Admin_Page` and `Click_ID_Store` uses JOIN-free subqueries (`IN (SELECT …)`, `NOT EXISTS`), so the integration tests verify them.

**Default date filter (v1.8.0):** `Campaign_List_Table::get_default_date_range()` computes the two most recent complete calendar weeks based on the WordPress "Week Starts On" setting. Used as the default when no date filter is provided.

**Merged admin view (v1.6.0):** The admin page is a single merged view (no tabs). Add-on plugins can still register custom views via `kntnt_ad_attr_admin_tabs` filter; when `?tab=<slug>` is passed, the `kntnt_ad_attr_admin_tab_{$tab}` action fires for rendering.

**Per-hash deduplication (v1.6.0):** Both click and conversion deduplication are per-hash (not global) and disabled by default. Controlled by `kntnt_ad_attr_dedup_seconds` filter (default: 0). Click dedup (v1.7.0, fixed v1.10.0) skips the DB insert when the same hash is in the `_ad_clicks` cookie within the window **and** a click row exists for that entry's exact `(hash, clicked_at)` (requires consent=true); the cookie is re-sent with the entry's original timestamp (expiry refreshed, window measured from the original click). An entry without a matching row is handled as a new click, which repairs cookies from older versions. Invariant: every `_ad_clicks` entry the plugin writes points at an existing click row, because `Conversion_Handler` links conversions by that exact match with no fallback (a miss skips the hash and logs a `Logger` warning). The exact `(hash, clicked_at)` lookup lives in one place, the static `Click_Lookup::find( $pairs )` (one query; returns hash ⇒ timestamp ⇒ `['id', 'is_test']`), used by `Click_Handler`, `Conversion_Handler` and `Rest_Endpoint`; unit tests of those classes state which rows exist with `TestFactory::clickRows()` / `everyClickRecorded()`. Conversion dedup stores `hash:timestamp` pairs in the `_ad_last_conv` cookie (same format as `_ad_clicks`).

**Counting rules (v1.10.0):** `Click_Handler::handle_click()` checks, in order: bot (`kntnt_ad_attr_is_bot` → redirect), speculative (`kntnt_ad_attr_is_speculative`, `Speculation_Detector`: `Sec-Purpose` contains `prefetch` or `Purpose: prefetch` → 503 + `nocache_headers()`, no redirect, nothing recorded, so the browser discards the prefetch), internal (`kntnt_ad_attr_is_internal` → redirect like a bot; skipped for test clicks), repeat (any captured unique click ID already recorded on a click of the same hash, via `Click_ID_Store::find_original_click()` → no row, no click ID, no `kntnt_ad_attr_click`; consent true sets the entry to the later of the existing entry's click (only if its row exists) and the original click, consent null transports the original click; redirect), click dedup, then record. No capturers → no repeat detection; the same click ID on another hash is not a repeat. A capturer registered as `[ 'parameter' => …, 'unique' => false ]` (v1.11.0, e.g. gbraid/wbraid, shared by many clicks) is captured and stored per click but skipped by the repeat check, so a request carrying only non-unique IDs is recorded. With logging enabled, each request that gets past the loop guard writes exactly one `Logger::info( 'CORE', 'Tracking URL request: outcome=… hash=<8 chars> sec_purpose="…" purpose="…" user_agent="…"' )` line (the `Request_Outcome` enum: `recorded|repeat|deduplicated|speculative|bot|internal`, plus `failed` written via `Logger::error()` when the click insert fails; `test=0|1` after the hash, no IP) via `Click_Handler::log_request()`; a further per-request fact goes into that line as another field, never a second line. 404s write no line. See `docs/click-handling.md` "Counting Rules".

**Internal traffic and test mode (v1.10.0):** `Internal_Detector` registers the default `kntnt_ad_attr_is_internal` callback: true for a valid logged-in session of a user with `kntnt_ad_attr`, checked via `current_user_can()` and, because WordPress resets the current user to 0 in a REST request without a nonce, via `wp_validate_auth_cookie( '', 'logged_in' )` + `user_can()`. Handlers ask through the static `Internal_Detector::is_internal()`. Switch-off: `add_filter( 'kntnt_ad_attr_is_internal', '__return_false', PHP_INT_MAX )`. A tracking-URL request with `kntnt_ad_attr_test=1` (`Click_Handler::TEST_PARAM`) is a test click: processed like any click (bot, speculative, consent, cookie, click IDs) but never internal, never a repeat and never deduplicated, so it always gets its own row with `is_test = 1`; the parameter is not forwarded. An internal conversion considers only `_ad_clicks` entries whose exact `(hash, clicked_at)` row is a test click and returns before writing anything when none remain. After the write, a conversion is a test if any linked click row is a test; then `kntnt_ad_attr_conversion_recorded` and reporters get `$context['test'] = true` (always present, `false` otherwise) and only reporters with `'supports_test' => true` are called. Test conversions are logged with their click rows and the reporters they reached. **Test traffic is excluded from the main view, its totals and the CSV export in one place: the `c.is_test = 0` condition on the clicks JOIN in `Campaign_List_Table::build_from_where()`**, which also drops their conversions (joined through `cv.click_id`); flagging a click row as a test is all it takes to remove it and its conversions from all three.

**Query parameter forwarding (v1.3.0):** Click_Handler merges incoming query parameters (e.g. `gclid`, `fbclid`) into the redirect target URL. Target URL parameters take precedence on collision. The merged set is filterable via `kntnt_ad_attr_redirect_query_params`.

**MTM parameter support (v1.4.0+):** Click_Handler populates empty postmeta fields (source, medium, campaign only) at click time from incoming UTM or MTM (Matomo Tag Manager) query parameters. Priority: stored value > UTM param > MTM param. Per-click fields (Content, Term, Id, Group) are captured from incoming parameters and stored directly in the clicks table. Admin UI labels use generic names (Source, Medium, etc.) without "UTM" prefix. Internal meta keys retain their `_utm_*` naming for backwards compatibility.

**Required Source/Medium/Campaign (v1.5.0):** Source, medium, and campaign are required when creating tracking URLs. Content/Term/Id/Group are not stored in postmeta — they vary per click and are stored in the `kntnt_ad_attr_clicks` table.

**Individual click and conversion recording (v1.5.0):** Replaced the aggregated `kntnt_ad_attr_stats` table with two new tables: `kntnt_ad_attr_clicks` (individual click records with per-click UTM fields) and `kntnt_ad_attr_conversions` (conversion attribution linked to specific clicks). Attribution uses a filterable last-click model (default: 1.0 to most recent click) via `kntnt_ad_attr_attribution`. Click retention is configurable via `kntnt_ad_attr_click_retention_days` (default: 365 days).

**Cached URL prefix (v1.5.1):** `Plugin::get_url_prefix()` caches the result of the `kntnt_ad_attr_url_prefix` filter in a static variable, ensuring the filter fires only once per request despite being called from multiple locations (rewrite rule, loop guard, robots.txt, hash generation).

## Hook Reference (Quick)

**Filters (18):** `kntnt_ad_attr_has_consent`, `kntnt_ad_attr_redirect_method`, `kntnt_ad_attr_url_prefix`, `kntnt_ad_attr_cookie_lifetime`, `kntnt_ad_attr_dedup_seconds`, `kntnt_ad_attr_pending_transport`, `kntnt_ad_attr_is_bot`, `kntnt_ad_attr_is_speculative`, `kntnt_ad_attr_is_internal`, `kntnt_ad_attr_attribution`, `kntnt_ad_attr_click_retention_days`, `kntnt_ad_attr_utm_options`, `kntnt_ad_attr_admin_tabs`, `kntnt_ad_attr_redirect_query_params`, `kntnt_ad_attr_click_id_capturers`, `kntnt_ad_attr_conversion_reporters` (a reporter definition may declare `'supports_test' => true`; only such reporters get test conversions, with `$context['test'] === true`), `kntnt_ad_attr_delete_cookies`, `wp_untrash_post_status` (priority 20, for CPT only).

**Actions (5):** `kntnt_ad_attr_click` (hash, target_url, campaign_data — fires for every recorded click, test clicks included; not for bots, speculative requests, internal traffic, repeats or duplicates), `kntnt_ad_attr_conversion` (trigger from form plugin), `kntnt_ad_attr_conversion_recorded` (attributions, context — fires only when the DB write recorded at least one conversion row; like reporters' `enqueue`, it receives only the recorded, positive-weight attributions, not renormalised; `$context['test']` is `true` for a test conversion), `kntnt_ad_attr_admin_tab_{$tab}` (custom tab rendering), `kntnt_ad_attr_daily_cleanup` (cron).

See `docs/developer-hooks.md` for full documentation.

## Tests

The test suite has three levels. See `docs/testing-strategy.md` for full details.

| Level | Framework | Tests | What it covers |
|-------|-----------|-------|----------------|
| PHP unit | Pest + Brain Monkey + Mockery | 394 | Individual class methods in isolation |
| JS unit | Vitest + happy-dom | 39 | `pending-consent.js` and `admin.js` |
| Integration | Bash + curl + WordPress Playground | 21 suites | End-to-end flows: click, click IDs, counting rules, internal traffic and test mode, conversion, recorded-conversion actions, deferred consent, admin, REST, cron, queue recovery and scheduling |

### Running tests

```bash
# All tests (unit + integration)
bash run-tests.sh

# Unit tests only (no Playground, fast)
bash run-tests.sh --unit-only

# Integration tests only
bash run-tests.sh --integration-only

# Filter by pattern
bash run-tests.sh --filter consent
```

### Environment detection

`run-tests.sh` resolves tool paths in three steps (highest priority first):

1. **Explicit overrides** — `PHP_BIN`, `COMPOSER_BIN`, `NODE_BIN`, `NPM_BIN` as env vars or in `.env.testing` (see `.env.testing.example`). Env vars take precedence over the file.
2. **DDEV auto-detection** — if `.ddev/config.yaml` exists in any parent directory, uses `ddev php` and `ddev composer`. Node/npm always run on the host (node_modules has platform-specific native binaries). DDEV services are started automatically if needed.
3. **Local PATH fallback** — resolves tools from PATH if no DDEV project is found.

WordPress Playground (integration tests) always runs on the host via local `npx`, regardless of mode.

### Running tests individually

```bash
# PHP unit tests (requires PHP 8.3 in PATH, or use ddev)
ddev php vendor/bin/pest
./vendor/bin/pest --filter CookieManager

# JS unit tests
npx vitest run

# Single integration test (requires Playground running on port 9400)
bash tests/Integration/test-click-flow.sh
```

### Requirements

PHP 8.3+, Node.js 20.18+, Composer 2, npm, curl, jq. With DDEV, only Node.js/npm and DDEV itself need to be installed locally. Dependencies are installed automatically by `run-tests.sh`.

### CI

GitHub Actions workflow (`.github/workflows/tests.yml`) runs all three levels on push/PR to `main`. PHP coverage via pcov; JS coverage via v8.

### Integration test architecture

Integration tests run against a disposable WordPress Playground instance (WASM-based SQLite, no MySQL needed). Two mu-plugins provide test infrastructure:

- `tests/Integration/fake-consent-plugin/` — simulates consent states via WP option
- `tests/Integration/test-helpers-plugin/` — REST endpoints for fixtures, DB queries, cookie manipulation, plus probe adapters switched on by option: a click-ID capturer (`set_probe_capturers "google_ads=gclid"`) and a conversion reporter (`set_probe_reporter on|supports_test`) that records every `enqueue` call (`get_probe_calls`). Suites using them call `reset_probes` at the end. Logging is switched with `set_logging on|off` and the log read or deleted with `get_log` / `clear_log` (`/test-set-logging`, `/test-log`). A probe listener on `kntnt_ad_attr_conversion_recorded` (`set_probe_recorded on`, `get_recorded_calls`) and a nonce-less conversion trigger (`trigger_conversion_without_nonce`) serve the internal-traffic suite. `withhold_capability on|off` withholds `kntnt_ad_attr` once the plugin's admin page is loading, so the plugin's own capability check refuses an action that carries a valid nonce. See `docs/testing-strategy.md` §7.2.

**Internal traffic is off in tests:** every suite triggers conversions as the logged-in admin, which the plugin treats as internal traffic and does not record. `test-helpers.php` therefore applies the documented one-liner (`kntnt_ad_attr_is_internal` → false at `PHP_INT_MAX`) unless option `test_internal_default` is `on` (`set_internal_default on|off`). Suites that test internal traffic switch it on and back off.

**Playground cookie store:** Playground's server does not pass a request's own `Cookie` header to PHP; php-wasm's `HttpCookieStore` replaces it with every cookie any earlier response has set. So every request carries the admin's logged-in cookie from the setup login, whatever curl sends with `-b`. To emulate a visitor without a session, send `X-Test-Visitor: anonymous`; `test-helpers.php` then strips the WordPress login cookies before WordPress determines the current user. Likewise, every request carries the `_ad_clicks` and `_aah_pending` that earlier visitors' responses set. To control which plugin cookies a request carries, send `X-Test-Plugin-Cookies: _ad_clicks=<value>` (or `none`; fixture `plugin_cookies`); `test-helpers.php` replaces the plugin cookies in `$_COOKIE` with those. Never use `curl -b` for them.

**Known WASM PHP gotcha:** Playground reuses the PHP process between requests. Manual `$_COOKIE`/`$_GET`/`$_POST` modifications persist across requests. The `test-clear-cookies` endpoint and `clear_cookies` fixture helper reset this state between tests.

## Specifications

All specs are in `docs/`. Read the relevant doc before implementing a feature:

| Doc | Covers |
|-----|--------|
| `architecture.md` | Data model, CPT args, hash generation, target URL resolving |
| `click-handling.md` | Click flow, rewrite rules, bot detection, click ID capture, redirect |
| `cookies.md` | Cookie format, attributes, size limits, validation regex |
| `conversion-handling.md` | Conversion flow, dedup, attribution formula, reporter enqueueing |
| `rest-api.md` | REST endpoints (set-cookie, search-posts), rate limiting |
| `client-script.md` | sessionStorage, pending consent, JS consent interface |
| `admin-ui.md` | Merged admin view, WP_List_Table, SQL queries, CSV export |
| `developer-hooks.md` | All filters/actions with implementation logic |
| `lifecycle.md` | Activation, deactivation, uninstall, migration, cron |
| `security.md` | Validation, nonces, capabilities, error handling, time zones |
| `coding-standards.md` | Full coding standards reference |
| `file-structure.md` | Project file organization, updates, translations |
| `consent-example.md` | Complete consent integration example (Real Cookie Banner) |
| `consent-scenarios.md` | Consent × dedup scenario matrix (click and conversion behavior per state) |
| `testing-strategy.md` | Test suite architecture, specifications, implementation plan |

## Coding Standards

- **PHP 8.3 features required:** typed properties, readonly, match expressions, arrow functions, null-safe operator, named arguments, `str_contains()`/`str_starts_with()`.
- `declare(strict_types=1)` in every PHP file.
- `[]` not `array()`. Natural conditions, not Yoda. Trailing commas in multi-line arrays.
- PSR-4 autoloading: `Kntnt\Ad_Attribution\Click_Handler` → `classes/Click_Handler.php`.
- PHPDoc on every class, method, property, constant. `@since 1.0.0` for initial release.
- Inline comments explain **why**, not what. Written for senior developers.
- All identifiers and comments in **English**.
- All user-facing strings translatable via `__()` / `esc_html__()` with text domain `kntnt-ad-attr`.
- All SQL via `$wpdb->prepare()`. All admin URLs via `admin_url()`. All superglobals sanitized.
- Errors are silent toward visitors, logged via `error_log()`.
- JavaScript: ES6+, IIFE with `'use strict'`, `const` default, arrow functions, `fetch` over jQuery.

## Known Gotchas

- `Plugin::get_plugin_data()` must pass `$translate = false` to WP's `get_plugin_data()` to avoid triggering `_load_textdomain_just_in_time` warnings when called before `init` (e.g. from Migrator on `plugins_loaded`).
- The CPT label uses a static string (not `__()`) because it has `show_ui => false` and is never displayed.
- `uninstall.php` runs without the namespace autoloader — use fully qualified function calls and raw `$wpdb`.
- `Post_Type` registers `wp_untrash_post_status` at priority 20 to override ACF (which overrides the default untrash status for all post types).
- The REST `set-cookie` endpoint has rate limiting: 10 requests per minute per IP via transient.
- The pending-consent transport (`_aah_pending` cookie, `#_aah=` fragment), the client script's `sessionStorage` and the `set-cookie` request all carry `<hash>:<timestamp>` pairs (v1.10.0), where the timestamp is the click row's `clicked_at`. `set-cookie` writes an entry only for a pair that exactly matches a click row, with the pair's own timestamp; bare hashes are ignored. `Click_Handler::handle_pending_consent()` takes the timestamp explicitly so it can refer to any recorded click.
- Select2 loaded from cdnjs has SRI (Subresource Integrity) hashes added via `script_loader_tag` / `style_loader_tag` filters.
- Hash generation uses `random_bytes(32)` — the hash is an opaque identifier, not derived from UTM parameters.
- The `kntnt_ad_attr_click` action fires for every recorded click (not for bots, speculative requests, repeats or deduplicated clicks) regardless of consent state, enabling companion plugins to capture platform-specific parameters even before consent is resolved.
- Admin page is registered under Tools (`add_management_page`), not as a top-level menu item.
- Two list tables share the admin screen (v1.10.0). `Admin_Page::handle_form_submission()` routes the conversion actions before the tracking-URL ones; a list table added to the page must not reuse the GET `action` values `trash`, `restore`, `delete` or the `post[]` checkbox (tracking URLs), nor `paged` (campaign table), or the existing router and pagination catch it.
- CSV export uses POST with its own nonce (`kntnt_ad_attr_export`) and reconstructs GET filter params from POST data for `Campaign_List_Table` compatibility.
- The global `kntnt_ad_attribution_delete_cookies()` function (v1.7.0) is defined in `kntnt-ad-attribution.php` after `Plugin::get_instance()`. CMP plugins call it from server-side opt-out hooks to expire HttpOnly cookies. The cookie list is filterable via `kntnt_ad_attr_delete_cookies`.
- Internal traffic detection is on by default, so an administrator checking a tracking URL or submitting a form records nothing. Test with `?kntnt_ad_attr_test=1` (see README "Testing a live setup"); the integration tests switch the default off in `test-helpers.php`.
- `Conversion_Handler` requires consent=true before reading the `_ad_clicks` cookie (ePrivacy Art. 5(3)). Both consent=false and consent=null abort without attribution.
