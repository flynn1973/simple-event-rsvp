<?php
/**
 * Sender name and address from RSVP Settings.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/../../includes/class-rate-limit.php';
require __DIR__ . '/../../includes/class-mailer.php';

test(
	'no sender set: both empty, so WordPress defaults apply',
	static function (): void {
		delete_option( 'serv_settings' );
		check_same( [ 'name' => '', 'email' => '' ], Mailer::sender() );
	}
);

test(
	'saved sender is returned',
	static function (): void {
		update_option( 'serv_settings', [ 'from_name' => 'Kulturverein', 'from_email' => 'events@example.com' ] );
		check_same( [ 'name' => 'Kulturverein', 'email' => 'events@example.com' ], Mailer::sender() );
	}
);

test(
	'invalid address is ignored; the name cannot inject headers',
	static function (): void {
		update_option( 'serv_settings', [ 'from_name' => "Evil\r\nBcc: x@example.com <\"a\">", 'from_email' => 'not-an-email' ] );
		$s = Mailer::sender();
		check_same( '', $s['email'] );
		check( ! str_contains( $s['name'], "\n" ) && ! str_contains( $s['name'], "\r" ) );
		check( ! str_contains( $s['name'], '<' ) && ! str_contains( $s['name'], '"' ) );
	}
);
