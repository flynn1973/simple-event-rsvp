<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for attendees in a custom table.
 */
final class DB {

	public const STATUSES = [ 'going', 'waitlist', 'not_going' ];

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'serv_attendees';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'going',
  quantity smallint(5) unsigned NOT NULL DEFAULT 1,
  name varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  fields longtext NULL,
  token char(32) NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY event_status (event_id,status),
  KEY email (email),
  UNIQUE KEY token (token)
) {$charset};"
		);

		update_option( 'serv_db_version', DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'serv_db_version' ) !== DB_VERSION ) {
			self::install();
		}
	}

	public static function status_label( string $status ): string {
		return match ( $status ) {
			'going'     => __( 'Going', 'simple-event-rsvp' ),
			'waitlist'  => __( 'Waitlist', 'simple-event-rsvp' ),
			'not_going' => __( 'Cancelled', 'simple-event-rsvp' ),
			default     => $status,
		};
	}

	/** Serialise access per event so capacity checks cannot race. */
	public static function lock( int $event_id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $event_id ), 10 ) );
	}

	public static function unlock( int $event_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $event_id ) ) );
	}

	/** Non-blocking named lock (e.g. one runner per email job). */
	public static function try_lock( string $name ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', substr( 'serv_' . $wpdb->prefix . $name, 0, 64 ) ) );
	}

	public static function release( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', substr( 'serv_' . $wpdb->prefix . $name, 0, 64 ) ) );
	}

	private static function lock_name( int $event_id ): string {
		global $wpdb;
		return substr( 'serv_' . $wpdb->prefix . $event_id, 0, 64 );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	public static function get_by_token( string $token ): ?array {
		if ( 32 !== strlen( $token ) || ! ctype_xdigit( $token ) ) {
			return null;
		}
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE token = %s", strtolower( $token ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	public static function find_by_email( int $event_id, string $email ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id = %d AND email = %s ORDER BY id ASC LIMIT 1", $event_id, $email ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/** Number of people (sum of quantities) with status "going". */
	public static function going_count( int $event_id, int $exclude_id = 0 ): int {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COALESCE(SUM(quantity),0) FROM {$t} WHERE event_id = %d AND status = 'going' AND id <> %d", $event_id, $exclude_id )
		);
	}

	/**
	 * Waitlisted attendees who are in the queue: signed up before $before_id (0 = anyone),
	 * not $exclude_id, and not larger than the capacity (those can never move up).
	 */
	public static function waiting_ahead( int $event_id, int $capacity, int $before_id = 0, int $exclude_id = 0 ): int {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} WHERE event_id = %d AND status = 'waitlist' AND id <> %d AND id < %d AND quantity <= %d",
				$event_id,
				$exclude_id,
				$before_id > 0 ? $before_id : PHP_INT_MAX,
				$capacity
			)
		);
	}

	/**
	 * Per-status totals for an event.
	 *
	 * @return array{going:int,going_rsvps:int,waitlist:int,waitlist_rsvps:int,not_going:int}
	 */
	public static function counts( int $event_id ): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS n, COALESCE(SUM(quantity),0) AS q FROM {$t} WHERE event_id = %d GROUP BY status", $event_id ),
			ARRAY_A
		);
		$out = [ 'going' => 0, 'going_rsvps' => 0, 'waitlist' => 0, 'waitlist_rsvps' => 0, 'not_going' => 0 ];
		foreach ( $rows as $r ) {
			if ( 'going' === $r['status'] ) {
				$out['going']       = (int) $r['q'];
				$out['going_rsvps'] = (int) $r['n'];
			} elseif ( 'waitlist' === $r['status'] ) {
				$out['waitlist']       = (int) $r['q'];
				$out['waitlist_rsvps'] = (int) $r['n'];
			} elseif ( 'not_going' === $r['status'] ) {
				$out['not_going'] = (int) $r['n'];
			}
		}
		return $out;
	}

	public static function insert( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::table(),
			[
				'event_id'   => (int) $data['event_id'],
				'status'     => (string) $data['status'],
				'quantity'   => (int) $data['quantity'],
				'name'       => (string) $data['name'],
				'email'      => (string) $data['email'],
				'fields'     => wp_json_encode( $data['fields'] ?? [] ),
				'token'      => bin2hex( random_bytes( 16 ) ),
				'created_at' => $now,
				'updated_at' => $now,
			],
			[ '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$allowed = array_intersect_key( $data, array_flip( [ 'status', 'quantity', 'name', 'email', 'fields' ] ) );
		if ( isset( $allowed['fields'] ) ) {
			$allowed['fields'] = wp_json_encode( $allowed['fields'] );
		}
		$allowed['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $allowed, [ 'id' => $id ] );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	public static function delete_for_event( int $event_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'event_id' => $event_id ], [ '%d' ] );
	}

	/** Waitlisted attendees in sign-up order. */
	public static function waitlist( int $event_id ): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			[ self::class, 'hydrate' ],
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id = %d AND status = 'waitlist' ORDER BY id ASC", $event_id ), ARRAY_A )
		);
	}

	public static function for_event( int $event_id ): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			[ self::class, 'hydrate' ],
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id = %d ORDER BY FIELD(status,'going','waitlist','not_going'), id ASC", $event_id ), ARRAY_A )
		);
	}

	public static function by_email( string $email, int $limit, int $offset ): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			[ self::class, 'hydrate' ],
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, $limit, $offset ), ARRAY_A )
		);
	}

	/**
	 * Paged, filtered listing for the admin table.
	 *
	 * @return array{rows:array,total:int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$t      = self::table();
		$where  = [ 'event_id = %d' ];
		$params = [ (int) $args['event_id'] ];

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(name LIKE %s OR email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$orderby = in_array( $args['orderby'] ?? '', [ 'name', 'email', 'status', 'quantity', 'created_at' ], true ) ? $args['orderby'] : 'created_at';
		$order   = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$sql_w   = implode( ' AND ', $where );
		$per     = max( 1, (int) ( $args['per_page'] ?? 50 ) );
		$offset  = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql_w}", ...$params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE {$sql_w} ORDER BY {$orderby} {$order}, id ASC LIMIT %d OFFSET %d", ...array_merge( $params, [ $per, $offset ] ) ),
			ARRAY_A
		);

		return [ 'rows' => array_map( [ self::class, 'hydrate' ], $rows ), 'total' => $total ];
	}

	private static function hydrate( array $row ): array {
		$row['id']       = (int) $row['id'];
		$row['event_id'] = (int) $row['event_id'];
		$row['quantity'] = (int) $row['quantity'];
		$fields          = json_decode( (string) ( $row['fields'] ?? '' ), true );
		$row['fields']   = is_array( $fields ) ? $fields : [];
		return $row;
	}
}
