<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * RSVP form on single event pages, plus the attendee "manage my RSVP" view.
 */
final class Frontend {

	public const PENDING_PREFIX = 'serv_p_';
	public const PENDING_TTL    = DAY_IN_SECONDS;

	/** @var array<int,bool> Events already rendered on this request. */
	private array $rendered = [];

	/** @var array<int,bool> Events whose price was already shown on this request. */
	private array $price_shown = [];

	public function boot(): void {
		add_shortcode( 'event_rsvp', [ $this, 'shortcode' ] );
		add_action( 'tribe_events_single_event_after_the_meta', [ $this, 'price_after_details' ], 9 ); // Before the form.
		add_action( 'tribe_events_single_event_after_the_meta', [ $this, 'auto_render' ] );
		add_filter( 'the_content', [ $this, 'append_to_block_events' ], 20 );
		add_action( 'tribe_template_after_include:events/single-event/content', [ $this, 'after_tec_block_content' ], 10, 3 );
		add_action( 'wp_enqueue_scripts', [ $this, 'register_assets' ] );
		add_action( 'template_redirect', [ $this, 'maybe_nocache' ], 0 );
		add_action( 'wp_head', [ $this, 'maybe_referrer_meta' ], 1 );
		add_action( 'rest_api_init', [ $this, 'register_rest' ] );

		foreach ( [
			'serv_rsvp'    => 'handle_submit',
			'serv_update'  => 'handle_update',
			'serv_confirm' => 'handle_confirm',
		] as $action => $method ) {
			add_action( 'admin_post_' . $action, [ $this, $method ] );
			add_action( 'admin_post_nopriv_' . $action, [ $this, $method ] );
		}
	}

	public function register_assets(): void {
		wp_register_style( 'serv-rsvp', plugins_url( 'assets/rsvp.css', FILE ), [], VERSION );
		wp_register_script(
			'serv-rsvp',
			plugins_url( 'assets/rsvp.js', FILE ),
			[],
			VERSION,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Page-cache support
	 * ---------------------------------------------------------------------
	 */

	/** Is this request a personal page (attendee link or result after submitting)? */
	private static function is_personal_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification
		return isset( $_GET['serv_manage'] ) || isset( $_GET['serv_msg'] ) || isset( $_GET['serv_cancel'] ) || isset( $_GET['serv_confirm'] );
	}

	/** Personal pages must never be stored by page caches or CDNs. */
	public function maybe_nocache(): void {
		if ( ! self::is_personal_request() ) {
			return;
		}
		self::send_nocache();
	}

	private static function send_nocache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared flag read by WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler, ...
		}
		do_action( 'litespeed_control_set_nocache', 'simple-event-rsvp personal page' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'Referrer-Policy: no-referrer' ); // Never send the personal link to other sites.
		}
	}

	/** Same as the Referrer-Policy header, for setups where headers were already sent. */
	public function maybe_referrer_meta(): void {
		if ( self::is_personal_request() ) {
			echo '<meta name="referrer" content="no-referrer">' . "\n";
		}
	}

	/** GET /wp-json/serv/v1/form/{event_id} returns the current form HTML (fresh token, live spot count). */
	public function register_rest(): void {
		register_rest_route(
			'serv/v1',
			'/form/(?P<id>\\d+)',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'rest_form' ],
			]
		);
	}

	public function rest_form( \WP_REST_Request $request ): \WP_REST_Response {
		$event_id = absint( $request['id'] );
		$post     = get_post( $event_id );
		if ( ! $post || EventSettings::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return new \WP_REST_Response( [ 'html' => null ], 404 );
		}
		self::send_nocache();
		$s    = EventSettings::get( $event_id );
		$html = '';
		if ( $s['enabled'] ) {
			ob_start();
			$this->render_form( $event_id, $s );
			$html = (string) ob_get_clean();
		}
		$response = new \WP_REST_Response( [ 'html' => $html ] );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		return $response;
	}

	/*
	 * Form tokens. Like WordPress nonces (same 12-24 h lifetime) but not tied to the
	 * logged-in user, so a token fetched by the live refresh is valid for everyone.
	 * Replay protection for changes comes from the attendee's secret token.
	 */
	public static function form_token( string $action ): string {
		return self::token_for_tick( wp_nonce_tick( $action ), $action );
	}

	public static function verify_form_token( string $token, string $action ): bool {
		$tick = wp_nonce_tick( $action );
		return '' !== $token && ( hash_equals( self::token_for_tick( $tick, $action ), $token ) || hash_equals( self::token_for_tick( $tick - 1, $action ), $token ) );
	}

	private static function token_for_tick( float|int $tick, string $action ): string {
		return substr( wp_hash( $tick . '|serv|' . $action, 'nonce' ), -12, 10 );
	}

	private static function token_field( string $action ): void {
		printf( '<input type="hidden" name="_serv_nonce" value="%s">', esc_attr( self::form_token( $action ) ) );
	}

	/** [event_rsvp] or [event_rsvp id="123"] */
	public function shortcode( array|string $atts ): string {
		$atts     = shortcode_atts( [ 'id' => 0 ], (array) $atts, 'event_rsvp' );
		$event_id = absint( $atts['id'] ) ?: (int) get_the_ID();
		return $this->render( $event_id );
	}

	/**
	 * The event's price, for showing after the event details. Empty when it was already
	 * shown on this page, or when the event has neither RSVP nor a price.
	 */
	public function price_html( int $event_id ): string {
		if ( ! $event_id || isset( $this->price_shown[ $event_id ] ) || EventSettings::POST_TYPE !== get_post_type( $event_id ) || ! apply_filters( 'serv_show_price', true, $event_id ) ) {
			return '';
		}
		$s = EventSettings::get( $event_id );
		if ( ! $s['enabled'] && '' === $s['price'] ) {
			return ''; // Without RSVP and without a price we can't tell whether the event is free.
		}
		$this->price_shown[ $event_id ] = true;
		wp_enqueue_style( 'serv-rsvp' );
		return sprintf(
			'<p class="serv-price">%s</p>',
			/* translators: %s: price, e.g. "12 €" or "free" */
			esc_html( sprintf( __( 'Price: %s', 'simple-event-rsvp' ), EventSettings::price_label( $s['price'] ) ) )
		);
	}

	/**
	 * Classic (non-block) single event template: right after the event details (date,
	 * venue, organizer). In block-editor events the details are blocks in the content,
	 * so there the price follows the content.
	 */
	public function price_after_details(): void {
		echo $this->price_html( (int) get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	}

	/** Classic (non-block) single event template. */
	public function auto_render(): void {
		if ( apply_filters( 'serv_auto_insert', true ) ) {
			echo $this->render( (int) get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		}
	}

	/** Block-editor events don't fire the classic template hook, so append to the content. */
	public function append_to_block_events( string $content ): string {
		if ( ! is_singular( EventSettings::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post || ! has_blocks( $post ) ) {
			return $content;
		}
		$content .= $this->price_html( $post->ID );
		if ( has_shortcode( $post->post_content, 'event_rsvp' ) || ! apply_filters( 'serv_auto_insert', true ) ) {
			return $content;
		}
		return $content . $this->render( $post->ID );
	}

	/**
	 * Block-editor events as rendered by The Events Calendar: TEC prints them with its own
	 * template (single-event-blocks), outside the WordPress loop, so the_content above
	 * doesn't add the form there. Add it right after TEC's event content block instead.
	 *
	 * @param string $file     Template file (unused).
	 * @param mixed  $name     Template name (unused).
	 * @param mixed  $template TEC template object; holds the event's post_id.
	 */
	public function after_tec_block_content( $file = '', $name = '', $template = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- hook signature.
		$post_id = is_object( $template ) && method_exists( $template, 'get' ) ? (int) $template->get( 'post_id' ) : 0;
		$post_id = $post_id ? $post_id : (int) get_the_ID();
		if ( ! $post_id ) {
			return;
		}
		echo $this->price_html( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		if ( has_shortcode( (string) get_post_field( 'post_content', $post_id ), 'event_rsvp' ) || ! apply_filters( 'serv_auto_insert', true ) ) {
			return;
		}
		echo $this->render( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	}

	public function render( int $event_id ): string {
		if ( ! $event_id || EventSettings::POST_TYPE !== get_post_type( $event_id ) || 'publish' !== get_post_status( $event_id ) || isset( $this->rendered[ $event_id ] ) ) {
			return '';
		}
		$s = EventSettings::get( $event_id );
		if ( ! $s['enabled'] ) {
			return '';
		}
		$this->rendered[ $event_id ] = true;
		wp_enqueue_style( 'serv-rsvp' );

		$token    = isset( $_GET['serv_manage'] ) ? sanitize_text_field( wp_unslash( $_GET['serv_manage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$attendee = '' !== $token ? DB::get_by_token( $token ) : null;
		if ( $attendee && $attendee['event_id'] !== $event_id ) {
			$attendee = null;
		}

		$live = '';
		if ( ! self::is_personal_request() && apply_filters( 'serv_live_refresh', true ) ) {
			// The page may come from a page cache: refresh the form from the REST API.
			wp_enqueue_script( 'serv-rsvp' );
			$live = ' data-serv-live="' . esc_url( rest_url( 'serv/v1/form/' . $event_id ) ) . '"';
		} elseif ( self::is_personal_request() && apply_filters( 'serv_clean_url', true ) ) {
			// Remove the personal link from the address bar (history, bookmarks, screenshots, sharing).
			wp_enqueue_script( 'serv-rsvp' );
			$live = ' data-serv-personal="1"';
		}

		ob_start();
		echo '<section id="serv-rsvp" class="serv-rsvp"' . $live . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<h2 class="serv-rsvp__title">' . esc_html__( 'Registration', 'simple-event-rsvp' ) . '</h2>';
		echo $this->price_html( $event_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- only if not already shown after the event details.
		$this->render_message();
		echo '<div class="serv-rsvp__body">';

		$cancel  = ! empty( $_GET['serv_cancel'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$confirm = isset( $_GET['serv_confirm'] ) ? sanitize_key( wp_unslash( $_GET['serv_confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$pending = '' !== $confirm ? self::pending( $confirm ) : null;
		if ( '' !== $confirm && ! $attendee && ( ! $pending || $pending['event_id'] !== $event_id ) ) {
			if ( ! isset( $_GET['serv_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				printf( '<p class="serv-rsvp__msg serv-rsvp__msg--error" role="status">%s</p>', esc_html__( 'This confirmation link has expired or has already been used. Please register again.', 'simple-event-rsvp' ) );
			}
			$pending = null;
		}
		if ( $pending && ! $attendee ) {
			$this->render_confirm_box( $confirm, $pending );
		} elseif ( $attendee && $cancel && 'not_going' !== $attendee['status'] ) {
			$this->render_cancel_confirm( $attendee );
		} elseif ( $attendee ) {
			$this->render_manage( $attendee, $s );
		} else {
			$this->render_form( $event_id, $s );
		}
		echo '</div></section>';
		return (string) ob_get_clean();
	}

	private function render_message(): void {
		$code     = isset( $_GET['serv_msg'] ) ? sanitize_key( $_GET['serv_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$messages = [
			'going'       => [ 'ok', __( "You're in! A confirmation email is on its way.", 'simple-event-rsvp' ) ],
			'waitlist'    => [ 'ok', __( "The event is full, so you've been added to the waitlist. We'll email you if a spot opens up.", 'simple-event-rsvp' ) ],
			'updated'     => [ 'ok', __( 'Your registration has been updated.', 'simple-event-rsvp' ) ],
			'cancelled'   => [ 'ok', __( 'Your registration has been cancelled. A confirmation email is on its way.', 'simple-event-rsvp' ) ],
			'received'    => [ 'ok', __( 'Thanks, your registration has been received.', 'simple-event-rsvp' ) ],
			'checkemail'  => [ 'ok', __( "Almost done! Please check your inbox: we've sent you an email with a link to confirm your registration. If you are already registered, the email contains your registration details instead.", 'simple-event-rsvp' ) ],
			'linkexpired' => [ 'error', __( 'This confirmation link has expired or has already been used. Please register again.', 'simple-event-rsvp' ) ],
			'duplicate'   => [ 'info', __( "You're already registered for this event. We've emailed you a link to view or cancel your registration.", 'simple-event-rsvp' ) ],
			'full'        => [ 'error', __( 'Sorry, the event is full.', 'simple-event-rsvp' ) ],
			'nospace'     => [ 'error', __( "There isn't enough space left to add more people to your registration.", 'simple-event-rsvp' ) ],
			'missing'     => [ 'error', __( 'Please fill in all required fields with valid values.', 'simple-event-rsvp' ) ],
			'closed'      => [ 'error', __( 'Registration for this event is closed.', 'simple-event-rsvp' ) ],
			'expired'     => [ 'error', __( 'Your session expired. Please reload the page and try again.', 'simple-event-rsvp' ) ],
			'ratelimited' => [ 'error', __( 'Too many registration attempts from your network. Please try again in a few minutes.', 'simple-event-rsvp' ) ],
			'busy'        => [ 'error', __( 'We are handling a lot of registrations right now. Please try again in a moment.', 'simple-event-rsvp' ) ],
			'error'       => [ 'error', __( 'Something went wrong. Please try again.', 'simple-event-rsvp' ) ],
		];
		if ( isset( $messages[ $code ] ) ) {
			[ $type, $text ] = $messages[ $code ];
			printf( '<p class="serv-rsvp__msg serv-rsvp__msg--%s" role="status">%s</p>', esc_attr( $type ), esc_html( $text ) );
		}
	}

	private function render_form( int $event_id, array $s ): void {
		$state = EventSettings::window_state( $event_id, $s );
		if ( 'not_yet' === $state ) {
			$opens = EventSettings::parse_local( $s['opens'] );
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Registration opens on %s.', 'simple-event-rsvp' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $opens?->getTimestamp() ) ) ) . '</p>';
			return;
		}
		if ( 'closed' === $state ) {
			echo '<p>' . esc_html__( 'Registration for this event is closed.', 'simple-event-rsvp' ) . '</p>';
			return;
		}

		$full = false;
		$left = null; // null = unlimited.
		if ( $s['capacity'] > 0 ) {
			$left = max( 0, $s['capacity'] - DB::going_count( $event_id ) );
			if ( $s['waitlist'] && DB::waiting_ahead( $event_id, $s['capacity'] ) > 0 ) {
				$left = 0; // Free seats are reserved for the people already waiting.
			}
			if ( $left > 0 ) {
				/* translators: 1: spots left, 2: capacity */
				echo '<p class="serv-rsvp__spots">' . esc_html( sprintf( _n( '%1$d of %2$d spot left', '%1$d of %2$d spots left', $left, 'simple-event-rsvp' ), $left, $s['capacity'] ) ) . '</p>';
			} elseif ( $s['waitlist'] ) {
				echo '<p class="serv-rsvp__spots">' . esc_html__( 'This event is full. You can still join the waitlist.', 'simple-event-rsvp' ) . '</p>';
			} else {
				echo '<p class="serv-rsvp__spots">' . esc_html__( 'This event is full.', 'simple-event-rsvp' ) . '</p>';
				$full = true;
			}
		}
		if ( $full ) {
			return;
		}
		if ( self::manager_skips_confirmation() && self::confirmation_enabled() ) {
			printf(
				'<p class="serv-rsvp__msg serv-rsvp__msg--info">%s</p>',
				esc_html__( 'You are logged in as an event manager, so registrations you send with this form skip the email confirmation and are added right away. To test the confirmation email, log out or use a private browser window.', 'simple-event-rsvp' )
			);
		}
		?>
		<form class="serv-rsvp__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="serv_rsvp">
			<input type="hidden" name="serv_event" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php self::token_field( 'serv_rsvp_' . $event_id ); ?>

			<p><label><?php esc_html_e( 'Name', 'simple-event-rsvp' ); ?> <span aria-hidden="true">*</span><br>
				<input type="text" name="serv_name" required maxlength="190" autocomplete="name"></label></p>
			<p><label><?php esc_html_e( 'Email', 'simple-event-rsvp' ); ?> <span aria-hidden="true">*</span><br>
				<input type="email" name="serv_email" required maxlength="190" autocomplete="email"></label></p>

			<?php if ( $s['max_qty'] > 1 ) : ?>
				<?php
				$max_qty = $s['max_qty'];
				$hint    = '';
				if ( null !== $left && $left > 0 && $left < $max_qty ) {
					if ( $s['waitlist'] ) {
						/* translators: %d: spots left */
						$hint = sprintf( _n( 'Only %d spot is left: larger groups join the waitlist.', 'Only %d spots are left: larger groups join the waitlist.', $left, 'simple-event-rsvp' ), $left );
					} else {
						$max_qty = $left; // Larger groups could not register at all.
					}
				}
				$this->bring_fields( $event_id, $max_qty, 0, $hint );
				?>
			<?php endif; ?>

			<?php $this->render_custom_fields( $s['fields'] ); ?>

			<p class="serv-rsvp__hp" aria-hidden="true"><label>Website <input type="text" name="serv_website" tabindex="-1" autocomplete="off"></label></p>
			<p><button type="submit" class="serv-rsvp__submit"><?php esc_html_e( 'Register', 'simple-event-rsvp' ); ?></button></p>
		</form>
		<?php
	}

	private function render_custom_fields( array $fields ): void {
		foreach ( $fields as $i => $f ) {
			$name = 'serv_f[' . $i . ']';
			$req  = $f['required'] ? ' required' : '';
			$star = $f['required'] ? ' <span aria-hidden="true">*</span>' : '';
			echo '<p class="serv-rsvp__field serv-rsvp__field--' . esc_attr( $f['type'] ) . '">';
			switch ( $f['type'] ) {
				case 'checkbox':
					printf( '<label><input type="checkbox" name="%s" value="1"%s> %s%s</label>', esc_attr( $name ), $req, esc_html( $f['label'] ), $star ); // phpcs:ignore WordPress.Security.EscapeOutput
					break;
				case 'textarea':
					printf( '<label>%s%s<br><textarea name="%s" rows="3"%s></textarea></label>', esc_html( $f['label'] ), $star, esc_attr( $name ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
					break;
				case 'select':
					printf( '<label>%s%s<br><select name="%s"%s><option value="">%s</option>', esc_html( $f['label'] ), $star, esc_attr( $name ), $req, esc_html__( '— Select —', 'simple-event-rsvp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					foreach ( $f['options'] as $opt ) {
						printf( '<option value="%s">%s</option>', esc_attr( $opt ), esc_html( $opt ) );
					}
					echo '</select></label>';
					break;
				default:
					printf( '<label>%s%s<br><input type="text" name="%s"%s></label>', esc_html( $f['label'] ), $star, esc_attr( $name ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</p>';
		}
	}

	/**
	 * "I'd like to bring other people" checkbox; the number dropdown only shows when it is ticked
	 * (pure CSS, so it also works after the live refresh replaced the form).
	 */
	private function bring_fields( int $event_id, int $max_qty, int $extra_now, string $hint = '' ): void {
		if ( $max_qty <= 1 ) {
			return;
		}
		$id = 'serv-bring-' . $event_id;
		?>
		<div class="serv-rsvp__bring">
			<input type="checkbox" class="serv-rsvp__bring-toggle" id="<?php echo esc_attr( $id ); ?>" name="serv_bring" value="1" <?php checked( $extra_now > 0 ); ?>>
			<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( "I'd like to bring other people", 'simple-event-rsvp' ); ?></label>
			<p class="serv-rsvp__extra">
				<label for="<?php echo esc_attr( $id . '-n' ); ?>"><?php esc_html_e( 'Number of additional people', 'simple-event-rsvp' ); ?></label><br>
				<select id="<?php echo esc_attr( $id . '-n' ); ?>" name="serv_extra">
					<?php for ( $n = 1; $n < $max_qty; $n++ ) : ?>
						<option value="<?php echo (int) $n; ?>" <?php selected( $n, max( 1, $extra_now ) ); ?>><?php echo (int) $n; ?></option>
					<?php endfor; ?>
				</select>
				<?php if ( '' !== $hint ) : ?>
					<br><small class="serv-rsvp__hint"><?php echo esc_html( $hint ); ?></small>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/** Total people from the posted form: the attendee plus any additional people. */
	private static function posted_qty( int $max_qty ): int {
		if ( $max_qty <= 1 || empty( $_POST['serv_bring'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verified by the caller.
			return 1;
		}
		$extra = absint( $_POST['serv_extra'] ?? 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		return 1 + min( $max_qty - 1, max( 1, $extra ) );
	}

	/** "Confirm your registration" box for the link in the confirmation email (a POST, so link scanners can't confirm). */
	private function render_confirm_box( string $key, array $p ): void {
		echo '<p>';
		printf(
			/* translators: %s: event title */
			esc_html__( 'Please confirm your registration for %s:', 'simple-event-rsvp' ),
			'<strong>' . esc_html( get_the_title( $p['event_id'] ) ) . '</strong>'
		);
		echo '</p><ul class="serv-rsvp__summary">';
		echo '<li>' . esc_html__( 'Name', 'simple-event-rsvp' ) . ': ' . esc_html( (string) $p['name'] ) . '</li>';
		echo '<li>' . esc_html__( 'Email', 'simple-event-rsvp' ) . ': ' . esc_html( (string) $p['email'] ) . '</li>';
		/* translators: %d: number of people */
		echo '<li>' . esc_html( sprintf( _n( '%d person', '%d people', (int) $p['quantity'], 'simple-event-rsvp' ), (int) $p['quantity'] ) ) . '</li>';
		echo '</ul>';
		?>
		<form class="serv-rsvp__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="serv_confirm">
			<input type="hidden" name="serv_key" value="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="serv_event" value="<?php echo esc_attr( (string) $p['event_id'] ); ?>">
			<?php self::token_field( 'serv_confirm_' . $key ); ?>
			<p><button type="submit" class="serv-rsvp__submit"><?php esc_html_e( 'Confirm registration', 'simple-event-rsvp' ); ?></button></p>
		</form>
		<?php
	}

	/** Confirmation step for the "cancel registration" email link (a POST, so link scanners can't cancel). */
	private function render_cancel_confirm( array $a ): void {
		echo '<p>';
		printf(
			/* translators: 1: name, 2: event title */
			esc_html__( 'Hi %1$s, do you want to cancel your registration for %2$s?', 'simple-event-rsvp' ),
			esc_html( $a['name'] ),
			'<strong>' . esc_html( get_the_title( $a['event_id'] ) ) . '</strong>'
		);
		echo '</p>';
		if ( 'going' === $a['status'] ) {
			echo '<p>' . esc_html__( 'Your spot will be given to the next person on the waitlist.', 'simple-event-rsvp' ) . '</p>';
		}
		?>
		<form class="serv-rsvp__form serv-rsvp__cancel" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="serv_update">
			<input type="hidden" name="serv_token" value="<?php echo esc_attr( $a['token'] ); ?>">
			<input type="hidden" name="serv_response" value="not_going">
			<?php self::token_field( 'serv_update_' . $a['id'] ); ?>
			<p>
				<button type="submit" class="serv-rsvp__submit"><?php esc_html_e( 'Yes, cancel my registration', 'simple-event-rsvp' ); ?></button>
				&nbsp;<a href="<?php echo esc_url( Mailer::manage_url( $a ) ); ?>"><?php esc_html_e( 'No, keep it', 'simple-event-rsvp' ); ?></a>
			</p>
		</form>
		<?php
	}

	private function render_manage( array $a, array $s ): void {
		$event_id = $a['event_id'];
		$open     = 'open' === EventSettings::window_state( $event_id, $s );

		if ( 'not_going' === $a['status'] ) {
			echo '<p>';
			printf(
				/* translators: %s: name */
				esc_html__( 'Hi %s, your registration has been cancelled.', 'simple-event-rsvp' ),
				esc_html( $a['name'] )
			);
			echo '</p>';
			if ( ! $open ) {
				echo '<p>' . esc_html__( 'Registration for this event is closed.', 'simple-event-rsvp' ) . '</p>';
				return;
			}
			?>
			<form class="serv-rsvp__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="serv_update">
				<input type="hidden" name="serv_response" value="going">
				<input type="hidden" name="serv_token" value="<?php echo esc_attr( $a['token'] ); ?>">
				<?php self::token_field( 'serv_update_' . $a['id'] ); ?>
				<?php if ( $s['max_qty'] > 1 ) : ?>
					<?php $this->bring_fields( $event_id, $s['max_qty'], 0 ); ?>
				<?php endif; ?>
				<p><button type="submit" class="serv-rsvp__submit"><?php esc_html_e( 'Register again', 'simple-event-rsvp' ); ?></button></p>
			</form>
			<?php
			return;
		}

		echo '<p>';
		printf(
			/* translators: 1: name, 2: status */
			esc_html__( 'Hi %1$s, your registration: %2$s', 'simple-event-rsvp' ),
			esc_html( $a['name'] ),
			'<strong>' . esc_html( DB::status_label( $a['status'] ) ) . '</strong>'
		);
		/* translators: %d: number of people */
		echo ' ' . esc_html( sprintf( _n( '(%d person)', '(%d people)', $a['quantity'], 'simple-event-rsvp' ), $a['quantity'] ) );
		echo '</p>';
		if ( 'waitlist' === $a['status'] ) {
			echo '<p>' . esc_html__( "You're on the waitlist. We'll email you if a spot opens up.", 'simple-event-rsvp' ) . '</p>';
		}

		if ( $open && $s['max_qty'] > 1 ) :
			?>
			<form class="serv-rsvp__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="serv_update">
				<input type="hidden" name="serv_response" value="going">
				<input type="hidden" name="serv_token" value="<?php echo esc_attr( $a['token'] ); ?>">
				<?php self::token_field( 'serv_update_' . $a['id'] ); ?>
				<?php $this->bring_fields( $event_id, $s['max_qty'], max( 0, min( $s['max_qty'], $a['quantity'] ) - 1 ) ); ?>
				<p><button type="submit" class="serv-rsvp__submit"><?php esc_html_e( 'Update my registration', 'simple-event-rsvp' ); ?></button></p>
			</form>
			<?php
		endif;

		printf(
			'<p class="serv-rsvp__cancel-link"><a href="%s">%s</a></p>',
			esc_url( Mailer::cancel_url( $a ) ),
			esc_html__( 'Cancel my registration', 'simple-event-rsvp' )
		);
	}

	/*
	 * Form handlers. The forms are also shown to visitors who are not logged in and on cached
	 * pages, so they carry the plugin's own form token (see form_token()) instead of a
	 * WordPress nonce; every handler checks it with verify_form_token() before changing
	 * anything. Reading the event/attendee id first is needed to know which token to check.
	 */
	// phpcs:disable WordPress.Security.NonceVerification.Missing

	public function handle_submit(): void {
		$event_id = absint( $_POST['serv_event'] ?? 0 );
		if ( ! $event_id || EventSettings::POST_TYPE !== get_post_type( $event_id ) || 'publish' !== get_post_status( $event_id ) ) {
			$this->back( home_url( '/' ), 'error' );
		}
		$url   = (string) get_permalink( $event_id );
		$nonce = sanitize_text_field( wp_unslash( $_POST['_serv_nonce'] ?? '' ) );
		if ( ! self::verify_form_token( $nonce, 'serv_rsvp_' . $event_id ) ) {
			$this->back( $url, 'expired' );
		}
		if ( ! empty( $_POST['serv_website'] ) ) { // Honeypot: pretend it worked.
			$this->back( $url, 'received' );
		}
		if ( ! RateLimit::hit() ) {
			$this->back( $url, 'ratelimited' );
		}

		$s = EventSettings::get( $event_id );
		if ( ! $s['enabled'] || 'open' !== EventSettings::window_state( $event_id, $s ) ) {
			$this->back( $url, 'closed' );
		}

		$name   = mb_substr( sanitize_text_field( wp_unslash( $_POST['serv_name'] ?? '' ) ), 0, 190 );
		$email  = strtolower( sanitize_email( wp_unslash( $_POST['serv_email'] ?? '' ) ) );
		$qty    = self::posted_qty( $s['max_qty'] );
		$fields = $this->collect_fields( $s['fields'] );
		if ( '' === $name || ! is_email( $email ) || null === $fields ) {
			$this->back( $url, 'missing' );
		}

		if ( ! self::require_confirmation() ) {
			[ $msg, $token ] = $this->register( $event_id, $name, $email, $qty, $fields );
			$this->back( $url, $msg, $token );
		}

		// Double opt-in. Nothing is stored in the attendee table and no seat is taken until the
		// owner of the address confirms. The visitor always sees the same message, so the form
		// does not reveal whether an address is already registered.
		$existing = DB::find_by_email( $event_id, $email );
		if ( $existing && 'not_going' !== $existing['status'] ) {
			Mailer::reminder( $existing );
		} else {
			$key     = bin2hex( random_bytes( 16 ) );
			$pending = [
				'event_id' => $event_id,
				'status'   => '',
				'quantity' => $qty,
				'name'     => $name,
				'email'    => $email,
				'fields'   => $fields,
				'token'    => '',
			];
			set_transient( self::PENDING_PREFIX . $key, $pending, self::PENDING_TTL );
			Mailer::confirm_request( $pending, $key );
		}
		$this->back( $url, 'checkemail' );
	}

	/** POST from the "Confirm registration" box (link in the confirmation email). */
	public function handle_confirm(): void {
		$key      = sanitize_key( wp_unslash( $_POST['serv_key'] ?? '' ) );
		$event_id = absint( $_POST['serv_event'] ?? 0 );
		$fallback = $event_id && EventSettings::POST_TYPE === get_post_type( $event_id ) ? (string) get_permalink( $event_id ) : home_url( '/' );
		$p        = self::pending( $key );
		if ( ! $p || $p['event_id'] !== $event_id ) {
			$this->back( $fallback, 'linkexpired' );
		}
		$url   = (string) get_permalink( $event_id );
		$retry = add_query_arg( 'serv_confirm', $key, $url );
		$nonce = sanitize_text_field( wp_unslash( $_POST['_serv_nonce'] ?? '' ) );
		if ( ! self::verify_form_token( $nonce, 'serv_confirm_' . $key ) ) {
			$this->back( $retry, 'expired' );
		}

		$s = EventSettings::get( $event_id );
		if ( ! $s['enabled'] || 'publish' !== get_post_status( $event_id ) || 'open' !== EventSettings::window_state( $event_id, $s ) ) {
			delete_transient( self::PENDING_PREFIX . $key );
			$this->back( $url, 'closed' );
		}

		// Re-apply today's limits: the settings may have changed since the form was sent.
		$qty             = max( 1, min( $s['max_qty'], (int) $p['quantity'] ) );
		[ $msg, $token ] = $this->register( $event_id, (string) $p['name'], (string) $p['email'], $qty, (array) $p['fields'] );
		if ( 'busy' === $msg ) {
			$this->back( $retry, 'busy' ); // Keep the pending registration so the visitor can retry.
		}
		delete_transient( self::PENDING_PREFIX . $key );
		$this->back( $url, $msg, $token );
	}

	/**
	 * Place a (verified) registration. Sends the emails.
	 *
	 * @return array{0:string,1:string} [message code, attendee token or '']
	 */
	private function register( int $event_id, string $name, string $email, int $qty, array $fields ): array {
		if ( ! DB::lock( $event_id ) ) {
			return [ 'busy', '' ];
		}
		$attendee = null;
		$existing = null;
		$promoted = [];
		try {
			// Free seats go to the waitlist first, so newcomers can't jump the queue.
			$promoted = Rsvp::promote_waitlist( $event_id );
			$existing = DB::find_by_email( $event_id, $email );
			if ( $existing && 'not_going' === $existing['status'] ) {
				// Registering again after cancelling: reuse the row (and its links).
				$status = Rsvp::placement( $event_id, $qty, $existing['id'] );
				if ( '' !== $status ) {
					DB::update(
						$existing['id'],
						[
							'status'   => $status,
							'quantity' => $qty,
							'name'     => $name,
							'fields'   => $fields,
						]
					);
					$attendee = DB::get( $existing['id'] );
				}
				$existing = null;
			} elseif ( ! $existing ) {
				$status = Rsvp::placement( $event_id, $qty );
				if ( '' !== $status ) {
					$attendee = DB::get(
						DB::insert(
							[
								'event_id' => $event_id,
								'status'   => $status,
								'quantity' => $qty,
								'name'     => $name,
								'email'    => $email,
								'fields'   => $fields,
							]
						)
					);
				}
			}
		} finally {
			DB::unlock( $event_id );
		}
		Mailer::promoted_many( $promoted );

		if ( $existing ) {
			Mailer::reminder( $existing );
			return [ 'duplicate', '' ];
		}
		if ( ! $attendee ) {
			return [ 'full', '' ];
		}

		Mailer::confirmation( $attendee );
		Mailer::organizer( $attendee, 'received' );
		return [ $attendee['status'], $attendee['token'] ];
	}

	/** Is email confirmation (double opt-in) required for new registrations? */
	public static function require_confirmation(): bool {
		if ( self::manager_skips_confirmation() ) {
			return false; // Event managers registering someone by hand.
		}
		return self::confirmation_enabled();
	}

	/** Is email confirmation switched on in the settings (ignoring who is logged in)? */
	private static function confirmation_enabled(): bool {
		$o  = get_option( RateLimit::OPTION, [] );
		$on = ! is_array( $o ) || ! array_key_exists( 'confirm', $o ) || ! empty( $o['confirm'] );
		return (bool) apply_filters( 'serv_require_confirmation', $on );
	}

	/** Logged-in event managers register people directly, without the confirmation email. */
	private static function manager_skips_confirmation(): bool {
		return current_user_can( Admin::capability() );
	}

	/** Pending (unconfirmed) registration by its key from the confirmation link. */
	private static function pending( string $key ): ?array {
		if ( 32 !== strlen( $key ) || ! ctype_xdigit( $key ) ) {
			return null;
		}
		$p = get_transient( self::PENDING_PREFIX . $key );
		return is_array( $p ) && isset( $p['event_id'], $p['email'] ) ? $p : null;
	}

	public function handle_update(): void {
		$token = sanitize_text_field( wp_unslash( $_POST['serv_token'] ?? '' ) );
		$a     = DB::get_by_token( $token );
		if ( ! $a ) {
			$this->back( home_url( '/' ), 'error' );
		}
		$event_id = $a['event_id'];
		$url      = (string) get_permalink( $event_id );
		$nonce    = sanitize_text_field( wp_unslash( $_POST['_serv_nonce'] ?? '' ) );
		if ( ! self::verify_form_token( $nonce, 'serv_update_' . $a['id'] ) ) {
			$this->back( $url, 'expired', $a['token'] );
		}

		$s     = EventSettings::get( $event_id );
		$open  = 'open' === EventSettings::window_state( $event_id, $s );
		$going = 'going' === sanitize_key( $_POST['serv_response'] ?? '' );
		if ( $going && ( ! $open || ! $s['enabled'] ) ) {
			$this->back( $url, 'closed', $a['token'] );
		}
		$qty = $going ? self::posted_qty( $s['max_qty'] ) : 0;

		if ( ! DB::lock( $event_id ) ) {
			$this->back( $url, 'busy', $a['token'] );
		}
		$msg      = 'updated';
		$promoted = [];
		$changed  = false;
		try {
			if ( $going ) {
				// Waitlisted people get free seats before anyone changes or re-registers.
				$promoted = Rsvp::promote_waitlist( $event_id );
			}
			$a = DB::get( $a['id'] ) ?? $a; // Re-read under lock.
			if ( ! $going ) {
				if ( 'not_going' !== $a['status'] ) {
					$was_going = 'going' === $a['status'];
					DB::update(
						$a['id'],
						[
							'status'   => 'not_going',
							'quantity' => 0,
						]
					);
					$changed = true;
					if ( $was_going ) {
						$promoted = Rsvp::promote_waitlist( $event_id );
					}
				}
			} elseif ( $qty !== $a['quantity'] || 'not_going' === $a['status'] ) {
				if ( 'going' === $a['status'] && $qty <= $a['quantity'] ) {
					$place = 'going'; // Fewer seats always fit.
				} else {
					// A waitlisted attendee keeps their place in the queue: only people ahead of them count.
					$place = Rsvp::placement( $event_id, $qty, $a['id'], 'waitlist' === $a['status'] ? $a : null );
				}
				if ( 'going' === $a['status'] && 'going' !== $place ) {
					$msg = 'nospace'; // Never drop someone from "going" to the waitlist for asking for more seats.
				} elseif ( '' === $place ) {
					$msg = 'full';
				} else {
					$shrunk = 'going' === $a['status'] && $qty < $a['quantity'];
					DB::update(
						$a['id'],
						[
							'status'   => $place,
							'quantity' => $qty,
						]
					);
					$changed = true;
					if ( $shrunk ) {
						$promoted = array_merge( $promoted, Rsvp::promote_waitlist( $event_id ) );
					}
				}
			}
		} finally {
			DB::unlock( $event_id );
		}

		if ( $changed ) {
			$a = DB::get( $a['id'] ) ?? $a;
			if ( 'not_going' === $a['status'] ) {
				Mailer::cancelled( $a );
				Mailer::organizer( $a, 'cancelled' );
				$msg = 'cancelled';
			} else {
				Mailer::confirmation( $a );
				Mailer::organizer( $a, 'changed' );
				$msg = $a['status'];
			}
		}
		Mailer::promoted_many( $promoted );
		$this->back( $url, $msg, $a['token'] );
	}

	/**
	 * Validated custom field values keyed by label, or null if a required one is missing.
	 */
	private function collect_fields( array $defs ): ?array {
		$posted = isset( $_POST['serv_f'] ) && is_array( $_POST['serv_f'] ) ? wp_unslash( $_POST['serv_f'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised per field below.
		$out    = [];
		foreach ( $defs as $i => $f ) {
			$raw = $posted[ $i ] ?? '';
			$raw = is_string( $raw ) ? $raw : '';
			$val = match ( $f['type'] ) {
				'checkbox' => '' !== $raw ? __( 'Yes', 'simple-event-rsvp' ) : __( 'No', 'simple-event-rsvp' ),
				'textarea' => sanitize_textarea_field( $raw ),
				'select'   => in_array( $raw, $f['options'], true ) ? $raw : '',
				default    => sanitize_text_field( $raw ),
			};
			$empty = 'checkbox' === $f['type'] ? '' === $raw : '' === $val;
			if ( $f['required'] && $empty ) {
				return null;
			}
			$out[ $f['label'] ] = $val;
		}
		return $out;
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	private function back( string $url, string $msg, string $token = '' ): never {
		$args = [ 'serv_msg' => $msg ];
		if ( '' !== $token ) {
			$args['serv_manage'] = $token;
		}
		wp_safe_redirect( add_query_arg( $args, $url ) . '#serv-rsvp', 303 );
		exit;
	}
}
