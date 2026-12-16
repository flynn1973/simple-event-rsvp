<?php
/**
 * Per-event settings: custom field definitions and the RSVP window.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/../../includes/class-event-settings.php';
require __DIR__ . '/../../includes/class-rate-limit.php';

test(
	'field lines are parsed into label, type, options and required',
	static function (): void {
		$f = EventSettings::parse_fields( "Phone | text | required\nDiet | select:None, Vegan ,\nComments | textarea\nI agree | checkbox | Required\nOdd | unknown" );
		check_same( [ 'Phone', 'Diet', 'Comments', 'I agree', 'Odd' ], array_column( $f, 'label' ) );
		check_same( [ 'text', 'select', 'textarea', 'checkbox', 'text' ], array_column( $f, 'type' ) );
		check_same( [ 'None', 'Vegan' ], $f[1]['options'] );
		check_same( [ true, false, false, true, false ], array_column( $f, 'required' ) );
	}
);

test(
	'blank lines and empty labels are ignored; empty select becomes text',
	static function (): void {
		$f = EventSettings::parse_fields( "\n  \n | text\nX | select:\n" );
		check_same( [ 'X' ], array_column( $f, 'label' ) );
		check_same( 'text', $f[0]['type'] );
	}
);

test(
	'duplicate labels are made unique so answers do not overwrite each other',
	static function (): void {
		$f = EventSettings::parse_fields( "Phone\nphone | textarea\nPhone" );
		check_same( [ 'Phone', 'phone (2)', 'Phone (3)' ], array_column( $f, 'label' ) );
	}
);

test(
	'info lines are text, never required, and do not make field labels unique',
	static function (): void {
		$f = EventSettings::parse_fields( "Phone\nPhone | INFO | required\nPlease bring a cup <b>now</b>. | info\nPhone" );
		check_same( [ 'Phone', 'Phone', 'Please bring a cup now.', 'Phone (2)' ], array_column( $f, 'label' ) );
		check_same( [ 'text', 'info', 'info', 'text' ], array_column( $f, 'type' ) );
		check_same( [ false, false, false, false ], array_column( $f, 'required' ) );
	}
);

test(
	'RSVP window: not yet open, open, closed by date, closed by event end',
	static function (): void {
		$GLOBALS['__now'] = strtotime( '2026-06-01 12:00:00 UTC' );
		$s                = [ 'opens' => '2026-06-02T09:00', 'closes' => '' ];
		check_same( 'not_yet', EventSettings::window_state( 7, $s ) );
		$s = [ 'opens' => '2026-05-01T09:00', 'closes' => '2026-07-01T00:00' ];
		check_same( 'open', EventSettings::window_state( 7, $s ) );
		$s = [ 'opens' => '', 'closes' => '2026-06-01T11:59' ];
		check_same( 'closed', EventSettings::window_state( 7, $s ) );
		set_meta( 8, [ '_EventEndDateUTC' => '2000-01-01 00:00:00' ] );
		check_same( 'closed', EventSettings::window_state( 8, [ 'opens' => '', 'closes' => '' ] ) );
	}
);

test(
	'price input is normalised; empty, zero and junk mean free',
	static function (): void {
		check_same( '12.50', EventSettings::parse_price( '12,50' ) );
		check_same( '12.50', EventSettings::parse_price( '12.5' ) );
		check_same( '1200.00', EventSettings::parse_price( '1.200' ) );
		check_same( '1234.56', EventSettings::parse_price( '1.234,56' ) );
		check_same( '8.00', EventSettings::parse_price( '€ 8' ) );
		foreach ( [ '', '0', '0,00', '-5', 'abc' ] as $free ) {
			check_same( '', EventSettings::parse_price( $free ) );
		}
	}
);

test(
	'price label uses the configured currency and shows free for no price',
	static function (): void {
		check_same( 'free', EventSettings::price_label( '' ) );
		check_same( 'free', EventSettings::price_label( '0' ) );
		check_same( '12 €', EventSettings::price_label( '12.00' ) );
		update_option( 'serv_settings', [ 'currency' => 'CHF' ] );
		check_same( '12,50 CHF', EventSettings::price_label( '12.50' ) );
		update_option( 'serv_settings', [ 'currency' => '  ' ] );
		check_same( '€', EventSettings::currency() );
	}
);

test(
	'date and 24-hour time fields are joined; invalid input is dropped',
	static function (): void {
		check_same( '2026-06-02T18:30', EventSettings::join_local( '2026-06-02', '18:30', '00:00' ) );
		check_same( '2026-06-02T09:05', EventSettings::join_local( '2026-06-02', '9:5', '00:00' ) );
		check_same( '2026-06-02T09:30', EventSettings::join_local( '2026-06-02', '0930', '00:00' ) );
		check_same( '2026-06-02T07:00', EventSettings::join_local( '2026-06-02', '7', '00:00' ) );
		check_same( '2026-06-02T23:59', EventSettings::join_local( '2026-06-02', '', '23:59' ) );
		check_same( '', EventSettings::join_local( '', '18:30', '00:00' ) );
		check_same( '', EventSettings::join_local( '2026-06-02', '25:00', '00:00' ) );
		check_same( '', EventSettings::join_local( '2026-06-02', '6 pm', '00:00' ) );
		check_same( '', EventSettings::join_local( '2026-02-30', '10:00', '00:00' ) );
	}
);

test(
	'registration closes the set number of hours before the event starts',
	static function (): void {
		set_meta( 9, [ '_EventStartDateUTC' => '2026-06-03 18:00:00' ] );
		$s                = [ 'opens' => '', 'closes' => '', 'close_hours' => 24 ];
		$GLOBALS['__now'] = strtotime( '2026-06-02 17:59:00 UTC' );
		check_same( 'open', EventSettings::window_state( 9, $s ) );
		$GLOBALS['__now'] = strtotime( '2026-06-02 18:00:00 UTC' );
		check_same( 'closed', EventSettings::window_state( 9, $s ) );
		$s['close_hours'] = 0;
		check_same( 'open', EventSettings::window_state( 9, $s ) );
		// An earlier closing date still wins.
		$s = [ 'opens' => '', 'closes' => '2026-06-01T12:00', 'close_hours' => 2 ];
		check_same( 'closed', EventSettings::window_state( 9, $s ) );
	}
);
