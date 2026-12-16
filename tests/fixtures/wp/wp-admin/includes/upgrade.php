<?php
/**
 * Test stand-in for WordPress's dbDelta(): creates the table if it doesn't exist and adds
 * missing columns (enough to test the plugin's install and upgrade).
 */

declare(strict_types=1);

function dbDelta( string $sql ): array {
	global $wpdb;
	if ( ! preg_match( '/CREATE TABLE\s+(\S+)\s*\((.*)\)\s*[^)]*;?\s*$/is', $sql, $m ) ) {
		throw new RuntimeException( 'dbDelta stub: unexpected SQL' );
	}
	[ , $table, $body ] = $m;
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( null === $exists ) {
		$wpdb->query( $sql );
		return [ "Created table {$table}" ];
	}
	$have = array_column( $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ), 'Field' );
	$done = [];
	foreach ( preg_split( '/,\s*\n/', trim( $body ) ) as $line ) {
		$line = trim( $line );
		if ( preg_match( '/^(PRIMARY|UNIQUE|KEY|INDEX)\b/i', $line ) || ! preg_match( '/^(\w+)\s/', $line, $c ) ) {
			continue;
		}
		if ( ! in_array( $c[1], $have, true ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN {$line}" );
			$done[] = "Added column {$c[1]}";
		}
	}
	return $done;
}
