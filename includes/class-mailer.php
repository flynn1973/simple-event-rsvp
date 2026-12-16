<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Emails built from editable plain-text templates (Events → RSVP Settings), sent as
 * HTML with the plain text as the alternative part.
 * Emails are always written in the site language, even when an admin using
 * another dashboard language triggers them.
 */
final class Mailer {

	public const OPTION    = 'serv_email_templates';
	public const TEMPLATES = [ 'confirm', 'going', 'waitlist', 'promoted', 'cancelled', 'reminder', 'organizer' ];

	/*
	 * ---------------------------------------------------------------------
	 * Templates
	 * ---------------------------------------------------------------------
	 */

	/** @return array<string,array{0:string,1:string}> key => [title, when it is sent] */
	public static function template_info(): array {
		return [
			'confirm'   => [ __( 'Confirm your email address', 'simple-event-rsvp' ), __( 'Sent right after the form is submitted. The registration only counts once the link in this email is used.', 'simple-event-rsvp' ) ],
			'going'     => [ __( 'Registration confirmed', 'simple-event-rsvp' ), __( 'Sent when someone registers and gets a spot.', 'simple-event-rsvp' ) ],
			'waitlist'  => [ __( 'Added to the waitlist', 'simple-event-rsvp' ), __( 'Sent when someone registers while the event is full.', 'simple-event-rsvp' ) ],
			'promoted'  => [ __( 'Moved up from the waitlist', 'simple-event-rsvp' ), __( 'Sent when a spot opens up and someone moves up from the waitlist.', 'simple-event-rsvp' ) ],
			'cancelled' => [ __( 'Registration cancelled', 'simple-event-rsvp' ), __( 'Sent when an attendee cancels with the cancel link.', 'simple-event-rsvp' ) ],
			'reminder'  => [ __( 'Already registered', 'simple-event-rsvp' ), __( 'Sent when someone registers again with an email address that is already registered.', 'simple-event-rsvp' ) ],
			'organizer' => [ __( 'Organizer notification', 'simple-event-rsvp' ), __( "Sent to the event's organizer address (if set) on every new, changed or cancelled registration.", 'simple-event-rsvp' ) ],
		];
	}

	/** @return array{subject:string,body:string} */
	public static function default_template( string $key ): array {
		$closing = __( "Best regards\n{site}", 'simple-event-rsvp' );
		$links   = __( "Can't make it after all? Cancel your registration here:\n{cancel_link}", 'simple-event-rsvp' );

		return match ( $key ) {
			// No {name} or {details} here: they come from whoever filled in the form, and this
			// email goes to an address that has not been verified yet.
			'confirm'   => [
				'subject' => __( '[{site}] Please confirm your registration: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hello,\n\nsomeone (hopefully you) used this email address to register for {event} ({date}), number of people: {people}.\n\nTo confirm the registration, open this link and click \"Confirm\":\n{confirm_link}\n\nThe link is valid for 24 hours. If you did not register, just ignore this email: nothing will happen.", 'simple-event-rsvp' ) . "\n\n" . $closing,
			],
			'going'     => [
				'subject' => __( '[{site}] Registration confirmed: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hi {name},\n\nthank you for registering for {event}.\n\nDate: {date}\nNumber of people: {people}\n{details}\nEvent page: {event_link}", 'simple-event-rsvp' ) . "\n\n" . $links . "\n\n" . $closing,
			],
			'waitlist'  => [
				'subject' => __( '[{site}] Waitlist: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hi {name},\n\nthank you for your interest in {event}. The event is currently fully booked, so we have put you on the waitlist (number of people: {people}).\n\nAs soon as a spot becomes available, you will move up automatically and we will let you know by email.\n\nDate: {date}\nEvent page: {event_link}\n\nNo longer interested? Leave the waitlist here:\n{cancel_link}", 'simple-event-rsvp' ) . "\n\n" . $closing,
			],
			'promoted'  => [
				'subject' => __( '[{site}] A spot opened up: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hi {name},\n\ngood news: a spot has become available and you have moved up from the waitlist. Your registration for {event} is now confirmed.\n\nDate: {date}\nNumber of people: {people}\nEvent page: {event_link}", 'simple-event-rsvp' ) . "\n\n" . $links . "\n\n" . $closing,
			],
			'cancelled' => [
				'subject' => __( '[{site}] Registration cancelled: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hi {name},\n\nyour registration for {event} ({date}) has been cancelled.\n\nIf you change your mind, you can register again on the event page while registration is open:\n{event_link}", 'simple-event-rsvp' ) . "\n\n" . $closing,
			],
			'reminder'  => [
				'subject' => __( '[{site}] Your registration: {event}', 'simple-event-rsvp' ),
				'body'    => __( "Hi {name},\n\nyou are already registered for {event} (status: {status}, number of people: {people}).", 'simple-event-rsvp' ) . "\n\n" . $links . "\n\n" . $closing,
			],
			'organizer' => [
				'subject' => __( '[{site}] {event}: {action} – {name}', 'simple-event-rsvp' ),
				'body'    => __( "{event} ({date}): {action}\n\nName: {name}\nEmail: {email}\nStatus: {status}\nNumber of people: {people}\n{details}\n{totals}\n\nAttendee list:\n{admin_link}", 'simple-event-rsvp' ),
			],
			default     => [
				'subject' => '',
				'body'    => '',
			],
		};
	}

	/** Saved template, or the default (in the current language) for empty parts. */
	public static function template( string $key ): array {
		$saved   = get_option( self::OPTION, [] );
		$saved   = is_array( $saved ) && isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ? $saved[ $key ] : [];
		$default = self::default_template( $key );
		return [
			'subject' => '' !== trim( (string) ( $saved['subject'] ?? '' ) ) ? (string) $saved['subject'] : $default['subject'],
			'body'    => '' !== trim( (string) ( $saved['body'] ?? '' ) ) ? (string) $saved['body'] : $default['body'],
		];
	}

	public static function is_customized( string $key ): bool {
		$saved = get_option( self::OPTION, [] );
		return is_array( $saved ) && ( ! empty( $saved[ $key ]['subject'] ) || ! empty( $saved[ $key ]['body'] ) );
	}

	/** @return array<string,string> placeholder => description */
	public static function placeholder_help(): array {
		return [
			'{name}'         => __( 'Attendee name', 'simple-event-rsvp' ),
			'{email}'        => __( 'Attendee email', 'simple-event-rsvp' ),
			'{people}'       => __( 'Number of people', 'simple-event-rsvp' ),
			'{status}'       => __( 'Registration status', 'simple-event-rsvp' ),
			'{details}'      => __( 'Answers to the extra fields, one per line', 'simple-event-rsvp' ),
			'{event}'        => __( 'Event title', 'simple-event-rsvp' ),
			'{date}'         => __( 'Event date and time', 'simple-event-rsvp' ),
			'{price}'        => __( 'Price per person, or "free"', 'simple-event-rsvp' ),
			'{event_link}'   => __( 'Event page', 'simple-event-rsvp' ),
			'{cancel_link}'  => __( 'Personal link to cancel the registration', 'simple-event-rsvp' ),
			'{site}'         => __( 'Site name', 'simple-event-rsvp' ),
			'{confirm_link}' => __( 'Confirmation email only: link to confirm the registration', 'simple-event-rsvp' ),
			'{action}'       => __( 'Organizer email only: what happened', 'simple-event-rsvp' ),
			'{totals}'       => __( 'Organizer email only: current totals', 'simple-event-rsvp' ),
			'{admin_link}'   => __( 'Organizer email only: link to the attendee list', 'simple-event-rsvp' ),
		];
	}

	/*
	 * ---------------------------------------------------------------------
	 * Links
	 * ---------------------------------------------------------------------
	 */

	/** Link to the "cancel your registration" confirmation box on the event page. */
	public static function cancel_url( array $a ): string {
		return add_query_arg(
			[
				'serv_manage' => $a['token'],
				'serv_cancel' => '1',
			],
			(string) get_permalink( $a['event_id'] )
		) . '#serv-rsvp';
	}

	/** Link to the "confirm your registration" box on the event page. */
	public static function confirm_url( int $event_id, string $key ): string {
		return add_query_arg( 'serv_confirm', $key, (string) get_permalink( $event_id ) ) . '#serv-rsvp';
	}

	/*
	 * ---------------------------------------------------------------------
	 * Public entry points
	 * ---------------------------------------------------------------------
	 */

	/** After registering: "going" or "waitlist" email. */
	public static function confirmation( array $a ): void {
		if ( in_array( $a['status'], [ 'going', 'waitlist' ], true ) ) {
			self::in_site_locale( static fn() => self::send_template( $a['status'], $a['email'], $a ) );
		}
	}

	public static function cancelled( array $a ): void {
		self::in_site_locale( static fn() => self::send_template( 'cancelled', $a['email'], $a ) );
	}

	public static function promoted( array $a ): void {
		self::in_site_locale( static fn() => self::send_template( 'promoted', $a['email'], $a ) );
	}

	public static function promoted_many( array $attendees ): void {
		foreach ( $attendees as $a ) {
			self::promoted( $a );
			self::organizer( $a, 'promoted' );
		}
	}

	/** Ask a new registrant to confirm their email address. $p is the pending registration. */
	public static function confirm_request( array $p, string $key ): bool {
		return (bool) self::in_site_locale(
			static fn() => self::send_template( 'confirm', $p['email'], $p, [ '{confirm_link}' => self::confirm_url( (int) $p['event_id'], $key ) ] )
		);
	}

	public static function reminder( array $a ): void {
		self::in_site_locale( static fn() => self::send_template( 'reminder', $a['email'], $a ) );
	}

	/** @param string $what One of: received, changed, cancelled, promoted. */
	public static function organizer( array $a, string $what ): void {
		$to = EventSettings::get( $a['event_id'] )['notify'];
		if ( '' === $to || ! is_email( $to ) ) {
			return;
		}
		self::in_site_locale(
			static function () use ( $a, $what, $to ) {
				$c   = DB::counts( $a['event_id'] );
				$cap = EventSettings::get( $a['event_id'] )['capacity'];
				return self::send_template(
					'organizer',
					$to,
					$a,
					[
						'{action}'     => match ( $what ) {
							'received'  => __( 'new registration', 'simple-event-rsvp' ),
							'changed'   => __( 'registration changed', 'simple-event-rsvp' ),
							'cancelled' => __( 'registration cancelled', 'simple-event-rsvp' ),
							'promoted'  => __( 'moved up from the waitlist', 'simple-event-rsvp' ),
							default     => $what,
						},
						/* translators: 1: going, 2: capacity, 3: waitlist */
						'{totals}'     => sprintf( __( 'Totals: %1$d going (capacity %2$s), %3$d on the waitlist.', 'simple-event-rsvp' ), $c['going'], $cap ? (string) $cap : '∞', $c['waitlist'] ),
						'{admin_link}' => Admin::page_url( $a['event_id'] ),
					]
				);
			}
		);
	}

	/** One organizer message ("Email attendees") to one attendee. */
	public static function broadcast( array $a, string $subject, string $message ): bool {
		return (bool) self::in_site_locale(
			static function () use ( $a, $subject, $message ) {
				$map = self::placeholders( $a );
				return self::send( $a['email'], '[' . self::site_name() . '] ' . strtr( $subject, $map ), strtr( $message, $map ) . "\n\n— " . self::site_name() );
			}
		);
	}

	/**
	 * Send a template to $to with sample data. $template overrides the saved one
	 * (used for "Send test" with unsaved changes).
	 */
	public static function test( string $key, string $to, ?array $template = null ): bool {
		return (bool) self::in_site_locale(
			static function () use ( $key, $to, $template ) {
				$sample = self::sample_attendee( $to );
				$extra  = [
					'{action}'       => __( 'new registration', 'simple-event-rsvp' ),
					/* translators: 1: going, 2: capacity, 3: waitlist */
					'{totals}'       => sprintf( __( 'Totals: %1$d going (capacity %2$s), %3$d on the waitlist.', 'simple-event-rsvp' ), 12, '50', 0 ),
					'{admin_link}'   => Admin::page_url( $sample['event_id'] ),
					'{confirm_link}' => home_url( '/' ),
				];
				return self::send_template( $key, $to, $sample, $extra, $template, '[TEST] ' );
			}
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Internals
	 * ---------------------------------------------------------------------
	 */

	private static function send_template( string $key, string $to, array $a, array $extra = [], ?array $template = null, string $prefix = '' ): bool {
		$t   = $template ?? self::template( $key );
		$map = $extra + self::placeholders( $a );
		return self::send( $to, $prefix . strtr( $t['subject'], $map ), strtr( $t['body'], $map ) );
	}

	/** @return array<string,string> */
	public static function placeholders( array $a ): array {
		$event_id = (int) $a['event_id'];
		$details  = '';
		foreach ( (array) ( $a['fields'] ?? [] ) as $label => $value ) {
			$details .= $label . ': ' . $value . "\n";
		}
		if ( $event_id ) {
			$title = self::title( $event_id );
			$date  = function_exists( 'tribe_get_start_date' ) ? wp_strip_all_tags( (string) tribe_get_start_date( $event_id, true ) ) : '';
			$link  = (string) get_permalink( $event_id );
		} else {
			$title = __( 'Sample event', 'simple-event-rsvp' );
			$date  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), time() + WEEK_IN_SECONDS );
			$link  = home_url( '/' );
		}
		$has_links = $event_id && ! empty( $a['token'] );
		return [
			'{name}'        => (string) $a['name'],
			'{email}'       => (string) $a['email'],
			'{people}'      => (string) $a['quantity'],
			'{status}'      => DB::status_label( (string) $a['status'] ),
			'{details}'     => $details,
			'{event}'       => $title,
			'{date}'        => $date,
			'{price}'       => EventSettings::price_label( $event_id ? (string) get_post_meta( $event_id, '_serv_price', true ) : '' ),
			'{event_link}'  => $link,
			'{manage_link}' => $link, // Removed feature; old customised templates get the event page.
			'{cancel_link}' => $has_links ? self::cancel_url( $a ) : $link,
			'{site}'        => self::site_name(),
		];
	}

	private static function sample_attendee( string $email ): array {
		$user = wp_get_current_user();
		return [
			'id'       => 0,
			'event_id' => 0,
			'status'   => 'going',
			'quantity' => 2,
			'name'     => $user->exists() ? $user->display_name : 'Alex Example',
			'email'    => $email,
			'fields'   => [ __( 'Sample field', 'simple-event-rsvp' ) => __( 'Sample answer', 'simple-event-rsvp' ) ],
			'token'    => '',
		];
	}

	/** Run $fn with the site language active (emails and their defaults). */
	public static function in_site_locale( callable $callback ): mixed {
		$site     = get_locale();
		$switched = determine_locale() !== $site && switch_to_locale( $site );
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	private static function send( string $to, string $subject, string $body ): bool {
		$body    = preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r\n", "\n", $body ) ) ?? $body; // Tidy gaps from empty placeholders.
		$subject = wp_strip_all_tags( str_replace( [ "\r", "\n" ], ' ', $subject ) );
		$html    = (bool) apply_filters( 'serv_html_mail', true );
		$args    = apply_filters(
			'serv_mail',
			[
				'to'      => $to,
				'subject' => $subject,
				'body'    => $html ? self::html( $body, $subject ) : $body,
				'text'    => $body,
				'headers' => [ 'Content-Type: ' . ( $html ? 'text/html' : 'text/plain' ) . '; charset=UTF-8' ],
			]
		);

		// Plain-text alternative for clients that don't show HTML (and for spam filters).
		$alt = static function ( $phpmailer ) use ( $args ): void {
			if ( 'text/html' === $phpmailer->ContentType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
				$phpmailer->AltBody = (string) $args['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		};
		add_action( 'phpmailer_init', $alt );
		try {
			return (bool) wp_mail( $args['to'], $args['subject'], $args['body'], $args['headers'] );
		} finally {
			remove_action( 'phpmailer_init', $alt );
		}
	}

	/**
	 * Wrap a plain-text email in a simple HTML layout: paragraphs, line breaks and
	 * clickable links. All text is escaped (names and answers come from visitors).
	 */
	public static function html( string $text, string $title = '' ): string {
		$paragraphs = preg_split( "/\n{2,}/", trim( $text ) ) ?: [];
		$body       = '';
		foreach ( $paragraphs as $p ) {
			$body .= '<p style="margin:0 0 16px">' . nl2br( self::linkify( esc_html( $p ) ), false ) . "</p>\n";
		}
		$site   = esc_html( self::site_name() );
		$accent = esc_attr( (string) apply_filters( 'serv_mail_accent_color', '#2271b1' ) );
		$title  = esc_html( $title );

		return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f4f6">
<tr><td align="center" style="padding:24px 12px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:8px;border-top:4px solid {$accent}">
<tr><td style="padding:20px 28px 0;font:600 14px/1.4 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#6b7280;text-transform:uppercase;letter-spacing:.05em">{$site}</td></tr>
<tr><td style="padding:16px 28px 12px;font:15px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937">
{$body}</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML;
	}

	/** Turn URLs in already-escaped text into links. */
	private static function linkify( string $escaped ): string {
		$accent = esc_attr( (string) apply_filters( 'serv_mail_accent_color', '#2271b1' ) );
		return preg_replace_callback(
			'~https?://[^\s<]+~i',
			static function ( array $m ) use ( $accent ): string {
				$url   = $m[0];
				$trail = '';
				// Punctuation right after a URL ends the sentence, not the URL.
				while ( '' !== $url && str_contains( '.,;:!?)', substr( $url, -1 ) ) ) {
					$trail = substr( $url, -1 ) . $trail;
					$url   = substr( $url, 0, -1 );
				}
				return '<a href="' . $url . '" style="color:' . $accent . ';word-break:break-all">' . $url . '</a>' . $trail;
			},
			$escaped
		) ?? $escaped;
	}

	private static function title( int $event_id ): string {
		return wp_strip_all_tags( html_entity_decode( get_the_title( $event_id ), ENT_QUOTES, 'UTF-8' ) );
	}

	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
