<?php
/**
 * "Email attendees" background queue (Broadcast).
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/fake-db.php';
require __DIR__ . '/../../includes/class-broadcast.php';

$GLOBALS['__cron']     = [];
$GLOBALS['__mails']    = [];

final class Mailer {
	public static function broadcast( array $a, string $subject, string $message ): bool {
		$GLOBALS['__mails'][] = $a['email'];
		// What the stored job looked like at the moment this email went out.
		foreach ( $GLOBALS['__options'] as $key => $job ) {
			if ( str_starts_with( $key, Broadcast::JOB_PREFIX ) ) {
				$GLOBALS['__still_queued'][] = in_array( $a['id'], $job['remaining'], true );
			}
		}
		return 'fail@example.com' !== $a['email'];
	}
}

function wp_schedule_single_event( int $ts, string $hook, array $args ): bool {
	$GLOBALS['__cron'][] = $args[0];
	return true;
}
function wp_next_scheduled( string $hook, array $args ): int|false {
	return in_array( $args[0], $GLOBALS['__cron'], true ) ? time() : false;
}

before_each(
	static function (): void {
		DB::reset();
		$GLOBALS['__meta_multi'] = [];
		$GLOBALS['__cron']     = [];
		$GLOBALS['__mails']    = [];
		$GLOBALS['__options']  = [];
		$GLOBALS['__still_queued'] = [];
	}
);

test(
	'queue picks the selected groups, one email per address',
	static function (): void {
		DB::add( 1, 'going', 1, 5, 'a@example.com' );
		DB::add( 2, 'waitlist', 1, 5, 'A@example.com' ); // Same address, different case.
		DB::add( 3, 'not_going', 0, 5, 'c@example.com' );
		DB::add( 4, 'going', 1, 6, 'other-event@example.com' );
		check_same( 1, Broadcast::queue( 5, [ 'going', 'waitlist' ], 'S', 'M' ) );
		check_same( 1, Broadcast::queue( 5, [ 'waitlist' ], 'S', 'M' ), 'waitlist only' );
		check_same( 2, Broadcast::queue( 5, [ 'going', 'waitlist', 'not_going' ], 'S', 'M' ), 'all groups' );
	}
);

test(
	'nothing is queued when no attendee matches',
	static function (): void {
		DB::add( 1, 'not_going', 0, 5 );
		check_same( 0, Broadcast::queue( 5, [ 'going' ], 'S', 'M' ) );
		check_same( [], $GLOBALS['__cron'] );
	}
);

test(
	'a run sends, counts failures, skips deleted attendees and completes the log',
	static function (): void {
		DB::add( 1, 'going', 1, 5, 'a@example.com' );
		DB::add( 2, 'going', 1, 5, 'fail@example.com' );
		DB::add( 3, 'going', 1, 5, 'gone@example.com' );
		check_same( 3, Broadcast::queue( 5, [ 'going' ], 'S', 'M' ) );
		unset( DB::$rows[3] ); // Deleted after the message was queued.
		Broadcast::run( $GLOBALS['__cron'][0] );

		check_same( [ 'a@example.com', 'fail@example.com' ], $GLOBALS['__mails'] );
		$log = get_post_meta( 5, '_serv_mail_log' )[0];
		check_same( [ 1, 1, 3, true ], [ $log['sent'], $log['failed'], $log['total'], $log['done'] ] );
		check_same( false, get_option( Broadcast::JOB_PREFIX . $GLOBALS['__cron'][0] ), 'finished job is removed' );
	}
);

test(
	'running a job again never sends anyone a second email',
	static function (): void {
		DB::add( 1, 'going', 1, 5, 'a@example.com' );
		Broadcast::queue( 5, [ 'going' ], 'S', 'M' );
		$job = $GLOBALS['__cron'][0];
		Broadcast::run( $job );
		Broadcast::run( $job );
		check_same( 1, count( $GLOBALS['__mails'] ) );
	}
);

test(
	'a recipient is removed from the stored job before their email is sent',
	static function (): void {
		DB::add( 1, 'going', 1, 5, 'a@example.com' );
		DB::add( 2, 'going', 1, 5, 'b@example.com' );
		Broadcast::queue( 5, [ 'going' ], 'S', 'M' );
		$GLOBALS['__still_queued'] = [];
		Broadcast::run( $GLOBALS['__cron'][0] );
		check_same( [ 'a@example.com', 'b@example.com' ], $GLOBALS['__mails'] );
		check_same( [ false, false ], $GLOBALS['__still_queued'], 'if the run dies while sending, nobody is sent twice' );
	}
);

test(
	'invalid job ids are ignored',
	static function (): void {
		Broadcast::run( '../../etc' );
		Broadcast::run( '' );
		check_same( [], $GLOBALS['__mails'] );
	}
);
