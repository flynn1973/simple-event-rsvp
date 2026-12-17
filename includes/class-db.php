<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

// Attendees live in a custom table, which has no WordPress API, so direct queries are
// needed. They are not cached on purpose: seat counts and the waitlist must be current
// (they are read under the event lock while registering).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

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
  queued_at datetime NULL,
  checked_in_at datetime NULL,
  PRIMARY KEY  (id),
  KEY event_status (event_id,status),
  KEY email (email),
  UNIQUE KEY token (token)
) {$charset};"
		);

		// DB 2: waitlist order is by the time someone joined the waitlist (queued_at).
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET queued_at = created_at WHERE queued_at IS NULL', $table ) );

		update_option( 'serv_db_version', DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		$installed = get_option( 'serv_db_version' );
		if ( DB_VERSION === $installed ) {
			return;
		}
		if ( '1' === $installed ) {
			// Updated from 1.4: tell admins that email confirmation is now on.
			update_option( 'serv_notice_confirm', 1, false );
		}
		self::install();
	}

	public static function status_label( string $status ): string {
		return match ( $status ) {
			'going'     => __( 'Going', 'simple-event-rsvp' ),
			'waitlist'  => __( 'Waitlist', 'simple-event-rsvp' ),
			'not_going' => __( 'Cancelled', 'simple-event-rsvp' ),
			default     => $status,
		};
	}

	/*
	 * ---------------------------------------------------------------------
	 * Locks
	 * ---------------------------------------------------------------------
	 *
	 * MySQL/MariaDB named locks (GET_LOCK) by default. Where GET_LOCK is not available
	 * (it fails, e.g. on some Galera clusters or SQL proxies), a row in the options table
	 * is used instead: inserting it is atomic thanks to the unique option_name. Rows left
	 * behind by a crashed request are removed after LOCK_STALE seconds.
	 * Filter serv_lock_method: 'auto' (default), 'mysql' or 'option'.
	 */

	private const LOCK_STALE = 120;

	/** @var array<string,string> lock name => method that holds it */
	private static array $held = [];

	/** Serialise access per event so capacity checks cannot race. */
	public static function lock( int $event_id ): bool {
		return self::acquire( self::lock_name( (string) $event_id ), 10 );
	}

	public static function unlock( int $event_id ): void {
		self::free( self::lock_name( (string) $event_id ) );
	}

	/** Non-blocking named lock (e.g. one runner per email job). */
	public static function try_lock( string $name ): bool {
		return self::acquire( self::lock_name( $name ), 0 );
	}

	public static function release( string $name ): void {
		self::free( self::lock_name( $name ) );
	}

	private static function lock_name( string $name ): string {
		global $wpdb;
		return substr( 'serv_' . $wpdb->prefix . $name, 0, 64 );
	}

	private static function acquire( string $name, int $timeout ): bool {
		global $wpdb;
		$method = (string) apply_filters( 'serv_lock_method', 'auto' );

		if ( 'option' !== $method ) {
			$suppress = $wpdb->suppress_errors( true );
			$result   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) );
			$wpdb->suppress_errors( $suppress );
			if ( '1' === (string) $result ) {
				self::$held[ $name ] = 'mysql';
				return true;
			}
			if ( '0' === (string) $result || 'mysql' === $method ) {
				return false; // Timed out: someone else holds it.
			}
			// NULL: GET_LOCK is not available here. Fall back to the options table.
		}

		$key      = '_serv_lock_' . md5( $name );
		$deadline = microtime( true ) + $timeout;
		while ( true ) {
			$inserted = $wpdb->query(
				$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, (string) time() )
			);
			if ( 1 === (int) $inserted ) {
				self::$held[ $name ] = 'option';
				return true;
			}
			$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $key, time() - self::LOCK_STALE ) );
			if ( $removed ) {
				continue; // A stale lock was removed: try again right away.
			}
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 100000 );
		}
	}

	private static function free( string $name ): void {
		global $wpdb;
		$method = self::$held[ $name ] ?? '';
		unset( self::$held[ $name ] );
		if ( 'option' === $method ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", '_serv_lock_' . md5( $name ) ) );
		} elseif ( 'mysql' === $method ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t, $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	public static function get_by_token( string $token ): ?array {
		if ( 32 !== strlen( $token ) || ! ctype_xdigit( $token ) ) {
			return null;
		}
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $t, strtolower( $token ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	public static function find_by_email( int $event_id, string $email ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d AND email = %s ORDER BY id ASC LIMIT 1', $t, $event_id, $email ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/** Number of people (sum of quantities) with status "going". */
	public static function going_count( int $event_id, int $exclude_id = 0 ): int {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COALESCE(SUM(quantity),0) FROM %i WHERE event_id = %d AND status = 'going' AND id <> %d", $t, $event_id, $exclude_id )
		);
	}

	/**
	 * Waitlisted attendees who are in the queue ahead of $before (an attendee row; null =
	 * count everyone waiting), other than $exclude_id, and not larger than the capacity
	 * (those can never move up).
	 */
	public static function waiting_ahead( int $event_id, int $capacity, ?array $before = null, int $exclude_id = 0 ): int {
		global $wpdb;
		$t      = self::table();
		$sql    = "SELECT COUNT(*) FROM %i WHERE event_id = %d AND status = 'waitlist' AND id <> %d AND quantity <= %d";
		$params = [ $t, $event_id, $exclude_id, $capacity ];
		if ( $before ) {
			$pos      = (string) ( $before['queued_at'] ?? '' ) !== '' ? (string) $before['queued_at'] : (string) $before['created_at'];
			$sql     .= ' AND ( COALESCE(queued_at, created_at) < %s OR ( COALESCE(queued_at, created_at) = %s AND id < %d ) )';
			$params[] = $pos;
			$params[] = $pos;
			$params[] = (int) $before['id'];
		}
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the fixed query above with placeholders only.
	}

	/**
	 * Per-status totals for an event. checked_in counts people (going and checked in),
	 * checked_in_rsvps registrations.
	 *
	 * @return array{going:int,going_rsvps:int,waitlist:int,waitlist_rsvps:int,not_going:int,checked_in:int,checked_in_rsvps:int}
	 */
	public static function counts( int $event_id ): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS n, COALESCE(SUM(quantity),0) AS q, COUNT(checked_in_at) AS cn, COALESCE(SUM(CASE WHEN checked_in_at IS NULL THEN 0 ELSE quantity END),0) AS cq FROM %i WHERE event_id = %d GROUP BY status',
				$t,
				$event_id
			),
			ARRAY_A
		);
		$out  = [
			'going'            => 0,
			'going_rsvps'      => 0,
			'waitlist'         => 0,
			'waitlist_rsvps'   => 0,
			'not_going'        => 0,
			'checked_in'       => 0,
			'checked_in_rsvps' => 0,
		];
		foreach ( $rows as $r ) {
			if ( 'going' === $r['status'] ) {
				$out['going']            = (int) $r['q'];
				$out['going_rsvps']      = (int) $r['n'];
				$out['checked_in']       = (int) $r['cq'];
				$out['checked_in_rsvps'] = (int) $r['cn'];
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
				'queued_at'  => $now,
			],
			[ '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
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
		if ( isset( $allowed['status'] ) && 'waitlist' === $allowed['status'] ) {
			$current = self::get( $id );
			if ( $current && 'waitlist' !== $current['status'] ) {
				$allowed['queued_at'] = $allowed['updated_at']; // Joins the back of the waitlist.
			}
		}
		if ( isset( $allowed['status'] ) && 'going' !== $allowed['status'] ) {
			$allowed['checked_in_at'] = null; // Only people who are going can be checked in.
		}
		$wpdb->update( self::table(), $allowed, [ 'id' => $id ] );
	}

	/**
	 * Check an attendee in at the door (now, UTC) or undo it. Only people who are going
	 * can be checked in. Returns whether the row changed.
	 */
	public static function set_checked_in( int $id, bool $checked_in ): bool {
		global $wpdb;
		$t = self::table();
		if ( $checked_in ) {
			$sql = $wpdb->prepare( "UPDATE %i SET checked_in_at = %s WHERE id = %d AND status = 'going' AND checked_in_at IS NULL", $t, current_time( 'mysql', true ), $id );
		} else {
			$sql = $wpdb->prepare( 'UPDATE %i SET checked_in_at = NULL WHERE id = %d AND checked_in_at IS NOT NULL', $t, $id );
		}
		return (int) $wpdb->query( $sql ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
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
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND status = 'waitlist' ORDER BY COALESCE(queued_at, created_at) ASC, id ASC", $t, $event_id ), ARRAY_A )
		);
	}

	public static function for_event( int $event_id ): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			[ self::class, 'hydrate' ],
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d ORDER BY FIELD(status,'going','waitlist','not_going'), COALESCE(queued_at, created_at) ASC, id ASC", $t, $event_id ), ARRAY_A )
		);
	}

	public static function by_email( string $email, int $limit, int $offset ): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			[ self::class, 'hydrate' ],
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d', $t, $email, $limit, $offset ), ARRAY_A )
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

		if ( 'checked_in' === ( $args['status'] ?? '' ) ) {
			$where[] = "status = 'going' AND checked_in_at IS NOT NULL";
		} elseif ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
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

		// $sql_w only joins the fixed conditions above (values go to prepare() as $params);
		// $order is the literal ASC or DESC. PHPCS cannot see that through the variables.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$sql_w}", ...array_merge( [ $t ], $params ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE {$sql_w} ORDER BY %i {$order}, id ASC LIMIT %d OFFSET %d", ...array_merge( [ $t ], $params, [ $orderby, $per, $offset ] ) ),
			ARRAY_A
		);
		// phpcs:enable

		return [
			'rows'  => array_map( [ self::class, 'hydrate' ], $rows ),
			'total' => $total,
		];
	}

	private static function hydrate( array $row ): array {
		$row['id']            = (int) $row['id'];
		$row['event_id']      = (int) $row['event_id'];
		$row['quantity']      = (int) $row['quantity'];
		$row['checked_in_at'] = (string) ( $row['checked_in_at'] ?? '' ); // '' = not checked in.
		$fields               = json_decode( (string) ( $row['fields'] ?? '' ), true );
		$row['fields']        = is_array( $fields ) ? $fields : [];
		return $row;
	}
}
