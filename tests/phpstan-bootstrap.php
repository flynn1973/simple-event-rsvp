<?php
/**
 * Declarations PHPStan needs that the WordPress stubs don't provide: the plugin's own
 * constants and the few optional functions from other plugins it calls (all guarded by
 * function_exists() at runtime).
 */

namespace SimpleEventRSVP {
	const VERSION    = '0';
	const DB_VERSION = '0';
	const FILE       = __FILE__;
}

namespace {
	if ( ! function_exists( 'tribe_get_start_date' ) ) {
		/** The Events Calendar. */
		function tribe_get_start_date( mixed $event = null, bool $display_time = true, string $date_format = '', mixed $timezone = null ): string|null {
			return null;
		}
	}
	if ( ! function_exists( 'as_enqueue_async_action' ) ) {
		/** Action Scheduler. */
		function as_enqueue_async_action( string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10 ): int {
			return 0;
		}
	}
	if ( ! function_exists( 'as_has_scheduled_action' ) ) {
		/** Action Scheduler. */
		function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
			return false;
		}
	}
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		/** Action Scheduler. */
		function as_unschedule_all_actions( string $hook, array $args = [], string $group = '' ): void {}
	}
}
