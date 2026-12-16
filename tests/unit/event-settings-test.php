<?php
/**
 * Per-event settings: custom field definitions and the RSVP window.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/../../includes/class-event-settings.php';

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
