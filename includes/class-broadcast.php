<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * "Email attendees" messages, sent in the background.
 *
 * Sending hundreds of emails in one request runs into server time limits. Instead, a job
 * (recipient list + message) is stored in an option and worked off by Action Scheduler
 * when available (it ships with many plugins), otherwise by WP-Cron. Each run sends for at
 * most RUN_SECONDS and then queues the next run.
 *
 * Every recipient is removed from the job *before* their email is sent, so a run that dies
 * halfway never sends anyone the same message twice (at worst one email is lost).
 */
final class Broadcast {

	public const HOOK         = 'serv_send_batch';
	public const GROUP        = 'simple-event-rsvp';
	public const JOB_PREFIX   = 'serv_mail_job_';
	private const RUN_SECONDS = 20;

	public static function boot(): void {
		add_action( self::HOOK, [ self::class, 'run' ] );
	}

	/**
	 * Queue a message to all attendees of $event_id in $groups (one email per address).
	 * Returns the number of recipients (0 = nothing queued).
	 */
	public static function queue( int $event_id, array $groups, string $subject, string $message ): int {
		$ids  = [];
		$seen = [];
		foreach ( DB::for_event( $event_id ) as $a ) {
			$addr = strtolower( $a['email'] );
			if ( in_array( $a['status'], $groups, true ) && is_email( $a['email'] ) && ! isset( $seen[ $addr ] ) ) {
				$seen[ $addr ] = true;
				$ids[]         = $a['id'];
			}
		}
		if ( ! $ids ) {
			return 0;
		}

		$job = bin2hex( random_bytes( 8 ) );
		add_post_meta(
			$event_id,
			'_serv_mail_log',
			[
				'time'    => time(),
				'user'    => get_current_user_id(),
				'subject' => $subject,
				'groups'  => $groups,
				'sent'    => 0,
				'failed'  => 0,
				'total'   => count( $ids ),
				'job'     => $job,
				'done'    => false,
			]
		);
		add_option(
			self::JOB_PREFIX . $job,
			[
				'event_id'  => $event_id,
				'subject'   => $subject,
				'message'   => $message,
				'remaining' => $ids,
				'sent'      => 0,
				'failed'    => 0,
			],
			'',
			false
		);
		self::schedule( $job );
		return count( $ids );
	}

	/** Work off part of a job; queues the next run if recipients remain. */
	public static function run( string $job ): void {
		$job = preg_replace( '/[^a-f0-9]/', '', $job ) ?? '';
		if ( '' === $job || ! DB::try_lock( 'mail_' . $job ) ) {
			return; // Another run is busy with this job and will queue the next one itself.
		}
		$more = false;
		try {
			$key = self::JOB_PREFIX . $job;
			$j   = get_option( $key );
			if ( ! is_array( $j ) || ! isset( $j['remaining'] ) ) {
				return;
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( self::RUN_SECONDS + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- background batch that sends emails for up to RUN_SECONDS; some hosts disable the function.
			}
			$start = time();
			while ( $j['remaining'] && time() - $start < self::RUN_SECONDS ) {
				$id = (int) array_shift( $j['remaining'] );
				update_option( $key, $j, false ); // Record before sending: no duplicates if this run dies.
				$a = DB::get( $id );
				if ( $a && $a['event_id'] === (int) $j['event_id'] && is_email( $a['email'] ) ) {
					Mailer::broadcast( $a, (string) $j['subject'], (string) $j['message'] ) ? ++$j['sent'] : ++$j['failed'];
				}
				// Attendees deleted since the message was queued are skipped.
			}

			$more = (bool) $j['remaining'];
			self::update_log( $job, $j, ! $more );
			if ( $more ) {
				update_option( $key, $j, false );
			} else {
				delete_option( $key );
			}
		} finally {
			DB::release( 'mail_' . $job );
		}
		if ( $more ) {
			self::schedule( $job );
		}
	}

	/** Make sure an unfinished job has a run queued (e.g. after a server restart). */
	public static function ensure_running( string $job ): void {
		if ( false === get_option( self::JOB_PREFIX . $job ) ) {
			return;
		}
		$queued = function_exists( 'as_has_scheduled_action' )
			? as_has_scheduled_action( self::HOOK, [ $job ], self::GROUP )
			: false !== wp_next_scheduled( self::HOOK, [ $job ] );
		if ( ! $queued ) {
			self::schedule( $job );
		}
	}

	private static function schedule( string $job ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, [ $job ], self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK, [ $job ] );
		if ( ! wp_doing_cron() ) {
			spawn_cron();
		}
	}

	/** Update this job's entry in the event's message log (found by its job id). */
	private static function update_log( string $job, array $j, bool $done ): void {
		$event_id = (int) $j['event_id'];
		foreach ( (array) get_post_meta( $event_id, '_serv_mail_log', false ) as $old ) {
			if ( is_array( $old ) && ( $old['job'] ?? '' ) === $job ) {
				$new = array_merge(
					$old,
					[
						'sent'   => (int) $j['sent'],
						'failed' => (int) $j['failed'],
						'done'   => $done,
					]
				);
				update_post_meta( $event_id, '_serv_mail_log', $new, $old );
				return;
			}
		}
	}
}
