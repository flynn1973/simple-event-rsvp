<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * RSVP → Settings: editable email templates.
 */
final class Settings {

	public const SLUG = 'serv-settings';

	public static function boot(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ], 20 );
		add_action( 'admin_post_serv_save_templates', [ self::class, 'save' ] );
		add_action( 'admin_notices', [ self::class, 'update_notice' ] );
		add_action( 'admin_post_serv_dismiss_notice', [ self::class, 'dismiss_notice' ] );
	}

	/** One-time notice after updating from 1.4: email confirmation is now required. */
	public static function update_notice(): void {
		if ( ! get_option( 'serv_notice_confirm' ) || ! current_user_can( Admin::settings_capability() ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=serv_dismiss_notice' ), 'serv_dismiss_notice' );
		printf(
			'<div class="notice notice-info"><p><strong>%s</strong> %s</p><p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p></div>',
			esc_html__( 'Simple Event RSVP:', 'simple-event-rsvp' ),
			esc_html__( 'New registrations now have to be confirmed with a link sent by email before they take a spot. This protects your events from fake sign-ups. You can turn it off in the RSVP settings.', 'simple-event-rsvp' ),
			esc_url( $dismiss ),
			esc_html__( 'OK, keep it on', 'simple-event-rsvp' ),
			esc_url( self::page_url() ),
			esc_html__( 'Open RSVP settings', 'simple-event-rsvp' )
		);
	}

	public static function dismiss_notice(): void {
		if ( ! current_user_can( Admin::settings_capability() ) ) {
			wp_die( '', '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'serv_dismiss_notice' );
		delete_option( 'serv_notice_confirm' );
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	public static function page_url( array $extra = [] ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + $extra, admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			Admin::SLUG,
			__( 'RSVP Settings', 'simple-event-rsvp' ),
			__( 'Settings', 'simple-event-rsvp' ),
			Admin::settings_capability(),
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RSVP Settings', 'simple-event-rsvp' ); ?></h1>
			<?php
			if ( isset( $_GET['serv_saved'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'simple-event-rsvp' ) . '</p></div>';
			}
			if ( isset( $_GET['serv_bad_from'] ) ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The sender email address is not valid and was not saved.', 'simple-event-rsvp' ) . '</p></div>';
			}
			if ( isset( $_GET['serv_test'] ) ) {
				$ok = '1' === $_GET['serv_test'];
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
					$ok ? 'success' : 'error',
					esc_html(
						$ok
							/* translators: %s: email address */
							? sprintf( __( 'Test email sent to %s.', 'simple-event-rsvp' ), wp_get_current_user()->user_email )
							: __( 'The test email could not be sent. Check your site\'s mail setup.', 'simple-event-rsvp' )
					)
				);
			}
			// phpcs:enable
			$rl = RateLimit::settings();
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="serv_save_templates">
				<?php wp_nonce_field( 'serv_save_templates' ); ?>

			<h2><?php esc_html_e( 'Spam protection', 'simple-event-rsvp' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Email confirmation', 'simple-event-rsvp' ); ?></th>
					<td>
						<?php $confirm_opt = get_option( RateLimit::OPTION, [] ); ?>
						<label><input type="checkbox" name="serv_confirm" value="1" <?php checked( ! is_array( $confirm_opt ) || ! array_key_exists( 'confirm', $confirm_opt ) || ! empty( $confirm_opt['confirm'] ) ); ?>> <?php esc_html_e( 'New registrations must be confirmed with a link sent by email (recommended)', 'simple-event-rsvp' ); ?></label>
						<p class="description"><?php esc_html_e( 'Until the link is used, the registration takes no spot and does not appear in the attendee list. Unconfirmed registrations are deleted after 24 hours. This stops people from registering other people\'s addresses or filling an event with fake sign-ups.', 'simple-event-rsvp' ); ?></p>
						<p class="description"><?php esc_html_e( 'Logged-in event managers (for example administrators) are not asked to confirm: their registrations are added right away. Log out or use a private browser window to test the confirmation email.', 'simple-event-rsvp' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Limit per IP address', 'simple-event-rsvp' ); ?></th>
					<td>
						<?php
						printf(
							/* translators: 1: number input, 2: minutes input */
							esc_html__( 'At most %1$s registration attempts in %2$s minutes from the same IP address.', 'simple-event-rsvp' ),
							'<input type="number" min="0" max="1000" step="1" class="small-text" name="serv_rate_max" value="' . esc_attr( (string) $rl['max'] ) . '">',
							'<input type="number" min="1" max="1440" step="1" class="small-text" name="serv_rate_window" value="' . esc_attr( (string) $rl['window'] ) . '">'
						);
						?>
						<p class="description"><?php esc_html_e( '0 = no limit. Users who can manage events are never limited. Only a hash of the address is stored, and only for the time window.', 'simple-event-rsvp' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Reverse proxy / CDN', 'simple-event-rsvp' ); ?></th>
					<td>
						<label><input type="checkbox" name="serv_proxy" value="1" <?php checked( $rl['proxy'] ); ?>> <?php esc_html_e( 'The site is behind a reverse proxy, load balancer or CDN (e.g. Cloudflare)', 'simple-event-rsvp' ); ?></label>
						<p class="description">
							<?php esc_html_e( 'Uses the visitor address from the CF-Connecting-IP, X-Forwarded-For or X-Real-IP header. Turn this on only if it is true: otherwise visitors could fake their address.', 'simple-event-rsvp' ); ?>
							<br>
							<?php
							printf(
								/* translators: %s: IP address */
								esc_html__( 'Your address as seen with the current setting: %s', 'simple-event-rsvp' ),
								'<code>' . esc_html( RateLimit::client_ip( $rl['proxy'] ) ?: '—' ) . '</code>'
							);
							?>
						</p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Sender', 'simple-event-rsvp' ); ?></h2>
			<?php $sender = Mailer::sender(); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="serv_from_name"><?php esc_html_e( 'Sender name', 'simple-event-rsvp' ); ?></label></th>
					<td>
						<input type="text" id="serv_from_name" name="serv_from_name" maxlength="100" class="regular-text" value="<?php echo esc_attr( $sender['name'] ); ?>">
						<p class="description"><?php esc_html_e( 'The name attendees and organizers see as the sender of RSVP emails. Leave empty to use the WordPress default (or the one set by your SMTP plugin).', 'simple-event-rsvp' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="serv_from_email"><?php esc_html_e( 'Sender email address', 'simple-event-rsvp' ); ?></label></th>
					<td>
						<input type="email" id="serv_from_email" name="serv_from_email" maxlength="190" class="regular-text" value="<?php echo esc_attr( $sender['email'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leave empty to use the WordPress default (or the one set by your SMTP plugin). Use an address on your own domain that your mail server may send for; otherwise the emails may end up in spam. Some SMTP plugins replace the sender of every email.', 'simple-event-rsvp' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Price', 'simple-event-rsvp' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="serv_currency"><?php esc_html_e( 'Currency', 'simple-event-rsvp' ); ?></label></th>
					<td>
						<input type="text" id="serv_currency" name="serv_currency" maxlength="10" class="small-text" value="<?php echo esc_attr( EventSettings::currency() ); ?>">
						<p class="description"><?php esc_html_e( 'Shown after the price of each event, e.g. €, EUR or CHF. Events without a price, or with a price of 0, are shown as free.', 'simple-event-rsvp' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Email templates', 'simple-event-rsvp' ); ?></h2>
			<p><?php esc_html_e( 'These emails are sent automatically. Leave the default text, or change it to suit your events. Default texts are written in the site language; once you change a text, your version is used.', 'simple-event-rsvp' ); ?></p>
			<p><?php esc_html_e( 'Use the toolbar for bold, italic, colors, lists and links. To link to a placeholder, select the text, click the link button and enter the placeholder as the address, for example {cancel_link}.', 'simple-event-rsvp' ); ?></p>

			<details style="margin:1em 0 2em">
				<summary style="cursor:pointer"><strong><?php esc_html_e( 'Available placeholders', 'simple-event-rsvp' ); ?></strong></summary>
				<table class="widefat striped" style="max-width:50em;margin-top:.5em">
					<tbody>
					<?php foreach ( Mailer::placeholder_help() as $ph => $desc ) : ?>
						<tr><td style="width:12em"><code><?php echo esc_html( $ph ); ?></code></td><td><?php echo esc_html( $desc ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</details>

				<?php foreach ( Mailer::template_info() as $key => [ $title, $when ] ) : ?>
					<?php $t = Mailer::in_site_locale( static fn() => Mailer::template( $key ) ); // Show what attendees actually receive. ?>
					<div class="postbox" style="padding:0 1.5em 1em;max-width:60em" id="serv-tpl-<?php echo esc_attr( $key ); ?>">
						<h3>
							<?php echo esc_html( $title ); ?>
							<?php if ( Mailer::is_customized( $key ) ) : ?>
								<span style="font-weight:normal;font-size:12px;color:#2271b1">— <?php esc_html_e( 'customized', 'simple-event-rsvp' ); ?></span>
							<?php endif; ?>
						</h3>
						<p class="description"><?php echo esc_html( $when ); ?></p>
						<p>
							<label for="serv-subject-<?php echo esc_attr( $key ); ?>"><strong><?php esc_html_e( 'Subject', 'simple-event-rsvp' ); ?></strong></label><br>
							<input type="text" class="large-text" id="serv-subject-<?php echo esc_attr( $key ); ?>" name="serv_tpl[<?php echo esc_attr( $key ); ?>][subject]" value="<?php echo esc_attr( $t['subject'] ); ?>">
						</p>
						<p><label for="serv_body_<?php echo esc_attr( $key ); ?>"><strong><?php esc_html_e( 'Message', 'simple-event-rsvp' ); ?></strong></label></p>
						<?php self::editor( $t['body'], 'serv_body_' . $key, 'serv_tpl[' . $key . '][body]' ); ?>
						<p>
							<label><input type="checkbox" name="serv_reset[]" value="<?php echo esc_attr( $key ); ?>"> <?php esc_html_e( 'Reset to the default text', 'simple-event-rsvp' ); ?></label>
							&nbsp;&nbsp;
							<button type="submit" class="button" name="serv_test" value="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Save and send test to me', 'simple-event-rsvp' ); ?></button>
						</p>
					</div>
				<?php endforeach; ?>
				<?php submit_button( __( 'Save settings', 'simple-event-rsvp' ) ); ?>
			</form>
			<?php self::privacy_links(); ?>
		</div>
		<?php
	}

	/**
	 * Links to the WordPress privacy tools that the plugin hooks into.
	 * Each link is shown only to users who may open that screen.
	 */
	private static function privacy_links(): void {
		$links = [
			[ 'manage_privacy_options', 'options-privacy.php', __( 'Privacy settings', 'simple-event-rsvp' ) ],
			[ 'manage_privacy_options', 'options-privacy.php?tab=policyguide', __( 'Privacy policy guide (suggested text for this plugin)', 'simple-event-rsvp' ) ],
			[ 'export_others_personal_data', 'export-personal-data.php', __( 'Export personal data', 'simple-event-rsvp' ) ],
			[ 'erase_others_personal_data', 'erase-personal-data.php', __( 'Erase personal data', 'simple-event-rsvp' ) ],
		];
		$links = array_filter( $links, static fn( array $l ): bool => current_user_can( $l[0] ) );
		if ( ! $links ) {
			return;
		}
		?>
		<hr>
		<h2><?php esc_html_e( 'Privacy', 'simple-event-rsvp' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Registrations are included in the WordPress personal data export and erasure tools.', 'simple-event-rsvp' ); ?></p>
		<ul>
			<?php foreach ( $links as $l ) : ?>
				<li><a href="<?php echo esc_url( admin_url( $l[1] ) ); ?>"><?php echo esc_html( $l[2] ); ?></a></li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The WordPress editor, set up for emails: formatting, colors, lists and links,
	 * no media (images in emails are often blocked or marked as spam).
	 */
	public static function editor( string $content, string $id, string $name, int $rows = 14 ): void {
		wp_editor(
			$content,
			$id,
			[
				'textarea_name' => $name,
				'textarea_rows' => $rows,
				'media_buttons' => false,
				'tinymce'       => [
					'toolbar1'      => 'formatselect,bold,italic,underline,strikethrough,forecolor,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,hr,removeformat,undo,redo',
					'toolbar2'      => '',
					'block_formats' => __( 'Paragraph', 'simple-event-rsvp' ) . '=p;' . __( 'Heading', 'simple-event-rsvp' ) . '=h2;' . __( 'Subheading', 'simple-event-rsvp' ) . '=h3',
				],
				'quicktags'     => [ 'buttons' => 'strong,em,link,ul,ol,li,close' ],
			]
		);
	}

	/** Same text, ignoring differences the editor makes (spacing, line breaks, entities). */
	private static function same_text( string $a, string $b ): bool {
		$norm = static fn( string $s ): string => trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', html_entity_decode( Mailer::kses( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return $norm( $a ) === $norm( $b );
	}

	public static function save(): void {
		if ( ! current_user_can( Admin::settings_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'simple-event-rsvp' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'serv_save_templates' );

		$posted = isset( $_POST['serv_tpl'] ) && is_array( $_POST['serv_tpl'] ) ? wp_unslash( $_POST['serv_tpl'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised below.
		$reset  = array_map( 'sanitize_key', (array) ( $_POST['serv_reset'] ?? [] ) );
		$stored = [];

		foreach ( Mailer::TEMPLATES as $key ) {
			if ( in_array( $key, $reset, true ) || ! isset( $posted[ $key ] ) || ! is_array( $posted[ $key ] ) ) {
				continue;
			}
			$default = Mailer::in_site_locale( static fn() => Mailer::default_template( $key ) );
			$subject = sanitize_text_field( (string) ( $posted[ $key ]['subject'] ?? '' ) );
			$body    = Mailer::kses( str_replace( "\r\n", "\n", (string) ( $posted[ $key ]['body'] ?? '' ) ) );

			// Text identical to the default is not stored, so it keeps following the site language.
			$entry = [
				'subject' => $subject === $default['subject'] ? '' : $subject,
				'body'    => self::same_text( $body, $default['body'] ) ? '' : $body,
			];
			if ( '' !== $entry['subject'] || '' !== $entry['body'] ) {
				$stored[ $key ] = $entry;
			}
		}
		update_option( Mailer::OPTION, $stored, false );

		$settings                = get_option( RateLimit::OPTION, [] );
		$settings                = is_array( $settings ) ? $settings : [];
		$settings['rate_max']    = min( 1000, absint( $_POST['serv_rate_max'] ?? 5 ) );
		$settings['rate_window'] = min( 1440, max( 1, absint( $_POST['serv_rate_window'] ?? 10 ) ) );
		$settings['proxy']       = ! empty( $_POST['serv_proxy'] );
		$settings['confirm']     = ! empty( $_POST['serv_confirm'] );
		$settings['currency']    = mb_substr( sanitize_text_field( wp_unslash( $_POST['serv_currency'] ?? '' ) ), 0, 10 );

		$from_email             = sanitize_email( wp_unslash( $_POST['serv_from_email'] ?? '' ) );
		$bad_from               = '' !== trim( (string) wp_unslash( $_POST['serv_from_email'] ?? '' ) ) && ! is_email( $from_email ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only checked for emptiness.
		$settings['from_email'] = $bad_from ? (string) ( $settings['from_email'] ?? '' ) : $from_email; // Keep the previous address.
		$settings['from_name']  = mb_substr( str_replace( [ '"', '<', '>' ], '', sanitize_text_field( wp_unslash( $_POST['serv_from_name'] ?? '' ) ) ), 0, 100 );

		update_option( RateLimit::OPTION, $settings, false );
		delete_option( 'serv_notice_confirm' );

		$args = [ 'serv_saved' => 1 ];
		if ( $bad_from ) {
			$args['serv_bad_from'] = 1;
		}
		$test = sanitize_key( $_POST['serv_test'] ?? '' );
		if ( in_array( $test, Mailer::TEMPLATES, true ) ) {
			$args['serv_test'] = Mailer::test( $test, wp_get_current_user()->user_email ) ? '1' : '0';
		}
		wp_safe_redirect( self::page_url( $args ) . ( $test ? '#serv-tpl-' . $test : '' ) );
		exit;
	}
}
