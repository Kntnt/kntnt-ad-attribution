<?php
/**
 * Async job queue for conversion reporting.
 *
 * Provides CRUD operations for the kntnt_ad_attr_queue table, which stores
 * jobs enqueued by registered conversion reporters. Jobs transition through
 * pending → processing → done | failed. Supports round-based retry with
 * per-job parameters and configurable delays.
 *
 * @package Kntnt\Ad_Attribution
 * @since   1.2.0
 */

declare( strict_types = 1 );

namespace Kntnt\Ad_Attribution;

/**
 * Manages the kntnt_ad_attr_queue table.
 *
 * @since 1.2.0
 */
final class Queue {

	/**
	 * SQL condition for a job that is ready to be processed: pending, with
	 * neither retry_after nor not_before in the future.
	 *
	 * @var string
	 * @since 1.11.1
	 */
	private const READY_CONDITION = "status = 'pending'
			   AND (retry_after IS NULL OR retry_after <= UTC_TIMESTAMP())
			   AND (not_before IS NULL OR not_before <= UTC_TIMESTAMP())";

	/**
	 * Settings instance for retry defaults.
	 *
	 * @var Settings
	 * @since 1.8.0
	 */
	private readonly Settings $settings;

	/**
	 * Initializes the queue with a Settings dependency.
	 *
	 * @param Settings $settings Plugin settings for retry defaults.
	 *
	 * @since 1.8.0
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Enqueues a new job for a given reporter.
	 *
	 * @param string      $reporter       Reporter identifier.
	 * @param array       $payload        Data to be processed (will be JSON-encoded).
	 * @param string      $label          Human-readable description of the job.
	 * @param array       $retry_params   Per-job retry overrides (attempts_per_round, retry_delay, max_rounds, round_delay).
	 * @param int|null    $not_before     Unix timestamp before which the job should not be processed, or null for immediate.
	 * @param string|null $conversion_ref Reference of the conversion the job reports (see Conversion_Handler), or null for a job not created by a conversion.
	 *
	 * @return void
	 * @since 1.2.0
	 * @since 1.10.0 Accepts the conversion reference.
	 */
	public function enqueue( string $reporter, array $payload, string $label = '', array $retry_params = [], ?int $not_before = null, ?string $conversion_ref = null ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();

		// Merge per-job retry params with global defaults.
		$defaults = [
			'attempts_per_round' => (int) $this->settings->get( 'attempts_per_round' ),
			'retry_delay'        => (int) $this->settings->get( 'retry_delay' ),
			'max_rounds'         => (int) $this->settings->get( 'max_rounds' ),
			'round_delay'        => (int) $this->settings->get( 'round_delay' ),
		];
		$retry = array_merge( $defaults, array_intersect_key( $retry_params, $defaults ) );

		$wpdb->insert( $table, [
			'reporter'           => $reporter,
			'payload'            => wp_json_encode( $payload ),
			'status'             => Job_Status::Pending->value,
			'attempts'           => 0,
			'created_at'         => gmdate( 'Y-m-d H:i:s' ),
			'label'              => $label !== '' ? $label : null,
			'not_before'         => $not_before !== null ? gmdate( 'Y-m-d H:i:s', $not_before ) : null,
			'attempts_per_round' => $retry['attempts_per_round'],
			'retry_delay'        => $retry['retry_delay'],
			'max_rounds'         => $retry['max_rounds'],
			'round_delay'        => $retry['round_delay'],
			'conversion_ref'     => $conversion_ref,
		], [ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' ] );
	}

	/**
	 * Dequeues pending jobs for processing.
	 *
	 * Selects pending jobs that are ready (retry_after and not_before have
	 * passed or are NULL), then atomically updates their status to 'processing'.
	 *
	 * @param int $limit Maximum number of jobs to dequeue.
	 *
	 * @return array Array of objects with id, reporter, payload (decoded), not_before, and retry params.
	 * @since 1.2.0
	 */
	public function dequeue( int $limit = 10 ): array {
		global $wpdb;

		$table = Table::Queue->prefixed();
		$ready = self::READY_CONDITION;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, reporter, payload, attempts, not_before, attempts_per_round, retry_delay, max_rounds, round_delay
			 FROM {$table}
			 WHERE {$ready}
			 ORDER BY retry_after ASC, created_at ASC
			 LIMIT %d",
			$limit,
		) );

		if ( empty( $rows ) ) {
			return [];
		}

		$ids          = array_map( fn( object $row ) => (int) $row->id, $rows );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// Mark as processing and record the attempt timestamp.
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$table}
			 SET status = 'processing', last_attempt_at = UTC_TIMESTAMP()
			 WHERE id IN ({$placeholders})",
			...$ids,
		) );

		// Decode JSON payloads and cast types for the caller.
		foreach ( $rows as $row ) {
			$row->id                 = (int) $row->id;
			$row->payload            = json_decode( $row->payload, true );
			$row->attempts           = (int) $row->attempts;
			$row->attempts_per_round = $row->attempts_per_round !== null ? (int) $row->attempts_per_round : null;
			$row->retry_delay        = $row->retry_delay !== null ? (int) $row->retry_delay : null;
			$row->max_rounds         = $row->max_rounds !== null ? (int) $row->max_rounds : null;
			$row->round_delay        = $row->round_delay !== null ? (int) $row->round_delay : null;
		}

		return $rows;
	}

	/**
	 * Counts the jobs that are ready to be processed now.
	 *
	 * @return int Number of jobs dequeue() would return without its limit.
	 * @since 1.11.1
	 */
	public function count_ready(): int {
		global $wpdb;

		$table = Table::Queue->prefixed();
		$ready = self::READY_CONDITION;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$ready}" );
	}

	/**
	 * Marks a job as successfully completed.
	 *
	 * @param int $id Job ID.
	 *
	 * @return void
	 * @since 1.2.0
	 */
	public function complete( int $id ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();

		$now = gmdate( 'Y-m-d H:i:s' );

		$wpdb->query( $wpdb->prepare(
			"UPDATE {$table}
			 SET status = 'done', processed_at = %s, last_attempt_at = %s, attempts = attempts + 1
			 WHERE id = %d",
			$now,
			$now,
			$id,
		) );
	}

	/**
	 * Records a job failure and handles round-based retry logic.
	 *
	 * Increments the attempt counter. Uses per-job retry parameters when
	 * available, falling back to global Settings defaults for pre-migration
	 * jobs that have NULL columns.
	 *
	 * @param int    $id      Job ID.
	 * @param string $message Error message describing the failure.
	 *
	 * @return void
	 * @since 1.2.0
	 */
	public function fail( int $id, string $message ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();

		// Fetch current job state including per-job retry parameters.
		$job = $wpdb->get_row( $wpdb->prepare(
			"SELECT attempts, attempts_per_round, retry_delay, max_rounds, round_delay
			 FROM {$table} WHERE id = %d",
			$id,
		) );

		if ( ! $job ) {
			return;
		}

		$k = (int) $job->attempts + 1;

		// Resolve per-job parameters with fallback to Settings defaults.
		$attempts_per_round = $job->attempts_per_round !== null ? (int) $job->attempts_per_round : (int) $this->settings->get( 'attempts_per_round' );
		$retry_delay        = $job->retry_delay !== null ? (int) $job->retry_delay : (int) $this->settings->get( 'retry_delay' );
		$max_rounds         = $job->max_rounds !== null ? (int) $job->max_rounds : (int) $this->settings->get( 'max_rounds' );
		$round_delay        = $job->round_delay !== null ? (int) $job->round_delay : (int) $this->settings->get( 'round_delay' );

		// Calculate max total attempts across all rounds.
		$max_total = $attempts_per_round * $max_rounds;

		$now = gmdate( 'Y-m-d H:i:s' );

		if ( $k >= $max_total ) {

			// Permanently failed.
			$wpdb->update(
				$table,
				[
					'attempts'        => $k,
					'status'          => Job_Status::Failed->value,
					'error_message'   => $message,
					'processed_at'    => $now,
					'last_attempt_at' => $now,
					'retry_after'     => null,
				],
				[ 'id' => $id ],
				[ '%d', '%s', '%s', '%s', '%s', null ],
				[ '%d' ],
			);
		} elseif ( $attempts_per_round > 0 && $k % $attempts_per_round === 0 ) {

			// End of a round — apply round delay.
			$retry_at = gmdate( 'Y-m-d H:i:s', time() + $round_delay );
			$wpdb->update(
				$table,
				[
					'attempts'        => $k,
					'status'          => Job_Status::Pending->value,
					'error_message'   => $message,
					'retry_after'     => $retry_at,
					'last_attempt_at' => $now,
				],
				[ 'id' => $id ],
				[ '%d', '%s', '%s', '%s', '%s' ],
				[ '%d' ],
			);
		} else {

			// Within a round — apply retry delay.
			$retry_at = gmdate( 'Y-m-d H:i:s', time() + $retry_delay );
			$wpdb->update(
				$table,
				[
					'attempts'        => $k,
					'status'          => Job_Status::Pending->value,
					'error_message'   => $message,
					'retry_after'     => $retry_at,
					'last_attempt_at' => $now,
				],
				[ 'id' => $id ],
				[ '%d', '%s', '%s', '%s', '%s' ],
				[ '%d' ],
			);
		}
	}

	/**
	 * Permanently deletes a job from the queue.
	 *
	 * @param int $id Job ID.
	 *
	 * @return void
	 * @since 1.8.0
	 */
	public function delete( int $id ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();
		$wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Deletes the unfinished report jobs of the given conversions.
	 *
	 * Pending and failed jobs have not reached the platform, so they go.
	 * A processing job may be talking to the platform right now and is left
	 * alone, but counted so the caller can say so. Done jobs have already
	 * been sent and stay. Jobs without a conversion reference are never
	 * matched.
	 *
	 * @param string[] $conversion_refs References of the conversions (see Conversion_Handler).
	 *
	 * @return array{deleted: int, processing: int} Jobs deleted, and jobs left alone because they are processing.
	 * @since 1.10.0
	 */
	public function delete_unfinished_for_conversions( array $conversion_refs ): array {
		global $wpdb;

		if ( $conversion_refs === [] ) {
			return [ 'deleted' => 0, 'processing' => 0 ];
		}

		$table        = Table::Queue->prefixed();
		$placeholders = implode( ',', array_fill( 0, count( $conversion_refs ), '%s' ) );

		// Delete first, then count: a job dequeued in between is counted as
		// processing rather than reported as deleted.
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE conversion_ref IN ({$placeholders}) AND status IN (%s, %s)",
			...[ ...$conversion_refs, Job_Status::Pending->value, Job_Status::Failed->value ],
		) );

		$processing = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE conversion_ref IN ({$placeholders}) AND status = %s",
			...[ ...$conversion_refs, Job_Status::Processing->value ],
		) );

		return [
			'deleted'    => (int) $deleted,
			'processing' => (int) $processing,
		];
	}

	/**
	 * Counts the report jobs of the given conversions per status.
	 *
	 * @param string[] $conversion_refs References of the conversions (see Conversion_Handler).
	 *
	 * @return array<string, array<string, int>> Conversion reference => status => number of jobs. Conversions without jobs are absent.
	 * @since 1.10.0
	 */
	public function count_jobs_for_conversions( array $conversion_refs ): array {
		global $wpdb;

		if ( $conversion_refs === [] ) {
			return [];
		}

		$table        = Table::Queue->prefixed();
		$placeholders = implode( ',', array_fill( 0, count( $conversion_refs ), '%s' ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversion_ref, status, COUNT(*) AS job_count
			 FROM {$table}
			 WHERE conversion_ref IN ({$placeholders})
			 GROUP BY conversion_ref, status",
			...$conversion_refs,
		) );

		$counts = [];
		foreach ( $rows ?: [] as $row ) {
			$counts[ $row->conversion_ref ][ $row->status ] = (int) $row->job_count;
		}

		return $counts;
	}

	/**
	 * Clears the retry_after timestamp for a job, making it immediately eligible.
	 *
	 * @param int $id Job ID.
	 *
	 * @return void
	 * @since 1.8.0
	 */
	public function reset_retry( int $id ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();
		$wpdb->update(
			$table,
			[ 'retry_after' => null ],
			[ 'id' => $id ],
		);
	}

	/**
	 * Returns the time when the first pending job is ready to be processed.
	 *
	 * A job is ready when both its retry_after and its not_before have passed,
	 * so the later of the two counts. Jobs that are ready already are included,
	 * which puts the result in the past if there are any.
	 *
	 * @return int|null Unix timestamp, in the past if a job is ready now, or null if no job is pending.
	 * @since 1.8.0
	 * @since 1.11.1 Uses the later of retry_after and not_before, and includes jobs that are ready already.
	 */
	public function get_next_retry_time(): ?int {
		global $wpdb;

		$table = Table::Queue->prefixed();

		// GREATEST() is NULL if any argument is, so a missing time falls back
		// to created_at, which never delays the job.
		$result = $wpdb->get_var(
			"SELECT MIN(GREATEST(
			    COALESCE(retry_after, created_at),
			    COALESCE(not_before, created_at)
			 ))
			 FROM {$table}
			 WHERE status = 'pending'",
		);

		if ( $result === null ) {
			return null;
		}

		return strtotime( $result . ' UTC' ) ?: null;
	}

	/**
	 * Returns all active and recently completed jobs for the admin queue table.
	 *
	 * @return array Array of row objects.
	 * @since 1.8.0
	 */
	public function get_active_jobs(): array {
		global $wpdb;

		$table = Table::Queue->prefixed();

		return $wpdb->get_results(
			"SELECT id, reporter, status, attempts, created_at, processed_at, retry_after,
			        last_attempt_at, not_before, error_message, label
			 FROM {$table}
			 WHERE status IN ('pending', 'failed', 'processing', 'done')
			 ORDER BY
			   CASE status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 WHEN 'failed' THEN 2 WHEN 'done' THEN 3 END,
			   created_at DESC",
		);
	}

	/**
	 * Cleans up old completed and failed jobs.
	 *
	 * @param int $done_days   Delete 'done' jobs older than this many days.
	 * @param int $failed_days Delete 'failed' jobs older than this many days.
	 *
	 * @return void
	 * @since 1.2.0
	 */
	public function cleanup( int $done_days = 30, int $failed_days = 90 ): void {
		global $wpdb;

		$table = Table::Queue->prefixed();

		$done_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $done_days * DAY_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE status = 'done' AND processed_at < %s",
			$done_cutoff,
		) );

		$failed_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $failed_days * DAY_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE status = 'failed' AND processed_at < %s",
			$failed_cutoff,
		) );
	}

	/**
	 * Returns queue status counts and the last error message.
	 *
	 * @return array{pending: int, processing: int, done: int, failed: int, last_error: ?string}
	 * @since 1.2.0
	 */
	public function get_status(): array {
		global $wpdb;

		$table = Table::Queue->prefixed();

		$counts = $wpdb->get_results(
			"SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status",
		);

		$status = [
			'pending'    => 0,
			'processing' => 0,
			'done'       => 0,
			'failed'     => 0,
			'last_error' => null,
		];

		foreach ( $counts as $row ) {
			if ( isset( $status[ $row->status ] ) ) {
				$status[ $row->status ] = (int) $row->cnt;
			}
		}

		// Fetch the most recent error message from failed jobs.
		$status['last_error'] = $wpdb->get_var(
			"SELECT error_message FROM {$table}
			 WHERE status = 'failed' AND error_message IS NOT NULL
			 ORDER BY processed_at DESC LIMIT 1",
		);

		return $status;
	}

}
