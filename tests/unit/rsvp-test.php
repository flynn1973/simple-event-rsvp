<?php
/**
 * Capacity and waitlist rules (Rsvp::placement, Rsvp::promote_waitlist).
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/fake-db.php';
require __DIR__ . '/../../includes/class-event-settings.php';
require __DIR__ . '/../../includes/class-rsvp.php';

const EVENT = 1;

function event( int $capacity, bool $waitlist = true, int $max_qty = 10 ): void {
	set_meta(
		EVENT,
		[
			'_serv_enabled'  => '1',
			'_serv_capacity' => (string) $capacity,
			'_serv_waitlist' => $waitlist ? '1' : '',
			'_serv_max_qty'  => (string) $max_qty,
		]
	);
}

function ids( array $rows ): array {
	return array_column( $rows, 'id' );
}

before_each(
	static function (): void {
		DB::reset();
		event( 10 );
	}
);

test(
	'unlimited capacity always goes',
	static function (): void {
		event( 0, false );
		DB::add( 1, 'going', 500 );
		check_same( 'going', Rsvp::placement( EVENT, 50 ) );
	}
);

test(
	'fits: going; full without waitlist: no place; full with waitlist: waitlist',
	static function (): void {
		DB::add( 1, 'going', 8 );
		check_same( 'going', Rsvp::placement( EVENT, 2 ) );
		check_same( 'waitlist', Rsvp::placement( EVENT, 3 ) );
		event( 10, false );
		check_same( '', Rsvp::placement( EVENT, 3 ) );
	}
);

test(
	'a group larger than the capacity gets no place at all',
	static function (): void {
		check_same( '', Rsvp::placement( EVENT, 11 ) );
	}
);

test(
	'newcomers join the waitlist while someone is waiting, even if seats are free',
	static function (): void {
		DB::add( 1, 'going', 9 );
		DB::add( 2, 'waitlist', 3 ); // Waiting for 3 seats, only 1 free.
		check_same( 'waitlist', Rsvp::placement( EVENT, 1 ) );
	}
);

test(
	'strict order: a small group behind a waiting big group is not promoted',
	static function (): void {
		DB::add( 1, 'going', 9 );
		DB::add( 2, 'waitlist', 3 );
		DB::add( 3, 'waitlist', 1 );
		check_same( [], ids( Rsvp::promote_waitlist( EVENT ) ) );
		check_same( 'waitlist', DB::get( 3 )['status'] );
	}
);

test(
	'promotion follows the queue while the head fits',
	static function (): void {
		DB::add( 1, 'going', 4 );
		DB::add( 2, 'waitlist', 3 );
		DB::add( 3, 'waitlist', 2 );
		DB::add( 4, 'waitlist', 2 ); // 4 + 3 + 2 = 9; this one doesn't fit any more.
		check_same( [ 2, 3 ], ids( Rsvp::promote_waitlist( EVENT ) ) );
		check_same( 'waitlist', DB::get( 4 )['status'] );
	}
);

test(
	'groups larger than the capacity are skipped and do not block the queue',
	static function (): void {
		DB::add( 1, 'going', 5 );
		DB::add( 2, 'waitlist', 12 ); // Capacity was lowered after they signed up.
		DB::add( 3, 'waitlist', 2 );
		check_same( [ 3 ], ids( Rsvp::promote_waitlist( EVENT ) ) );
		check_same( 'going', Rsvp::placement( EVENT, 1 ), 'the oversized group does not count as waiting' );
	}
);

test(
	'a waitlisted attendee is only blocked by people ahead of them',
	static function (): void {
		DB::add( 1, 'going', 9 );
		DB::add( 2, 'waitlist', 3 );
		DB::add( 3, 'waitlist', 1 );
		check_same( 'waitlist', Rsvp::placement( EVENT, 1, 3, DB::get( 3 ) ), 'behind #2' );
		DB::update( 2, [ 'status' => 'not_going', 'quantity' => 0 ] );
		check_same( 'going', Rsvp::placement( EVENT, 1, 3, DB::get( 3 ) ), 'now first in line' );
	}
);

test(
	'an attendee who is going cannot add seats while others wait',
	static function (): void {
		DB::add( 1, 'going', 5 );
		DB::add( 2, 'waitlist', 6 );
		check_same( 'waitlist', Rsvp::placement( EVENT, 6, 1 ) );
	}
);

test(
	'moving someone to the waitlist puts them at the back of the queue',
	static function (): void {
		DB::add( 1, 'going', 5 );
		DB::add( 2, 'waitlist', 5 );
		DB::add( 3, 'going', 5 );
		DB::update( 3, [ 'status' => 'waitlist' ] ); // Admin: "Move to waitlist".
		check_same( [ 2, 3 ], ids( DB::waitlist( EVENT ) ) );
		check_same( [ 2 ], ids( Rsvp::promote_waitlist( EVENT ) ), 'the earlier sign-up moves up, not the moved person' );
	}
);

test(
	'people per RSVP never exceeds the capacity',
	static function (): void {
		event( 3, true, 5 );
		check_same( 3, EventSettings::get( EVENT )['max_qty'] );
		event( 0, true, 5 );
		check_same( 5, EventSettings::get( EVENT )['max_qty'], 'unlimited capacity keeps the setting' );
	}
);
