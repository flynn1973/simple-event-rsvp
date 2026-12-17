<?php
/**
 * Plugin Name:       Simple Event RSVP
 * Plugin URI:        https://github.com/flynn1973/simple-event-rsvp
 * Description:       RSVPs for The Events Calendar: capacity, waitlist, extra attendee fields, email confirmation, attendee list and CSV export.
 * Version:           1.9.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  the-events-calendar
 * Author:            flynn1973
 * Author URI:        https://github.com/flynn1973
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-event-rsvp
 * Domain Path:       /languages
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

const VERSION    = '1.9.0';
const DB_VERSION = '3';
const FILE       = __FILE__;

/**
 * Oldest The Events Calendar this plugin works with. Checked by the "TEC compatibility"
 * workflow, which also runs against this version.
 */
const MIN_TEC_VERSION = '6.0.2';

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

/** Why The Events Calendar can't be used (missing or too old), or '' when it can. */
function tec_problem(): string {
	if ( ! class_exists( 'Tribe__Events__Main' ) ) {
		return __( 'Simple Event RSVP needs The Events Calendar to be installed and active.', 'simple-event-rsvp' );
	}
	$installed = defined( 'Tribe__Events__Main::VERSION' ) ? (string) \Tribe__Events__Main::VERSION : '0';
	if ( version_compare( $installed, MIN_TEC_VERSION, '<' ) ) {
		return sprintf(
			/* translators: 1: oldest supported version, 2: installed version */
			__( 'Simple Event RSVP needs The Events Calendar %1$s or newer (installed: %2$s). Please update The Events Calendar.', 'simple-event-rsvp' ),
			MIN_TEC_VERSION,
			$installed
		);
	}
	return '';
}

register_activation_hook(
	__FILE__,
	static function (): void {
		// WordPress itself makes sure TEC is active ("Requires Plugins"), but not which version.
		if ( class_exists( 'Tribe__Events__Main' ) && '' !== tec_problem() ) {
			wp_die( esc_html( tec_problem() ), esc_html__( 'Plugin could not be activated', 'simple-event-rsvp' ), [ 'back_link' => true ] );
		}
		DB::install();
	}
);

// Bundled translations (languages/simple-event-rsvp-{locale}.mo). Files in
// wp-content/languages/plugins/ (including WordPress.org language packs) take
// precedence, so they can be overridden. Without this call the bundled German would
// only be used once language packs exist on translate.wordpress.org.
add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'simple-event-rsvp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- loads the bundled translations, see above.
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( '' !== tec_problem() ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' . esc_html( tec_problem() ) . '</p></div>';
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
