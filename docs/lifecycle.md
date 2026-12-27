# Lifecycle

## Activation

- Add capability `kntnt_ad_attr` to the Administrator and Editor roles.
- Run migration (creates the table if it does not exist).
- Register rewrite rules and flush.
- Schedule the daily cron job. (The hourly queue recovery job is scheduled on `init`, see [Hourly Queue Recovery](#hourly-queue-recovery).)
- Create log directory (`wp-content/uploads/kntnt-ad-attribution/`) with `.htaccess` protection.

## Deactivation

Transient resources are unregistered. Persistent data is preserved.

**Removed:**

- WP-Cron jobs: `kntnt_ad_attr_daily_cleanup`, `kntnt_ad_attr_process_queue` and `kntnt_ad_attr_recover_queue`
- Rewrite rules (`flush_rewrite_rules`)
- Transients

**Preserved:**

- Capability (`kntnt_ad_attr`)
- Custom tables (`kntnt_ad_attr_clicks`, `kntnt_ad_attr_conversions`, `kntnt_ad_attr_click_ids`, `kntnt_ad_attr_queue`)
- CPT posts (`kntnt_ad_attr_url`) and meta
- Options (`kntnt_ad_attr_version`, `kntnt_ad_attr_settings`)

## Uninstallation

Complete removal of all data:

- Remove capability `kntnt_ad_attr` from all roles.
- Drop tables: `kntnt_ad_attr_conversions`, `kntnt_ad_attr_clicks`, `kntnt_ad_attr_click_ids`, `kntnt_ad_attr_queue`.
- Delete all posts with post type `kntnt_ad_attr_url` and associated meta.
- Delete options: `kntnt_ad_attr_version`, `kntnt_ad_attr_settings`.
- Delete any transients.
- Clear cron hooks: `kntnt_ad_attr_daily_cleanup`, `kntnt_ad_attr_process_queue`, `kntnt_ad_attr_recover_queue`.
- Remove log directory (`wp-content/uploads/kntnt-ad-attribution/`).

## Migration

The plugin uses a Migrator class that compares the stored version in `wp_options` with the current plugin version at `plugins_loaded`. If they differ, migration files are executed in order.

Migration files are located in the `migrations/` directory, named after the version they migrate TO:

```
migrations/
├── 1.0.0.php    ← no-op (originally created stats table, superseded by 1.5.0)
├── 1.2.0.php    ← click ID and queue tables
├── 1.5.0.php    ← clicks + conversions tables, drops stats
├── 1.8.0.php    ← per-job retry columns and index on queue table
├── 1.9.0.php    ← deferred processing (not_before, last_attempt_at) columns
└── 1.10.0.php   ← click-ID table keyed by click row (replaces the per-hash table), clicks.is_test test flag, conversion_ref on conversions and queue
```

Each file returns a callable:

```php
return function( \wpdb $wpdb ): void {
    // migration logic
};
```

Schema changes go in a migration named for the next unreleased version, and the plugin header is raised to that version so that the Migrator runs it. If that file already exists, extend it instead of adding another. The Migrator records only the version reached, not which files or sections completed, so the whole file runs again whenever the stored version is set back below it: every section must be safe to run twice (guard each change on the current schema, e.g. check whether a column exists before adding it).

## Daily Cron Job

Hook: `kntnt_ad_attr_daily_cleanup`. Performs:

1. Deletes click records older than the retention period (default 365 days, filterable via `kntnt_ad_attr_click_retention_days`) and their linked conversions.
2. Deletes orphaned conversion records whose click no longer exists (cascade cleanup).
3. Deletes click records whose hash has no published tracking URL post, and their linked conversions.
4. Checks if tracking URLs point to pages that no longer exist. If so: changes post status to `draft` and stores an admin notice.
5. Deletes the click IDs whose click row no longer exists (`Click_ID_Store::delete_orphans()`). Click IDs live exactly as long as their click row, so this removes the IDs of every click deleted in steps 1 and 3, and any left by another path. There is no age-based click ID cleanup. Permanently deleting a tracking URL in the admin deletes its click IDs together with its clicks.
6. Cleans up queue jobs: `done` older than 30 days, `failed` older than 90 days from `kntnt_ad_attr_queue`.

Diagnostic output is written to the shared log file via `Logger`.

## Hourly Queue Recovery

Hook: `kntnt_ad_attr_recover_queue`. Processes report jobs that are ready when no queue run is due, and logs a warning when it does (see [Queue Recovery](conversion-handling.md#queue-recovery)).

The event is not scheduled on activation but on `init`, by `Queue_Processor::ensure_recovery_scheduled()`, whenever it is missing. Sites updated from an earlier version get it without reactivation, and it is recreated if it is lost.

## Warning on Target Page Deletion

When a page is moved to the trash, the plugin checks if tracking URLs point to it. If so: an admin notice warns the user.
