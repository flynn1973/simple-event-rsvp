<?php
/**
 * Compatibility check against a real WordPress + The Events Calendar install.
 * Run inside WordPress:  wp eval-file tests/tec-compat/check.php <urls-file>
 *
 * Checks everything the plugin relies on from TEC, creates test events through TEC's own
 * API and writes their URLs to <urls-file> for the HTTP checks (http-check.sh).
 * Exits with status 1 if anything is broken.
 *
 * @package SimpleEventRSVP
 */

// phpcs:disable -- test script run with wp eval-file, not part of the plugin.

$serv_failures = 0;

$serv_check = static function ( bool $passed, string $what ) use ( &$serv_failures ): void {
	echo ( $passed ? '  ok    ' : '  FAIL  ' ) . $what . "\n";
	if ( ! $passed ) {
		++$serv_failures;
	}
};

$serv_info = static function ( string $what ): void {
	echo "  info  {$what}\n";
};

$urls_file = $args[0] ?? '';

// ---------------------------------------------------------------------------------------
echo "TEC itself\n";

$serv_check( class_exists( 'Tribe__Events__Main' ), 'class Tribe__Events__Main exists (the plugin only boots when it does)' );
if ( defined( 'Tribe__Events__Main::VERSION' ) ) {
	$serv_info( 'The Events Calendar ' . Tribe__Events__Main::VERSION . ', WordPress ' . get_bloginfo( 'version' ) );
}
$serv_check( post_type_exists( 'tribe_events' ), 'post type tribe_events is registered' );

$type = get_post_type_object( 'tribe_events' );
$serv_check( $type && 'edit_tribe_events' === $type->cap->edit_posts, 'tribe_events uses the edit_tribe_events capability (default of serv_capability)' );
foreach ( [ 'administrator', 'editor' ] as $role_name ) {
	$role = get_role( $role_name );
	$serv_check( $role && $role->has_cap( 'edit_tribe_events' ), "role {$role_name} has edit_tribe_events" );
}
foreach ( [ 'author', 'contributor' ] as $role_name ) {
	$role = get_role( $role_name );
	$serv_info( "role {$role_name} " . ( $role && $role->has_cap( 'edit_tribe_events' ) ? 'has' : 'does not have' ) . ' edit_tribe_events' );
}

$serv_check( function_exists( 'tribe_get_start_date' ), 'function tribe_get_start_date() exists (event date in emails)' );

// The classic single-event template must still fire the hook the form is attached to.
$tec_dir   = WP_PLUGIN_DIR . '/the-events-calendar';
$hook_seen = false;
if ( is_dir( $tec_dir ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tec_dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		if ( 'php' === $file->getExtension() && str_contains( (string) file_get_contents( $file->getPathname() ), 'tribe_events_single_event_after_the_meta' ) ) {
			$hook_seen = true;
			$serv_info( 'hook fired in ' . substr( $file->getPathname(), strlen( $tec_dir ) + 1 ) );
			break;
		}
	}
}
$serv_check( $hook_seen, 'TEC templates still fire tribe_events_single_event_after_the_meta' );

// Block-editor events: TEC's block template includes single-event/content through its
// template class, which fires tribe_template_after_include:events/single-event/content.
$serv_check( is_file( $tec_dir . '/src/views/single-event/content.php' ), 'TEC block template part single-event/content.php exists' );
$serv_check( str_contains( (string) @file_get_contents( $tec_dir . '/common/src/Tribe/Template.php' ), 'tribe_template_after_include:{$hook_name}' ), 'TEC template class fires tribe_template_after_include:<template> actions' );

// ---------------------------------------------------------------------------------------
echo "Simple Event RSVP booted\n";

$serv_check( class_exists( 'SimpleEventRSVP\Frontend' ), 'plugin classes are loaded' );
$serv_check( false !== has_action( 'tribe_events_single_event_after_the_meta' ), 'form is hooked into the single-event template' );
$serv_check( false !== has_action( 'tribe_template_after_include:events/single-event/content' ), 'form is hooked into the block single-event template' );
global $wpdb;
$table = $wpdb->prefix . 'serv_attendees';
$serv_check( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'attendee table was created on activation' );
$serv_check( in_array( 'queued_at', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ), true ), 'attendee table has the current schema' );

// ---------------------------------------------------------------------------------------
echo "Events created through TEC's API\n";

$start = gmdate( 'Y-m-d', strtotime( '+14 days' ) );
// TEC's current API (tribe_events() ORM) first: it also fills TEC's own tables
// (wp_tec_occurrences), which all event queries now join. tribe_create_event() is the
// older API and is only used if the ORM is missing.
$make = static function ( string $title, string $content ) use ( $start, $serv_info ): int {
	if ( function_exists( 'tribe_events' ) ) {
		$post = tribe_events()->set_args(
			[
				'title'      => $title,
				'content'    => $content,
				'status'     => 'publish',
				'all_day'    => true,
				'start_date' => $start . ' 00:00:00',
				'end_date'   => $start . ' 23:59:59',
				'timezone'   => 'UTC',
			]
		)->create();
		if ( $post instanceof WP_Post ) {
			return $post->ID;
		}
		$serv_info( 'tribe_events()->create() failed, trying tribe_create_event()' );
	}
	if ( function_exists( 'tribe_create_event' ) ) {
		return (int) tribe_create_event(
			[
				'post_title'     => $title,
				'post_content'   => $content,
				'post_status'    => 'publish',
				'EventAllDay'    => 'yes',
				'EventStartDate' => $start,
				'EventEndDate'   => $start,
			]
		);
	}
	return 0;
};
$serv_check( function_exists( 'tribe_create_event' ) || function_exists( 'tribe_events' ), 'TEC event API is available (tribe_create_event or tribe_events)' );

$events = [
	'classic' => $make( 'RSVP compat: classic event', 'An event without blocks.' ),
	'blocks'  => $make( 'RSVP compat: block event', "<!-- wp:paragraph -->\n<p>An event made with the block editor.</p>\n<!-- /wp:paragraph -->" ),
];

$lines = [];
foreach ( $events as $kind => $id ) {
	$serv_check( $id > 0 && 'tribe_events' === get_post_type( $id ), "{$kind}: event created" );
	if ( $id <= 0 ) {
		continue;
	}
	$start_meta = (string) get_post_meta( $id, '_EventStartDate', true );
	$end_utc    = (string) get_post_meta( $id, '_EventEndDateUTC', true );
	$serv_check( '' !== $start_meta && false !== strtotime( $start_meta ), "{$kind}: _EventStartDate is set ({$start_meta})" );
	$serv_check( '' !== $end_utc && strtotime( $end_utc . ' UTC' ) > time(), "{$kind}: _EventEndDateUTC is set and in the future ({$end_utc})" );
	$date = function_exists( 'tribe_get_start_date' ) ? wp_strip_all_tags( (string) tribe_get_start_date( $id, true ) ) : '';
	$serv_check( '' !== trim( $date ), "{$kind}: tribe_get_start_date() returns a date ({$date})" );
	$occ_table = $wpdb->prefix . 'tec_occurrences';
	if ( $occ_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $occ_table ) ) ) {
		$occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$occ_table} WHERE post_id = %d", $id ) );
		$serv_check( $occ > 0, "{$kind}: TEC stored an occurrence ({$occ}); TEC's event queries need it" );
	}

	update_post_meta( $id, '_serv_enabled', '1' );
	update_post_meta( $id, '_serv_capacity', 5 );
	update_post_meta( $id, '_serv_waitlist', '1' );
	update_post_meta( $id, '_serv_max_qty', 3 );

	$s = SimpleEventRSVP\EventSettings::get( $id );
	$serv_check( 'open' === SimpleEventRSVP\EventSettings::window_state( $id, $s ), "{$kind}: RSVP window is open (uses TEC's end date)" );

	$html = do_shortcode( '[event_rsvp id="' . $id . '"]' );
	$serv_check( str_contains( $html, 'serv-rsvp__form' ), "{$kind}: [event_rsvp] renders the form" );

	$lines[] = $kind . ' ' . get_permalink( $id ) . ' ' . $id;
}

// Admin attendee screen: the event list query (with tribe_suppress_query_filters and
// ordering by _EventStartDate) must still find the events.
wp_set_current_user( 1 );
$list = new ReflectionMethod( SimpleEventRSVP\Admin::class, 'rsvp_events' );
$list->setAccessible( true );
$listed = wp_list_pluck( (array) $list->invoke( null ), 'ID' );
$serv_check( ! array_diff( array_filter( $events ), $listed ), 'admin event list finds RSVP-enabled events' );
if ( array_diff( array_filter( $events ), $listed ) ) {
	// Diagnostics: the same query in variants, to see which part TEC changes.
	$base = [
		'post_type'                    => 'tribe_events',
		'post_status'                  => [ 'publish', 'future', 'draft', 'pending', 'private' ],
		'numberposts'                  => 500,
		'tribe_suppress_query_filters' => true,
		'meta_query'                   => [
			'enabled' => [ 'key' => '_serv_enabled', 'value' => '1' ],
			'start'   => [ 'key' => '_EventStartDate', 'compare' => 'EXISTS' ],
		],
		'orderby'                      => [ 'start' => 'DESC' ],
	];
	$variants = [
		'as used by the plugin'          => $base,
		'without tribe_suppress_...'     => array_diff_key( $base, [ 'tribe_suppress_query_filters' => 1 ] ),
		'without orderby'                => array_diff_key( $base, [ 'orderby' => 1 ] ),
		'only _serv_enabled meta'        => array_merge( array_diff_key( $base, [ 'orderby' => 1 ] ), [ 'meta_query' => [ [ 'key' => '_serv_enabled', 'value' => '1' ] ] ] ),
		'suppress_filters false'         => array_merge( $base, [ 'suppress_filters' => false ] ),
		'all tribe_events, no meta'      => [ 'post_type' => 'tribe_events', 'post_status' => 'any', 'numberposts' => 500 ],
	];
	foreach ( $variants as $label => $q ) {
		$serv_info( sprintf( '%-30s -> %s', $label, implode( ',', wp_list_pluck( get_posts( $q ), 'ID' ) ) ?: '(none)' ) );
	}
	$wpq = new WP_Query( array_merge( $base, [ 'posts_per_page' => 500, 'suppress_filters' => true ] ) );
	$serv_info( 'SQL: ' . preg_replace( '/\s+/', ' ', (string) $wpq->request ) );
	$serv_info( 'expected IDs: ' . implode( ',', array_filter( $events ) ) . '; meta _serv_enabled: ' . implode( ',', array_map( static fn( $id ) => var_export( get_post_meta( $id, '_serv_enabled', true ), true ), array_filter( $events ) ) ) );
}

if ( '' !== $urls_file ) {
	file_put_contents( $urls_file, implode( "\n", $lines ) . "\n" );
}

echo $serv_failures ? "\n{$serv_failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit( $serv_failures ? 1 : 0 );
