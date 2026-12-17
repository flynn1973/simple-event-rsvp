<?php
/**
 * The real DB class (SQL, install/upgrade, locks) and the waitlist rules end to end,
 * against MySQL or MariaDB. Use a throwaway database: tables with the prefix "wptest_"
 * are dropped and re-created.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';

if ( ! getenv( 'SERV_TEST_DB_NAME' ) ) {
	skip_all( 'set SERV_TEST_DB_NAME (and _HOST, _PORT, _USER, _PASSWORD) to run the database tests' );
}

require __DIR__ . '/../stubs.php';
require __DIR__ . '/wpdb.php';

// Same DB_VERSION as the plugin.
preg_match( "/const DB_VERSION = '(\\d+)';/", (string) file_get_contents( __DIR__ . '/../../simple-event-rsvp.php' ), $m );
define( __NAMESPACE__ . '\DB_VERSION', $m[1] );

require __DIR__ . '/../../includes/class-db.php';
require __DIR__ . '/../../includes/class-event-settings.php';
require __DIR__ . '/../../includes/class-rsvp.php';

$GLOBALS['wpdb'] = new \Test_WPDB( \Test_WPDB::connect() );

const EVENT = 42;

function wpdb(): \Test_WPDB {
	return $GLOBALS['wpdb'];
}

function reset_tables(): void {
	$w = wpdb();
	$w->query( 'DROP TABLE IF EXISTS ' . DB::table() );
	$w->query( "DROP TABLE IF EXISTS {$w->options}" );
	$w->query( "CREATE TABLE {$w->options} (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))" );
	$GLOBALS['__options'] = [];
	remove_all_filters();
	DB::install();
}

function add( string $status, int $qty, string $email = '' ): array {
	static $n = 0;
	++$n;
	$id = DB::insert(
		[
			'event_id' => EVENT,
			'status'   => $status,
			'quantity' => $qty,
			'name'     => "Person {$n}",
			'email'    => '' !== $email ? $email : "p{$n}@example.com",
			'fields'   => [ 'Diet' => 'Vegan' ],
		]
	);
	$GLOBALS['__now'] = ( $GLOBALS['__now'] ?? 1767225600 ) + 1; // Each row a second later.
	return DB::get( $id );
}

function event( int $capacity, bool $waitlist = true ): void {
	set_meta( EVENT, [ '_serv_enabled' => '1', '_serv_capacity' => (string) $capacity, '_serv_waitlist' => $waitlist ? '1' : '', '_serv_max_qty' => '10' ] );
}

before_each(
	static function (): void {
		$GLOBALS['__now'] = 1767225600; // 2026-01-01 00:00:00 UTC
		reset_tables();
		event( 10 );
	}
);

test(
	'insert and get return typed rows with decoded fields',
	static function (): void {
		$a = add( 'going', 2, 'Mixed@Example.com' );
		check_same( EVENT, $a['event_id'] );
		check_same( 2, $a['quantity'] );
		check_same( [ 'Diet' => 'Vegan' ], $a['fields'] );
		check( 1 === preg_match( '/^[0-9a-f]{32}$/', $a['token'] ), 'token is 32 hex chars' );
		check_same( $a['id'], DB::get_by_token( strtoupper( $a['token'] ) )['id'], 'token lookup ignores case' );
		check_same( null, DB::get_by_token( 'not-a-token' ) );
	}
);

test(
	'upgrade from DB version 1 adds queued_at, fills it, and flags the update notice',
	static function (): void {
		$w = wpdb();
		$t = DB::table();
		$w->query( "DROP TABLE {$t}" );
		$w->query( "CREATE TABLE {$t} (id bigint unsigned NOT NULL AUTO_INCREMENT, event_id bigint unsigned NOT NULL, status varchar(20) NOT NULL DEFAULT 'going', quantity smallint unsigned NOT NULL DEFAULT 1, name varchar(190) NOT NULL DEFAULT '', email varchar(190) NOT NULL DEFAULT '', fields longtext NULL, token char(32) NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY token (token))" );
		$w->query( "INSERT INTO {$t} (event_id, status, quantity, token, created_at, updated_at) VALUES (42, 'waitlist', 1, REPEAT('b', 32), '2025-05-05 10:00:00', '2025-05-05 10:00:00')" );
		update_option( 'serv_db_version', '1' );

		DB::maybe_upgrade();

		check_same( '2025-05-05 10:00:00', $w->get_var( "SELECT queued_at FROM {$t} LIMIT 1" ) );
		check_same( DB_VERSION, get_option( 'serv_db_version' ) );
		check_same( 1, get_option( 'serv_notice_confirm' ) );
	}
);

test(
	'a fresh install does not show the update notice',
	static function (): void {
		$GLOBALS['__options'] = [];
		DB::maybe_upgrade();
		check_same( false, get_option( 'serv_notice_confirm' ) );
	}
);

test(
	'counts and going_count sum people, not registrations',
	static function (): void {
		add( 'going', 3 );
		$b = add( 'going', 2 );
		add( 'waitlist', 4 );
		add( 'not_going', 0 );
		check_same( 5, DB::going_count( EVENT ) );
		check_same( 3, DB::going_count( EVENT, $b['id'] ) );
		check_same( [ 'going' => 5, 'going_rsvps' => 2, 'waitlist' => 4, 'waitlist_rsvps' => 1, 'not_going' => 1, 'checked_in' => 0, 'checked_in_rsvps' => 0 ], DB::counts( EVENT ) );
	}
);

test(
	'moving someone to the waitlist puts them at the back; staying there keeps the place',
	static function (): void {
		$a = add( 'waitlist', 1 );
		$b = add( 'going', 1 );
		$c = add( 'waitlist', 1 );
		DB::update( $b['id'], [ 'status' => 'waitlist' ] );
		check_same( [ $a['id'], $c['id'], $b['id'] ], array_column( DB::waitlist( EVENT ), 'id' ) );

		$GLOBALS['__now'] += 100;
		DB::update( $a['id'], [ 'status' => 'waitlist', 'quantity' => 2 ] ); // Changes group size only.
		check_same( $a['id'], DB::waitlist( EVENT )[0]['id'], 'still first' );
	}
);

test(
	'waiting_ahead counts only people ahead in the queue who could ever fit',
	static function (): void {
		$a = add( 'waitlist', 2 );
		add( 'waitlist', 50 ); // Larger than the capacity.
		$c = add( 'waitlist', 1 );
		check_same( 2, DB::waiting_ahead( EVENT, 10 ) );
		check_same( 0, DB::waiting_ahead( EVENT, 10, DB::get( $a['id'] ) ) );
		check_same( 1, DB::waiting_ahead( EVENT, 10, DB::get( $c['id'] ) ) );
		check_same( 1, DB::waiting_ahead( EVENT, 10, null, $a['id'] ) );
	}
);

test(
	'rules end to end: strict queue, promotion, newcomers wait',
	static function (): void {
		add( 'going', 9 );
		$big   = add( 'waitlist', 3 );
		$small = add( 'waitlist', 1 );
		check_same( [], Rsvp::promote_waitlist( EVENT ), 'the single does not overtake the group' );
		check_same( 'waitlist', Rsvp::placement( EVENT, 1 ) );
		check_same( 'waitlist', Rsvp::placement( EVENT, 1, $small['id'], DB::get( $small['id'] ) ) );

		event( 13 );
		check_same( [ $big['id'], $small['id'] ], array_column( Rsvp::promote_waitlist( EVENT ), 'id' ) );
		check_same( 13, DB::going_count( EVENT ) );
	}
);

test(
	'admin listing: search is escaped, unknown sort columns are ignored',
	static function (): void {
		add( 'going', 1, 'axb@example.com' ); // Would match "a_b" if "_" were a wildcard.
		add( 'going', 1, 'a_b@example.com' );
		$r = DB::query( [ 'event_id' => EVENT, 'search' => 'a_b', 'orderby' => 'id; DROP TABLE x', 'order' => 'asc' ] );
		check_same( 1, $r['total'], '"_" is matched literally' );
		check_same( 'a_b@example.com', $r['rows'][0]['email'] );
	}
);

test(
	'upgrade from DB version 2 adds checked_in_at and keeps the rows',
	static function (): void {
		$w = wpdb();
		$t = DB::table();
		$a = add( 'going', 2 );
		$w->query( "ALTER TABLE {$t} DROP COLUMN checked_in_at" );
		update_option( 'serv_db_version', '2' );

		DB::maybe_upgrade();

		check_same( DB_VERSION, get_option( 'serv_db_version' ) );
		check_same( '', DB::get( $a['id'] )['checked_in_at'], 'existing rows are not checked in' );
		check_same( false, get_option( 'serv_notice_confirm' ), 'no update notice from DB 2' );
	}
);

test(
	'check-in: only people going, once; undo; counted as people; filter',
	static function (): void {
		$a = add( 'going', 3 );
		$b = add( 'going', 1 );
		$w = add( 'waitlist', 1 );

		check( DB::set_checked_in( $a['id'], true ), 'going attendee is checked in' );
		check_same( '2026-01-01 00:00:03', DB::get( $a['id'] )['checked_in_at'] );
		check( ! DB::set_checked_in( $a['id'], true ), 'checking in twice changes nothing' );
		check( ! DB::set_checked_in( $w['id'], true ), 'waitlisted attendees cannot be checked in' );

		$c = DB::counts( EVENT );
		check_same( 3, $c['checked_in'], 'people' );
		check_same( 1, $c['checked_in_rsvps'], 'registrations' );
		check_same( 4, $c['going'], 'going is unchanged' );

		$r = DB::query( [ 'event_id' => EVENT, 'status' => 'checked_in' ] );
		check_same( [ $a['id'] ], array_column( $r['rows'], 'id' ) );

		check( DB::set_checked_in( $a['id'], false ), 'undo' );
		check( ! DB::set_checked_in( $a['id'], false ), 'undo twice changes nothing' );
		check_same( '', DB::get( $a['id'] )['checked_in_at'] );
		check_same( 0, DB::counts( EVENT )['checked_in'] );
		check_same( '', DB::get( $b['id'] )['checked_in_at'] );
	}
);

test(
	'leaving "going" removes the check-in',
	static function (): void {
		$a = add( 'going', 1 );
		$b = add( 'going', 1 );
		DB::set_checked_in( $a['id'], true );
		DB::set_checked_in( $b['id'], true );
		DB::update( $a['id'], [ 'quantity' => 2 ] );
		check( '' !== DB::get( $a['id'] )['checked_in_at'], 'other changes keep it' );
		DB::update( $a['id'], [ 'status' => 'not_going' ] );
		DB::update( $b['id'], [ 'status' => 'waitlist' ] );
		check_same( '', DB::get( $a['id'] )['checked_in_at'] );
		check_same( '', DB::get( $b['id'] )['checked_in_at'] );
	}
);

test(
	'GET_LOCK: held locks block other connections until released',
	static function (): void {
		check( DB::try_lock( 'job1' ), 'first lock' );
		$other = \Test_WPDB::connect();
		$name  = substr( 'serv_' . wpdb()->prefix . 'job1', 0, 64 );
		check_same( '0', (string) $other->query( "SELECT GET_LOCK('{$name}', 0)" )->fetch_row()[0], 'other connection is blocked' );
		DB::release( 'job1' );
		check_same( '1', (string) $other->query( "SELECT GET_LOCK('{$name}', 0)" )->fetch_row()[0], 'free after release' );
		check( ! DB::try_lock( 'job1' ), 'now held by the other connection' );
		$other->close();
	}
);

test(
	'options-table fallback lock: exclusive, released, and stale locks are taken over',
	static function (): void {
		add_filter( 'serv_lock_method', static fn() => 'option' );
		$w   = wpdb();
		$key = '_serv_lock_' . md5( substr( 'serv_' . $w->prefix . 'job2', 0, 64 ) );

		check( DB::try_lock( 'job2' ), 'acquired' );
		check_same( '1', $w->get_var( $w->prepare( "SELECT COUNT(*) FROM {$w->options} WHERE option_name = %s", $key ) ) );
		check( ! DB::try_lock( 'job2' ), 'second attempt fails while held' );
		DB::release( 'job2' );
		check_same( '0', $w->get_var( $w->prepare( "SELECT COUNT(*) FROM {$w->options} WHERE option_name = %s", $key ) ), 'row removed' );

		// A lock left behind by a crashed request (older than 2 minutes).
		$w->query( $w->prepare( "INSERT INTO {$w->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, (string) ( time() - 600 ) ) );
		check( DB::try_lock( 'job2' ), 'stale lock is taken over' );
		DB::release( 'job2' );
	}
);

test(
	'event locks (blocking) work and can be re-acquired',
	static function (): void {
		check( DB::lock( EVENT ) );
		DB::unlock( EVENT );
		check( DB::lock( EVENT ) );
		DB::unlock( EVENT );
	}
);

test(
	'by_email pages through one person\'s registrations',
	static function (): void {
		add( 'going', 1, 'same@example.com' );
		add( 'waitlist', 1, 'same@example.com' );
		add( 'going', 1, 'other@example.com' );
		check_same( 2, count( DB::by_email( 'same@example.com', 10, 0 ) ) );
		check_same( 1, count( DB::by_email( 'same@example.com', 1, 1 ) ) );
	}
);

register_shutdown_function(
	static function (): void {
		$w = wpdb();
		$w->query( 'DROP TABLE IF EXISTS ' . DB::table() );
		$w->query( "DROP TABLE IF EXISTS {$w->options}" );
	}
);
