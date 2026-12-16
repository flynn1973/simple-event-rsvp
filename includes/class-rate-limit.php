<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Limits registration attempts per visitor IP address (spam protection).
 * Only a hash of the address is kept, in a transient that expires with the time window.
 */
final class RateLimit {

	public const OPTION = 'serv_settings';

	/** @return array{max:int,window:int,proxy:bool} window in minutes; max 0 = off */
	public static function settings(): array {
		$o = get_option( self::OPTION, [] );
		$o = is_array( $o ) ? $o : [];
		return apply_filters(
			'serv_rate_limit_settings',
			[
				'max'    => isset( $o['rate_max'] ) ? max( 0, (int) $o['rate_max'] ) : 5,
				'window' => isset( $o['rate_window'] ) ? max( 1, (int) $o['rate_window'] ) : 10,
				'proxy'  => ! empty( $o['proxy'] ),
			]
		);
	}

	/**
	 * Count one registration attempt from the current visitor.
	 * Returns false when the visitor has used up the allowed attempts.
	 */
	public static function hit(): bool {
		$s = self::settings();
		if ( 0 === $s['max'] || current_user_can( Admin::capability() ) ) {
			return true;
		}
		$bucket = self::bucket( self::client_ip( $s['proxy'] ) );
		if ( '' === $bucket ) {
			return true;
		}

		$key    = 'serv_rl_' . substr( wp_hash( $bucket ), 0, 24 );
		$window = $s['window'] * MINUTE_IN_SECONDS;
		$now    = time();
		$data   = get_transient( $key );
		if ( ! is_array( $data ) || $now - (int) ( $data['start'] ?? 0 ) >= $window ) {
			$data = [
				'start' => $now,
				'count' => 0,
			];
		}
		if ( (int) $data['count'] >= $s['max'] ) {
			return false;
		}
		++$data['count'];
		set_transient( $key, $data, max( 1, $window - ( $now - (int) $data['start'] ) ) );
		return true;
	}

	/**
	 * Visitor IP. Behind a reverse proxy or CDN, REMOTE_ADDR is the proxy's address, so the
	 * forwarded header is used instead. Only enable that when the site really sits behind
	 * one, because visitors can fake these headers otherwise.
	 */
	public static function client_ip( bool $behind_proxy ): string {
		$candidates = [];
		if ( $behind_proxy ) {
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
				$candidates[] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
			}
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$first        = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) )[0];
				$candidates[] = trim( $first );
			}
			if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
				$candidates[] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) );
			}
		}
		$candidates[] = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		foreach ( $candidates as $ip ) {
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return (string) apply_filters( 'serv_client_ip', $ip );
			}
		}
		return '';
	}

	/** IPv4 address as is; IPv6 by its /64 network (one connection usually gets a whole /64). */
	private static function bucket( string $ip ): string {
		if ( '' === $ip ) {
			return '';
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			return false !== $packed ? bin2hex( substr( $packed, 0, 8 ) ) . '::/64' : $ip;
		}
		return $ip;
	}
}
