<?php
/**
 * In-memory stand-in for SimpleEventRSVP\DB, for unit tests of the rules in Rsvp and
 * Broadcast. It mirrors the semantics of the real class (queue order by queued_at, then
 * id; moving to the waitlist puts someone at the back). The real SQL is covered by the
 * integration tests.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

final class DB {

	/** @var array<int,array> */
	public static array $rows = [];
	private static int $clock = 0;

	public static function reset(): void {
		self::$rows  = [];
		self::$clock = 0;
	}

	/** Add a row; rows added later are later in the queue. */
	public static function add( int $id, string $status, int $qty, int $event_id = 1, string $email = '' ): void {
		self::$rows[ $id ] = [
			'id'        => $id,
			'event_id'  => $event_id,
			'status'    => $status,
			'quantity'  => $qty,
			'name'      => "Person {$id}",
			'email'     => '' !== $email ? $email : "p{$id}@example.com",
			'fields'    => [],
			'token'     => str_repeat( 'a', 32 ),
			'queued_at'     => self::tick(),
			'checked_in_at' => '',
		];
	}

	private static function tick(): string {
		return sprintf( '2026-01-01 00:%02d:%02d', intdiv( self::$clock, 60 ), self::$clock++ % 60 );
	}

	private static function queue_key( array $a ): string {
		return $a['queued_at'] . sprintf( '%012d', $a['id'] );
	}

	public static function get( int $id ): ?array {
		return self::$rows[ $id ] ?? null;
	}

	public static function update( int $id, array $data ): void {
		if ( isset( $data['status'] ) && 'waitlist' === $data['status'] && 'waitlist' !== self::$rows[ $id ]['status'] ) {
			$data['queued_at'] = self::tick();
		}
		if ( isset( $data['status'] ) && 'going' !== $data['status'] ) {
			$data['checked_in_at'] = '';
		}
		self::$rows[ $id ] = array_merge( self::$rows[ $id ], $data );
	}

	public static function going_count( int $event_id, int $exclude_id = 0 ): int {
		$n = 0;
		foreach ( self::$rows as $a ) {
			if ( $a['event_id'] === $event_id && 'going' === $a['status'] && $a['id'] !== $exclude_id ) {
				$n += $a['quantity'];
			}
		}
		return $n;
	}

	public static function waiting_ahead( int $event_id, int $capacity, ?array $before = null, int $exclude_id = 0 ): int {
		$n = 0;
		foreach ( self::$rows as $a ) {
			if ( $a['event_id'] !== $event_id || 'waitlist' !== $a['status'] || $a['id'] === $exclude_id || $a['quantity'] > $capacity ) {
				continue;
			}
			if ( $before && self::queue_key( $a ) >= self::queue_key( $before ) ) {
				continue;
			}
			++$n;
		}
		return $n;
	}

	public static function waitlist( int $event_id ): array {
		$list = array_filter( self::$rows, static fn( $a ) => $a['event_id'] === $event_id && 'waitlist' === $a['status'] );
		usort( $list, static fn( $x, $y ) => strcmp( self::queue_key( $x ), self::queue_key( $y ) ) );
		return array_values( $list );
	}

	public static function for_event( int $event_id ): array {
		return array_values( array_filter( self::$rows, static fn( $a ) => $a['event_id'] === $event_id ) );
	}

	public static function try_lock( string $name ): bool {
		return true;
	}

	public static function release( string $name ): void {}
}
