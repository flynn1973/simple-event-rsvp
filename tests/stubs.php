<?php
/**
 * Minimal stand-ins for the WordPress functions the tested classes call.
 * Behaviour is simplified to what the tests need.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
}
const ARRAY_A           = 'ARRAY_A';
const MINUTE_IN_SECONDS = 60;
const HOUR_IN_SECONDS   = 3600;
const DAY_IN_SECONDS    = 86400;
const WEEK_IN_SECONDS   = 604800;

$GLOBALS['__meta']    = [];   // [post_id][key] => value
$GLOBALS['__options'] = [];
$GLOBALS['__filters'] = [];   // hook => callable
$GLOBALS['__now']     = null; // fixed "now" (unix time) for current_time()

function add_action( ...$args ): void {}
function add_filter( string $hook, callable $fn ): void {
	$GLOBALS['__filters'][ $hook ] = $fn;
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	return isset( $GLOBALS['__filters'][ $hook ] ) ? ( $GLOBALS['__filters'][ $hook ] )( $value, ...$args ) : $value;
}
function remove_all_filters(): void {
	$GLOBALS['__filters'] = [];
}

function __( string $text, string $domain = '' ): string {
	return $text;
}
function _n( string $single, string $plural, int $n, string $domain = '' ): string {
	return 1 === $n ? $single : $plural;
}

$GLOBALS['__meta_multi'] = []; // [post_id][key] => list of values (non-single meta)

function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
	if ( ! $single ) {
		return $GLOBALS['__meta_multi'][ $id ][ $key ] ?? [];
	}
	return $GLOBALS['__meta'][ $id ][ $key ] ?? '';
}
function add_post_meta( int $id, string $key, mixed $value ): int {
	$GLOBALS['__meta_multi'][ $id ][ $key ][] = $value;
	return count( $GLOBALS['__meta_multi'][ $id ][ $key ] );
}
function update_post_meta( int $id, string $key, mixed $value, mixed $prev = '' ): bool {
	foreach ( $GLOBALS['__meta_multi'][ $id ][ $key ] ?? [] as $i => $v ) {
		if ( '' === $prev || $v === $prev ) {
			$GLOBALS['__meta_multi'][ $id ][ $key ][ $i ] = $value;
			return true;
		}
	}
	return false;
}
function set_meta( int $id, array $values ): void {
	foreach ( $values as $k => $v ) {
		$GLOBALS['__meta'][ $id ][ $k ] = $v;
	}
}

function get_option( string $key, mixed $default = false ): mixed {
	return $GLOBALS['__options'][ $key ] ?? $default;
}
function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
	$GLOBALS['__options'][ $key ] = $value;
	return true;
}
function add_option( string $key, mixed $value, string $deprecated = '', mixed $autoload = null ): bool {
	if ( isset( $GLOBALS['__options'][ $key ] ) ) {
		return false;
	}
	$GLOBALS['__options'][ $key ] = $value;
	return true;
}
function delete_option( string $key ): bool {
	unset( $GLOBALS['__options'][ $key ] );
	return true;
}

function number_format_i18n( float $n, int $decimals = 0 ): string {
	return number_format( $n, $decimals, ',', '.' ); // German style, so tests see the locale applied.
}
function esc_html( string $s ): string {
	return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( string $s ): string {
	return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
}
function get_bloginfo( string $show = '' ): string {
	return 'Example & Co';
}
function wp_specialchars_decode( string $s, int $flags = ENT_NOQUOTES ): string {
	return htmlspecialchars_decode( $s, $flags );
}
function sanitize_text_field( string $s ): string {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $s ) ) ?? '' );
}
function is_email( string $email ): bool {
	return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
}
function wp_json_encode( mixed $data ): string|false {
	return json_encode( $data );
}
function current_time( string $type, bool $gmt = false ): string {
	return gmdate( 'Y-m-d H:i:s', $GLOBALS['__now'] ?? time() );
}
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( 'UTC' );
}
function current_datetime(): DateTimeImmutable {
	return ( new DateTimeImmutable( '@' . ( $GLOBALS['__now'] ?? time() ) ) )->setTimezone( wp_timezone() );
}
function get_current_user_id(): int {
	return 1;
}
function wp_doing_cron(): bool {
	return true;
}
function wp_strip_all_tags( string $s ): string {
	return trim( strip_tags( $s ) );
}
/** Simplified: blank lines → paragraphs, single line breaks → <br />; blocks that are already tags stay as they are. */
function wpautop( string $s ): string {
	$out = '';
	foreach ( preg_split( "/\n{2,}/", trim( $s ) ) ?: [] as $p ) {
		$out .= preg_match( '~^<(p|ul|ol|h[2-4]|blockquote|div)[\s>]~', $p ) ? $p . "\n" : '<p>' . str_replace( "\n", "<br />\n", $p ) . "</p>\n";
	}
	return $out;
}
/** Simplified: keeps the allowed tags (with their attributes), removes all others. */
function wp_kses( string $s, array $allowed ): string {
	return strip_tags( $s, array_keys( $allowed ) );
}
