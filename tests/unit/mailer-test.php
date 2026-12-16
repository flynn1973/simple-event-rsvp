<?php
/**
 * HTML layout of the emails.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/../../includes/class-mailer.php';

test(
	'paragraphs and line breaks become HTML',
	static function (): void {
		$html = Mailer::html( "Hi Alex,\n\nDate: today\nPrice: free", 'Subject' );
		check( str_contains( $html, '<p style="margin:0 0 16px">Hi Alex,</p>' ) );
		check( str_contains( $html, 'Date: today<br>' . "\n" . 'Price: free</p>' ) );
		check( str_contains( $html, '<title>Subject</title>' ) );
		check( str_contains( $html, 'Example &amp; Co' ), 'site name is escaped' );
	}
);

test(
	'visitor input is escaped',
	static function (): void {
		$html = Mailer::html( 'Name: <script>alert(1)</script> & "x"' );
		check( str_contains( $html, 'Name: &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;' ) );
		check( ! str_contains( $html, '<script>' ) );
	}
);

test(
	'URLs become links; trailing punctuation stays outside',
	static function (): void {
		$html = Mailer::html( "Cancel here:\nhttps://example.com/event/?serv_manage=abc&serv_cancel=1#serv-rsvp\nSee https://example.com/x." );
		check( str_contains( $html, '<a href="https://example.com/event/?serv_manage=abc&amp;serv_cancel=1#serv-rsvp"' ) );
		check( str_contains( $html, '>https://example.com/x</a>.' ) );
	}
);

test(
	'a quote cannot break out of the link',
	static function (): void {
		$html = Mailer::html( 'https://example.com/"onmouseover="x' );
		check( ! str_contains( $html, '"onmouseover' ) );
	}
);
