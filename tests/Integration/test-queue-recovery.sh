#!/usr/bin/env bash
# Integration test: Queue recovery.
#
# Verifies that a ready job is processed by the hourly recovery run when the
# single event that should have processed it is lost, that jobs whose time has
# not come are left alone, and that the recovery event itself is recreated.

set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/helpers/assertions.sh"
source "$SCRIPT_DIR/helpers/fixtures.sh"

echo "=== Test: Queue Recovery ==="

QUEUE_TABLE="wp_kntnt_ad_attr_queue"

# Print a UTC datetime the given number of hours from now.
utc_hours_from_now() {
    python3 -c 'import datetime, sys; print((datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=int(sys.argv[1]))).strftime("%Y-%m-%d %H:%M:%S"))' "$1"
}

# Insert a pending job for the probe reporter. The datetimes are SQL literals.
insert_job() {
    local label="$1" not_before="$2" retry_after="$3"
    execute_sql "INSERT INTO ${QUEUE_TABLE} (reporter, payload, status, attempts, created_at, label, not_before, retry_after) VALUES ('probe', '{}', 'pending', 0, '${PAST}', '${label}', ${not_before}, ${retry_after})" > /dev/null
}

job_status() {
    query_db "SELECT status FROM ${QUEUE_TABLE} WHERE label = '$1'" | jq -r '.status'
}

# Count the scheduled events of a hook in the cron option.
count_events() {
    get_option "cron" | jq --arg hook "$1" '[.value | objects | .[] | objects | select(has($hook))] | length'
}

# --- Setup ---

PAST=$(utc_hours_from_now -2)
FUTURE=$(utc_hours_from_now 2)

set_probe_reporter on
set_logging on
clear_log

insert_job "recovery-ready" "'${PAST}'" "NULL"
insert_job "recovery-retry-ready" "'${PAST}'" "'${PAST}'"
insert_job "recovery-not-before" "'${FUTURE}'" "NULL"
insert_job "recovery-retry-after" "'${PAST}'" "'${FUTURE}'"

# --- Lose every event, the recovery event included ---

execute_sql "DELETE FROM wp_options WHERE option_name = 'cron'" > /dev/null

assert_equals "0" "$(count_events "kntnt_ad_attr_process_queue")" "No queue run is scheduled"
assert_equals "1" "$(count_events "kntnt_ad_attr_recover_queue")" "The lost recovery event is recreated"

# --- The recovery run processes ready jobs only ---

do_action "kntnt_ad_attr_recover_queue"

assert_equals "done" "$(job_status "recovery-ready")" "Ready job without a scheduled run is processed"
assert_equals "done" "$(job_status "recovery-retry-ready")" "Ready retry without a scheduled run is processed"
assert_equals "pending" "$(job_status "recovery-not-before")" "Job with a future not_before is left alone"
assert_equals "pending" "$(job_status "recovery-retry-after")" "Job with a future retry_after is left alone"
assert_contains "$(get_log)" "[CORE][WARNING] Queue recovery: 2 job(s) were ready" "Recovery is logged"

# --- Nothing ready: nothing processed, nothing logged ---

clear_log
do_action "kntnt_ad_attr_recover_queue"

assert_not_contains "$(get_log)" "Queue recovery" "A recovery run without ready jobs logs nothing"

# --- Cleanup ---

execute_sql "DELETE FROM ${QUEUE_TABLE} WHERE label LIKE 'recovery-%'" > /dev/null
clear_log
set_logging off
reset_probes

print_summary
