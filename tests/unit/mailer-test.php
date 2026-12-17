<?php
/**
 * HTML layout and plain-text version of the emails.
 */

declare(strict_types=1);

namespace SimpleEventRSVP;

require __DIR__ . '/../lib.php';
require __DIR__ . '/../stubs.php';
require __DIR__ . '/../../includes/class-mailer.php';

const CANCEL = 'https://example.com/event/?serv_manage=abc&serv_cancel=1#serv-rsvp';

test(
	'paragraphs and line breaks become HTML',
	static function (): void {
		$html = Mailer::html( "Hi Alex,\n\nDate: today\nPrice: free", 'Subject' );
		check( str_contains( $html, '<p style="margin:0 0 16px">Hi Alex,</p>' ) );
		check( str_contains( $html, 'Date: today<br />' . "\n" . 'Price: free</p>' ) );
		check( str_contains( $html, '<title>Subject</title>' ) );
		check( str_contains( $html, 'Example &amp; Co' ), 'site name is escaped' );
	}
);

test(
	'visitor input in placeholders is escaped',
	static function (): void {
		$html = Mailer::html( Mailer::fill( 'Name: <strong>{name}</strong>', [ '{name}' => '<script>alert(1)</script> & "x"' ] ) );
		check( str_contains( $html, 'Name: <strong>&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;</strong>' ) );
		check( ! str_contains( $html, '<script>' ) );
	}
);

test(
	'formatting from the editor is kept; tags that are not allowed are removed',
	static function (): void {
		$html = Mailer::content( '<em>Hi</em> <span style="color: #e03e2d;">red</span> <img src="x"><table><tr><td>t</td></tr></table>' );
		check( str_contains( $html, '<em>Hi</em> <span style="color: #e03e2d;">red</span>' ) );
		check( ! str_contains( $html, '<img' ) && ! str_contains( $html, '<td' ) );
	}
);

test(
	'the editor\'s own style wins over the layout style',
	static function (): void {
		$html = Mailer::html( '<p style="text-align: center;">centered</p>' );
		check( str_contains( $html, '<p style="margin:0 0 16px;text-align: center;">centered</p>' ) );
	}
);

test(
	'URLs become links; trailing punctuation stays outside',
	static function (): void {
		$html = Mailer::html( Mailer::fill( "Cancel here:\n{cancel_link}\nSee https://example.com/x.", [ '{cancel_link}' => CANCEL ] ) );
		check( str_contains( $html, '<a href="https://example.com/event/?serv_manage=abc&amp;serv_cancel=1#serv-rsvp"' ) );
		check( str_contains( $html, '>https://example.com/x</a>.' ) );
	}
);

test(
	'existing links are not linked again and get the accent color',
	static function (): void {
		$html = Mailer::html( '<a href="https://example.com/">https://example.com/</a>' );
		check_same( 1, substr_count( $html, '<a ' ) );
		check( str_contains( $html, '<a href="https://example.com/" style="color:#2271b1;word-break:break-all">' ) );
	}
);

test(
	'a link to a placeholder works, also when the link dialog added http://',
	static function (): void {
		foreach ( [ '{cancel_link}', 'http://{cancel_link}', 'https://%7Bcancel_link%7D' ] as $href ) {
			$body = Mailer::fill( '<a href="' . $href . '">Cancel</a>', [ '{cancel_link}' => CANCEL ] );
			check_same( '<a href="https://example.com/event/?serv_manage=abc&amp;serv_cancel=1#serv-rsvp">Cancel</a>', $body, $href );
		}
	}
);

test(
	'a quote cannot break out of the link',
	static function (): void {
		$html = Mailer::html( 'https://example.com/"onmouseover="x' );
		check( ! preg_match( '~<[^>]*onmouseover~', $html ) );
	}
);

test(
	'plain-text version: links with their address, lists, no tags or entities',
	static function (): void {
		$html = Mailer::content( Mailer::fill( "Hi <strong>{name}</strong>,\n\n<a href=\"{cancel_link}\">Cancel</a>\n\n<ul>\n<li>one</li>\n<li>two</li>\n</ul>", [ '{name}' => 'Tom & "Jerry"', '{cancel_link}' => CANCEL ] ) );
		check_same( "Hi Tom & \"Jerry\",\n\nCancel (" . CANCEL . ")\n\n- one\n- two", Mailer::to_text( $html ) );
	}
);

test(
	'plain-text version of a plain template is unchanged',
	static function (): void {
		$text = "Hi Alex,\n\nDate: today\nCancel:\n" . CANCEL . "\n\nBest regards\nExample";
		check_same( $text, Mailer::to_text( Mailer::content( Mailer::fill( $text, [] ) ) ) );
	}
);
