#!/usr/bin/env bash
# Integration test: Queue scheduling.
#
# Verifies when the next queue run is scheduled: at the time a waiting retry is
# ready and not before, at once while ready jobs remain, and earlier than a run
# already scheduled if a job is ready before it.

set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/helpers/assertions.sh"
source "$SCRIPT_DIR/helpers/fixtures.sh"

echo "=== Test: Queue Scheduling ==="

QUEUE_TABLE="wp_kntnt_ad_attr_queue"
PROCESS_HOOK="kntnt_ad_attr_process_queue"

# Print a UTC datetime the given number of hours from now.
utc_hours_from_now() {
    python3 -c 'import datetime, sys; print((datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=int(sys.argv[1]))).strftime("%Y-%m-%d %H:%M:%S"))' "$1"
}

# Convert a UTC datetime to a Unix timestamp.
to_timestamp() {
    python3 -c 'import datetime, sys; print(int(datetime.datetime.strptime(sys.argv[1], "%Y-%m-%d %H:%M:%S").replace(tzinfo=datetime.timezone.utc).timestamp()))' "$1"
}

# Insert a pending job for the probe reporter. The datetimes are SQL literals.
insert_job() {
    local label="$1" not_before="$2" retry_after="$3"
    execute_sql "INSERT INTO ${QUEUE_TABLE} (reporter, payload, status, attempts, created_at, label, not_before, retry_after) VALUES ('probe', '{}', 'pending', 0, '${PAST}', '${label}', ${not_before}, ${retry_after})" > /dev/null
}

count_jobs() {
    query_db "SELECT COUNT(*) AS cnt FROM ${QUEUE_TABLE} WHERE label LIKE 'scheduling-%' AND status = '$1'" | jq -r '.cnt'
}

# Print the timestamps of the scheduled queue runs, one per line.
scheduled_runs() {
    get_option "cron" | jq -r --arg hook "$PROCESS_HOOK" '.value | objects | to_entries[] | select(.value | objects | has($hook)) | .key'
}

# Print "now" if the only scheduled queue run is due, else its timestamps.
next_run() {
    local runs
    runs="$(scheduled_runs)"
    if [[ "$runs" =~ ^[0-9]+$ ]] && (( runs <= $(date +%s) )); then
        echo "now"
    else
        echo "$runs"
    fi
}

# Forget all scheduled events and all jobs of this suite.
reset_queue() {
    execute_sql "DELETE FROM ${QUEUE_TABLE} WHERE label LIKE 'scheduling-%'" > /dev/null
    execute_sql "DELETE FROM wp_options WHERE option_name = 'cron'" > /dev/null
}

# --- Setup ---

PAST=$(utc_hours_from_now -2)
SOON=$(utc_hours_from_now 2)
LATER=$(utc_hours_from_now 6)

set_probe_reporter on

# Hold WordPress's cron lock, so that no background run processes the queue
# between two steps. The lock may lie at most ten minutes ahead.
set_option "_transient_doing_cron" "$(( $(date +%s) + 300 ))"

# --- A retry whose not_before has passed waits for its retry_after ---

reset_queue
insert_job "scheduling-retry" "'${PAST}'" "'${LATER}'"
do_action "$PROCESS_HOOK"

assert_equals "$(to_timestamp "$LATER")" "$(next_run)" "Next run is when the retry is ready"

# --- The job that is ready first decides ---

insert_job "scheduling-deferred" "'${SOON}'" "NULL"
do_action "$PROCESS_HOOK"

assert_equals "$(to_timestamp "$SOON")" "$(next_run)" "An earlier job moves the scheduled run forward"

# --- More ready jobs than one run takes ---

reset_queue
insert_job "scheduling-retry" "'${PAST}'" "'${LATER}'"
for i in $(seq 1 11); do
    insert_job "scheduling-ready-${i}" "'${PAST}'" "NULL"
done
do_action "$PROCESS_HOOK"

assert_equals "10" "$(count_jobs "done")" "One run processes ten jobs"
assert_equals "now" "$(next_run)" "Next run is due at once while ready jobs remain"

do_action "$PROCESS_HOOK"

assert_equals "11" "$(count_jobs "done")" "The next run processes the rest"
assert_equals "1" "$(count_jobs "pending")" "The waiting retry is left alone"

# --- Cleanup ---

reset_queue
delete_transient "doing_cron"
reset_probes

print_summary
