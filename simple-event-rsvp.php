<?php
/**
 * Plugin Name:       Simple Event RSVP
 * Description:       RSVPs for The Events Calendar: capacity limits, waitlist, custom attendee fields, attendee admin and CSV export.
 * Version:           1.4.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  the-events-calendar
 * Author:            In-house
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-event-rsvp
 * Domain Path:       /languages
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

const VERSION    = '1.4.1';
const DB_VERSION = '1';
const FILE       = __FILE__;

require_once __DIR__ . '/includes/class-db.php';
require_once __DIR__ . '/includes/class-event-settings.php';
require_once __DIR__ . '/includes/class-rsvp.php';
require_once __DIR__ . '/includes/class-mailer.php';
require_once __DIR__ . '/includes/class-broadcast.php';
require_once __DIR__ . '/includes/class-frontend.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-rate-limit.php';
require_once __DIR__ . '/includes/class-privacy.php';

register_activation_hook( __FILE__, [ DB::class, 'install' ] );

// Bundled translations (languages/simple-event-rsvp-{locale}.mo). Files in
// wp-content/languages/plugins/ take precedence, so they can be overridden.
add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'simple-event-rsvp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'Tribe__Events__Main' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Simple Event RSVP needs The Events Calendar to be installed and active.', 'simple-event-rsvp' ) . '</p></div>';
				}
			);
			return;
		}

		DB::maybe_upgrade();
		EventSettings::boot();
		( new Frontend() )->boot();
		( new Admin() )->boot();
		Settings::boot();
		Broadcast::boot();
		Privacy::boot();
	},
	20
);
