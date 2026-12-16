<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Capacity and waitlist rules. Callers must hold DB::lock() for the event.
 *
 * The waitlist is strictly first come, first served: a group at the head of the waitlist
 * that does not fit yet is not overtaken by smaller groups behind it, and while anyone is
 * waiting, new requests join the waitlist instead of taking the free seats. Only groups
 * larger than the whole capacity (which can never fit) are passed over.
 */
final class Rsvp {

	/**
	 * Where a "going" request for $qty people lands.
	 *
	 * @param int        $exclude_id Attendee making the request (their current seats are not counted).
	 * @param array|null $queued     Set when a waitlisted attendee asks: only people ahead of
	 *                               them in the queue count as "waiting ahead".
	 * @return 'going'|'waitlist'|'' Empty string means no place (full, no waitlist, or the
	 *                               group is larger than the capacity).
	 */
	public static function placement( int $event_id, int $qty, int $exclude_id = 0, ?array $queued = null ): string {
		$s   = EventSettings::get( $event_id );
		$cap = $s['capacity'];
		if ( 0 === $cap ) {
			return 'going';
		}
		if ( $qty > $cap ) {
			return '';
		}
		$waiting_ahead = $s['waitlist'] && DB::waiting_ahead( $event_id, $cap, $queued, $exclude_id ) > 0;
		if ( ! $waiting_ahead && DB::going_count( $event_id, $exclude_id ) + $qty <= $cap ) {
			return 'going';
		}
		return $s['waitlist'] ? 'waitlist' : '';
	}

	/**
	 * Move waitlisted attendees up, in sign-up order, while the head of the queue fits.
	 * Returns the promoted rows so the caller can email them after unlocking.
	 */
	public static function promote_waitlist( int $event_id ): array {
		$s         = EventSettings::get( $event_id );
		$cap       = $s['capacity'];
		$remaining = $cap > 0 ? $cap - DB::going_count( $event_id ) : PHP_INT_MAX;
		$promoted  = [];

		foreach ( DB::waitlist( $event_id ) as $a ) {
			if ( $cap > 0 && $a['quantity'] > $cap ) {
				continue; // Can never fit (capacity was lowered): don't let it block the queue.
			}
			if ( $a['quantity'] > $remaining ) {
				break; // Strict order: later, smaller groups don't overtake.
			}
			DB::update( $a['id'], [ 'status' => 'going' ] );
			$remaining  -= $a['quantity'];
			$a['status'] = 'going';
			$promoted[]  = $a;
		}
		return $promoted;
	}
}
