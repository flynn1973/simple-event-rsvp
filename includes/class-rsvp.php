<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Capacity and waitlist rules. Callers must hold DB::lock() for the event.
 */
final class Rsvp {

	/**
	 * Where a "going" request for $qty people lands.
	 *
	 * @return 'going'|'waitlist'|'' Empty string means full with no waitlist.
	 */
	public static function placement( int $event_id, int $qty, int $exclude_id = 0 ): string {
		$s = EventSettings::get( $event_id );
		if ( 0 === $s['capacity'] || DB::going_count( $event_id, $exclude_id ) + $qty <= $s['capacity'] ) {
			return 'going';
		}
		return $s['waitlist'] ? 'waitlist' : '';
	}

	/**
	 * Move waitlisted attendees up, in sign-up order, as long as they fit.
	 * Returns the promoted rows so the caller can email them after unlocking.
	 */
	public static function promote_waitlist( int $event_id ): array {
		$s         = EventSettings::get( $event_id );
		$remaining = $s['capacity'] > 0 ? $s['capacity'] - DB::going_count( $event_id ) : PHP_INT_MAX;
		$promoted  = [];

		foreach ( DB::waitlist( $event_id ) as $a ) {
			if ( $remaining <= 0 ) {
				break;
			}
			if ( $a['quantity'] <= $remaining ) {
				DB::update( $a['id'], [ 'status' => 'going' ] );
				$remaining    -= $a['quantity'];
				$a['status']   = 'going';
				$promoted[]    = $a;
			}
		}
		return $promoted;
	}
}
