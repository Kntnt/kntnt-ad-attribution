<?php
/**
 * Queue processor for dispatching conversion reports.
 *
 * Dequeues jobs from the async queue and dispatches them to the appropriate
 * registered reporter's process callback. Handles success/failure tracking,
 * smart retry scheduling, and single-job processing for admin actions.
 *
 * @package Kntnt\Ad_Attribution
 * @since   1.2.0
 */

declare( strict_types = 1 );

namespace Kntnt\Ad_Attribution;

/**
 * Processes queued conversion report jobs via registered reporters.
 *
 * @since 1.2.0
 */
final class Queue_Processor {

	/**
	 * Cron hook of the single event that processes the queue.
	 *
	 * @var string
	 * @since 1.11.1
	 */
	public const PROCESS_HOOK = 'kntnt_ad_attr_process_queue';

	/**
	 * Cron hook of the hourly event that finds jobs no run is due for.
	 *
	 * @var string
	 * @since 1.11.1
	 */
	public const RECOVERY_HOOK = 'kntnt_ad_attr_recover_queue';

	/**
	 * Queue instance for dequeuing and updating job status.
	 *
	 * @var Queue
	 * @since 1.2.0
	 */
	private readonly Queue $queue;

	/**
	 * Logger instance for diagnostic output.
	 *
	 * @var Logger|null
	 * @since 1.8.0
	 */
	private readonly ?Logger $logger;

	/**
	 * Initializes the processor with its dependencies.
	 *
	 * @param Queue       $queue  The job queue.
	 * @param Logger|null $logger Optional diagnostic logger.
	 *
	 * @since 1.2.0
	 */
	public function __construct( Queue $queue, ?Logger $logger = null ) {
		$this->queue  = $queue;
		$this->logger = $logger;
	}

	/**
	 * Processes pending queue jobs by dispatching to registered reporters.
	 *
	 * Fetches the list of reporters via the kntnt_ad_attr_conversion_reporters
	 * filter, dequeues pending jobs, and for each job calls the matching
	 * reporter's process callback. Jobs are marked as complete on success
	 * or failed on error/exception.
	 *
	 * After processing, schedules follow-up processing based on retry timing.
	 *
	 * @return void
	 * @since 1.2.0
	 */
	public function process(): void {

		/** @var array<string, array> $reporters Registered conversion reporters. */
		$reporters = apply_filters( 'kntnt_ad_attr_conversion_reporters', [] );

		if ( empty( $reporters ) ) {
			return;
		}

		$items = $this->queue->dequeue();

		foreach ( $items as $item ) {

			$reporter = $reporters[ $item->reporter ] ?? null;

			if ( ! $reporter || ! is_callable( $reporter['process'] ?? null ) ) {
				$this->queue->fail( $item->id, "Unknown or invalid reporter: {$item->reporter}" );
				continue;
			}

			try {
				$result = ( $reporter['process'] )( $item->payload );

				if ( $result === true ) {
					$this->queue->complete( $item->id );
				} else {
					$this->queue->fail( $item->id, 'Reporter returned false.' );
				}
			} catch ( \Throwable $e ) {
				$this->queue->fail( $item->id, $e->getMessage() );
				$this->logger?->error( 'CORE', "Queue job {$item->id} threw: {$e->getMessage()}" );
			}
		}

		// Smart scheduling: check if pending jobs exist and when they're ready.
		$status = $this->queue->get_status();
		if ( $status['pending'] > 0 ) {
			$next_retry = $this->queue->get_next_retry_time();

			if ( $next_retry !== null && $next_retry > time() ) {

				// No pending job is ready yet — schedule when the first one is.
				$this->schedule_at( $next_retry );
			} else {

				// Some jobs are immediately ready — schedule now.
				$this->schedule();
			}
		}
	}

	/**
	 * Processes ready jobs that no queue run is due for.
	 *
	 * Every run of the queue depends on one single cron event, and runs are
	 * chained: each one schedules the next. If an event is lost, or fires
	 * while no reporter is registered, ready jobs would wait until the next
	 * conversion. This hourly run picks them up.
	 *
	 * It processes the queue itself instead of scheduling an event, since a
	 * new event could be lost the same way.
	 *
	 * @return void
	 * @since 1.11.1
	 */
	public function recover(): void {

		// Without reporters nothing can be processed. Stay silent, or a
		// deactivated add-on would cause a warning every hour.
		if ( empty( apply_filters( 'kntnt_ad_attr_conversion_reporters', [] ) ) ) {
			return;
		}

		// An event that is due will process the jobs in this or the next cron
		// run. One further ahead does not help jobs that are ready now.
		$next_run = wp_next_scheduled( self::PROCESS_HOOK );
		if ( $next_run !== false && $next_run <= time() ) {
			return;
		}

		$ready = $this->queue->count_ready();
		if ( $ready === 0 ) {
			return;
		}

		$this->logger?->warning( 'CORE', sprintf( 'Queue recovery: %d job(s) were ready but no queue run was due. Processing the queue now.', $ready ) );
		$this->process();
	}

	/**
	 * Schedules the hourly recovery run unless it is already scheduled.
	 *
	 * Hooked to `init` rather than done on activation, so that sites updated
	 * from an earlier version get the event, and because it lives in the same
	 * `cron` option as the event it backs up and can be lost the same way.
	 *
	 * @return void
	 * @since 1.11.1
	 */
	public function ensure_recovery_scheduled(): void {
		if ( ! wp_next_scheduled( self::RECOVERY_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::RECOVERY_HOOK );
		}
	}

	/**
	 * Processes a single job by ID, with different behavior for pending vs failed jobs.
	 *
	 * Pending jobs: on failure, normal retry via Queue::fail().
	 * Failed jobs: one-shot attempt. Success → done. Failure → stays failed, no retry.
	 *
	 * @param int  $job_id        Job ID to process.
	 * @param bool $is_failed_job Whether this is a re-run of a failed job.
	 *
	 * @return bool True if the job was processed successfully.
	 * @since 1.8.0
	 */
	public function process_single( int $job_id, bool $is_failed_job = false ): bool {
		global $wpdb;

		$table = Table::Queue->prefixed();

		// Fetch the job directly.
		$job = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, reporter, payload, status FROM {$table} WHERE id = %d",
			$job_id,
		) );

		if ( ! $job ) {
			return false;
		}

		// Mark as processing and record the attempt timestamp.
		$wpdb->update(
			$table,
			[
				'status'          => Job_Status::Processing->value,
				'last_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $job_id ],
			[ '%s', '%s' ],
			[ '%d' ],
		);

		/** @var array<string, array> $reporters Registered conversion reporters. */
		$reporters = apply_filters( 'kntnt_ad_attr_conversion_reporters', [] );
		$reporter  = $reporters[ $job->reporter ] ?? null;

		if ( ! $reporter || ! is_callable( $reporter['process'] ?? null ) ) {
			$this->queue->fail( $job_id, "Unknown or invalid reporter: {$job->reporter}" );
			return false;
		}

		$payload = json_decode( $job->payload, true );

		try {
			$result = ( $reporter['process'] )( $payload );

			if ( $result === true ) {
				$this->queue->complete( $job_id );
				return true;
			}

			// Failure handling depends on job type.
			if ( $is_failed_job ) {

				// One-shot: update error, keep failed status, no retry.
				$wpdb->update(
					$table,
					[
						'status'        => Job_Status::Failed->value,
						'error_message' => 'Reporter returned false.',
					],
					[ 'id' => $job_id ],
					[ '%s', '%s' ],
					[ '%d' ],
				);
			} else {
				$this->queue->fail( $job_id, 'Reporter returned false.' );
			}

			return false;

		} catch ( \Throwable $e ) {

			if ( $is_failed_job ) {
				$wpdb->update(
					$table,
					[
						'status'        => Job_Status::Failed->value,
						'error_message' => $e->getMessage(),
					],
					[ 'id' => $job_id ],
					[ '%s', '%s' ],
					[ '%d' ],
				);
			} else {
				$this->queue->fail( $job_id, $e->getMessage() );
			}

			$this->logger?->error( 'CORE', "Queue job {$job_id} threw: {$e->getMessage()}" );
			return false;
		}
	}

	/**
	 * Schedules a single cron event to process the queue immediately.
	 *
	 * @return void
	 * @since 1.2.0
	 */
	public function schedule(): void {
		$this->schedule_at( time() );
	}

	/**
	 * Schedules a single cron event at a specific time.
	 *
	 * Keeps a run that is already scheduled at or before that time. A later one
	 * is replaced, or jobs that are ready sooner would wait for it. The run
	 * itself then schedules the next one for the jobs that remain.
	 *
	 * Logs a warning if WordPress refuses the event. The recovery run then
	 * picks up the jobs.
	 *
	 * @param int $timestamp Unix timestamp for when to run.
	 *
	 * @return void
	 * @since 1.8.0
	 * @since 1.11.1 Replaces a later run and logs a refused event.
	 */
	private function schedule_at( int $timestamp ): void {
		$next_run = wp_next_scheduled( self::PROCESS_HOOK );

		if ( $next_run !== false && $next_run <= $timestamp ) {
			return;
		}

		if ( $next_run !== false ) {
			wp_unschedule_event( $next_run, self::PROCESS_HOOK );
		}

		$result = wp_schedule_single_event( $timestamp, self::PROCESS_HOOK, [], true );

		if ( is_wp_error( $result ) ) {
			$this->logger?->warning( 'CORE', "Queue run could not be scheduled: {$result->get_error_message()}" );
		}
	}

}
