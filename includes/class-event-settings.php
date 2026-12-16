<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Per-event RSVP settings, stored as post meta on tribe_events posts.
 */
final class EventSettings {

	public const POST_TYPE = 'tribe_events';

	/** Upper limit for "close X hours before the event starts" (one year). */
	public const MAX_CLOSE_HOURS = 8760;

	public static function boot(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ self::class, 'add_meta_box' ] );
		add_action( 'save_post_' . self::POST_TYPE, [ self::class, 'save' ] );
		add_action( 'before_delete_post', [ self::class, 'on_delete' ] );
	}

	/**
	 * @return array{enabled:bool,capacity:int,waitlist:bool,max_qty:int,opens:string,closes:string,fields_raw:string,fields:array,notify:string,price:string,close_hours:int}
	 */
	public static function get( int $event_id ): array {
		$raw      = (string) get_post_meta( $event_id, '_serv_fields', true );
		$capacity = max( 0, (int) get_post_meta( $event_id, '_serv_capacity', true ) );
		$max_qty  = max( 1, (int) get_post_meta( $event_id, '_serv_max_qty', true ) );
		if ( $capacity > 0 ) {
			$max_qty = min( $max_qty, $capacity ); // A group larger than the event could never get in.
		}
		return [
			'enabled'     => '1' === get_post_meta( $event_id, '_serv_enabled', true ),
			'capacity'    => $capacity,
			'waitlist'    => '1' === get_post_meta( $event_id, '_serv_waitlist', true ),
			'max_qty'     => $max_qty,
			'opens'       => (string) get_post_meta( $event_id, '_serv_opens', true ),
			'closes'      => (string) get_post_meta( $event_id, '_serv_closes', true ),
			'fields_raw'  => $raw,
			'fields'      => self::parse_fields( $raw ),
			'notify'      => (string) get_post_meta( $event_id, '_serv_notify', true ),
			'close_hours' => min( self::MAX_CLOSE_HOURS, max( 0, (int) get_post_meta( $event_id, '_serv_close_hours', true ) ) ),
			'price'       => self::parse_price( (string) get_post_meta( $event_id, '_serv_price', true ) ),
		];
	}

	/**
	 * Normalise a price typed by an editor ("12,50", "12.5", "1.200,00", "€ 8") to "12.50".
	 * Anything that is not a positive amount becomes "" (free).
	 */
	public static function parse_price( string $value ): string {
		if ( str_contains( $value, '-' ) ) {
			return ''; // Negative amounts are not prices.
		}
		$value = preg_replace( '/[^0-9.,]/', '', $value ) ?? '';
		if ( '' === $value ) {
			return '';
		}
		// The last "," or "." followed by one or two digits is the decimal separator; others group thousands.
		if ( preg_match( '/^(.*)[.,](\d{1,2})$/', $value, $m ) ) {
			$value = str_replace( [ '.', ',' ], '', $m[1] ) . '.' . $m[2];
		} else {
			$value = str_replace( [ '.', ',' ], '', $value );
		}
		$amount = (float) $value;
		return $amount > 0 ? number_format( $amount, 2, '.', '' ) : '';
	}

	/** The currency set in the RSVP settings, e.g. "€" or "CHF". */
	public static function currency(): string {
		$o = get_option( RateLimit::OPTION, [] );
		$c = is_array( $o ) && isset( $o['currency'] ) ? trim( (string) $o['currency'] ) : '';
		return '' !== $c ? $c : '€';
	}

	/** The price as shown to attendees: "12,50 €", or "free" for no price or 0. */
	public static function price_label( string $price ): string {
		$amount = (float) self::parse_price( $price );
		if ( $amount <= 0 ) {
			return __( 'free', 'simple-event-rsvp' );
		}
		$decimals = floor( $amount ) === $amount ? 0 : 2;
		/* translators: 1: amount, 2: currency */
		return sprintf( __( '%1$s %2$s', 'simple-event-rsvp' ), number_format_i18n( $amount, $decimals ), self::currency() );
	}

	/**
	 * One field per line: "Label | type | required".
	 * type: text (default), textarea, checkbox, select:Option A,Option B, info
	 * An "info" line is no field: its text is shown at that place in the form and nothing is stored.
	 *
	 * @return list<array{label:string,type:string,options:list<string>,required:bool}>
	 */
	public static function parse_fields( string $raw ): array {
		$out  = [];
		$seen = [];
		foreach ( preg_split( '/\R/', $raw ) ?: [] as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line ) );
			$label = sanitize_text_field( $parts[0] );
			if ( '' === $label ) {
				continue;
			}
			$spec    = $parts[1] ?? 'text';
			$options = [];
			if ( 0 === stripos( $spec, 'select:' ) ) {
				$options = array_values( array_filter( array_map( 'trim', explode( ',', substr( $spec, 7 ) ) ), static fn( string $o ): bool => '' !== $o ) );
				$type    = $options ? 'select' : 'text';
			} else {
				$spec = strtolower( $spec );
				$type = in_array( $spec, [ 'text', 'textarea', 'checkbox', 'info' ], true ) ? $spec : 'text';
			}
			if ( 'info' === $type ) {
				$out[] = [
					'label'    => $label,
					'type'     => 'info',
					'options'  => [],
					'required' => false,
				];
				continue; // Not an answer, so it takes no label from the fields below.
			}
			// Answers are stored by label, so labels must be unique: "Phone", "Phone (2)", ...
			$base = $label;
			$n    = 1;
			while ( isset( $seen[ strtolower( $label ) ] ) ) {
				$label = $base . ' (' . ( ++$n ) . ')';
			}
			$seen[ strtolower( $label ) ] = true;
			$required                     = in_array( 'required', array_map( 'strtolower', array_slice( $parts, 2 ) ), true );
			$out[]                        = [
				'label'    => $label,
				'type'     => $type,
				'options'  => $options,
				'required' => $required,
			];
		}
		return $out;
	}

	public static function parse_local( string $value ): ?\DateTimeImmutable {
		if ( '' === $value ) {
			return null;
		}
		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, wp_timezone() );
		return $dt ?: null;
	}

	/**
	 * The two ends of the RSVP window: label, and the time used when only a date is given.
	 *
	 * @return array<'opens'|'closes',array{string,string}>
	 */
	private static function window_fields(): array {
		return [
			'opens'  => [ __( 'Opens', 'simple-event-rsvp' ), '00:00' ],
			'closes' => [ __( 'Closes', 'simple-event-rsvp' ), '23:59' ],
		];
	}

	/**
	 * Combine a date field (Y-m-d) and a 24-hour time field into the stored "Y-m-d\TH:i".
	 * The time may be "9", "9:5", "0930" or "09:30"; an empty time uses $default_time.
	 * Returns "" when there is no date or the input is not a valid date and time.
	 */
	public static function join_local( string $date, string $time, string $default_time ): string {
		$date = trim( $date );
		$time = trim( $time );
		if ( '' === $date ) {
			return '';
		}
		if ( '' === $time ) {
			$time = $default_time;
		} elseif ( preg_match( '/^(\d{1,2})(?:[:.h]?(\d{1,2}))?$/', $time, $m ) ) {
			$time = sprintf( '%02d:%02d', (int) $m[1], (int) ( $m[2] ?? 0 ) );
		} else {
			return '';
		}
		$value = $date . 'T' . $time;
		$dt    = self::parse_local( $value );
		return $dt && $dt->format( 'Y-m-d\TH:i' ) === $value ? $value : ''; // Rejects impossible times and dates such as 25 o'clock or 30 February.
	}

	/** @return 'open'|'not_yet'|'closed' */
	public static function window_state( int $event_id, array $s ): string {
		$now    = current_datetime();
		$opens  = self::parse_local( $s['opens'] );
		$closes = self::parse_local( $s['closes'] );
		if ( $opens && $now < $opens ) {
			return 'not_yet';
		}
		if ( $closes && $now > $closes ) {
			return 'closed';
		}
		$hours = (int) ( $s['close_hours'] ?? 0 );
		$start = (string) get_post_meta( $event_id, '_EventStartDateUTC', true );
		if ( $hours > 0 && '' !== $start ) {
			$start_ts = strtotime( $start . ' UTC' );
			if ( false !== $start_ts && $now->getTimestamp() >= $start_ts - $hours * HOUR_IN_SECONDS ) {
				return 'closed';
			}
		}
		$end = (string) get_post_meta( $event_id, '_EventEndDateUTC', true );
		if ( '' !== $end ) {
			$end_ts = strtotime( $end . ' UTC' );
			if ( false !== $end_ts && $end_ts < time() ) {
				return 'closed';
			}
		}
		return 'open';
	}

	public static function add_meta_box(): void {
		add_meta_box( 'serv_rsvp', __( 'RSVP', 'simple-event-rsvp' ), [ self::class, 'render_meta_box' ], self::POST_TYPE, 'normal', 'default' );
	}

	public static function render_meta_box( \WP_Post $post ): void {
		$s = self::get( $post->ID );
		$c = DB::counts( $post->ID );
		wp_nonce_field( 'serv_save_meta', 'serv_meta_nonce' );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'RSVP', 'simple-event-rsvp' ); ?></th>
				<td>
					<label><input type="checkbox" name="serv_enabled" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'Enable RSVP for this event', 'simple-event-rsvp' ); ?></label>
					<?php if ( $c['going_rsvps'] || $c['waitlist_rsvps'] || $c['not_going'] ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: people going, 2: people on waitlist, 3: cancelled registrations */
								esc_html__( 'Currently: %1$d going, %2$d on the waitlist, %3$d cancelled.', 'simple-event-rsvp' ),
								(int) $c['going'],
								(int) $c['waitlist'],
								(int) $c['not_going']
							);
							?>
							<a href="<?php echo esc_url( Admin::page_url( $post->ID ) ); ?>"><?php esc_html_e( 'View attendees', 'simple-event-rsvp' ); ?></a>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="serv_capacity"><?php esc_html_e( 'Capacity', 'simple-event-rsvp' ); ?></label></th>
				<td>
					<input type="number" min="0" step="1" id="serv_capacity" name="serv_capacity" value="<?php echo esc_attr( (string) $s['capacity'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Total number of people. 0 = unlimited.', 'simple-event-rsvp' ); ?></p>
					<label><input type="checkbox" name="serv_waitlist" value="1" <?php checked( $s['waitlist'] ); ?>> <?php esc_html_e( 'Offer a waitlist when full (people are moved up automatically when spots free up)', 'simple-event-rsvp' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="serv_price"><?php esc_html_e( 'Price', 'simple-event-rsvp' ); ?></label></th>
				<td>
					<input type="text" inputmode="decimal" id="serv_price" name="serv_price" value="<?php echo esc_attr( '' === $s['price'] ? '' : number_format_i18n( (float) $s['price'], 2 ) ); ?>" class="small-text" placeholder="0"> <?php echo esc_html( self::currency() ); ?>
					<p class="description"><?php esc_html_e( 'Per person. Empty or 0 is shown as free. The currency is set in the RSVP settings.', 'simple-event-rsvp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="serv_max_qty"><?php esc_html_e( 'People per RSVP', 'simple-event-rsvp' ); ?></label></th>
				<td>
					<input type="number" min="1" max="50" step="1" id="serv_max_qty" name="serv_max_qty" value="<?php echo esc_attr( (string) $s['max_qty'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Maximum number of people one person can register (including themselves). Never more than the capacity.', 'simple-event-rsvp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'RSVP window', 'simple-event-rsvp' ); ?></th>
				<td>
					<?php foreach ( self::window_fields() as $key => [ $label, $default_time ] ) : ?>
						<?php $dt = self::parse_local( $s[ $key ] ); ?>
						<span style="display:inline-block;margin:0 1.5em .5em 0">
							<label for="serv_<?php echo esc_attr( $key ); ?>_date"><?php echo esc_html( $label ); ?></label>
							<input type="date" id="serv_<?php echo esc_attr( $key ); ?>_date" name="serv_<?php echo esc_attr( $key ); ?>_date" value="<?php echo esc_attr( $dt ? $dt->format( 'Y-m-d' ) : '' ); ?>">
							<?php
							/* translators: %s: "Opens" or "Closes" */
							$time_label = sprintf( __( '%s: time (24-hour)', 'simple-event-rsvp' ), $label );
							?>
							<input type="text" name="serv_<?php echo esc_attr( $key ); ?>_time" value="<?php echo esc_attr( $dt ? $dt->format( 'H:i' ) : '' ); ?>" size="5" maxlength="5" inputmode="numeric" pattern="([01]?[0-9]|2[0-3])(:?[0-5][0-9])?" placeholder="<?php echo esc_attr( $default_time ); ?>" title="<?php esc_attr_e( 'Time in 24-hour format, e.g. 18:30', 'simple-event-rsvp' ); ?>" aria-label="<?php echo esc_attr( $time_label ); ?>">
						</span>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Optional, in the site time zone. Time in 24-hour format (HH:MM); without a time, registration opens at 00:00 and closes at 23:59. RSVPs always close when the event ends.', 'simple-event-rsvp' ); ?></p>
					<p>
						<label>
							<?php
							printf(
								/* translators: %s: number input */
								esc_html__( 'Close registration %s hours before the event starts', 'simple-event-rsvp' ),
								'<input type="number" min="0" max="' . esc_attr( (string) self::MAX_CLOSE_HOURS ) . '" step="1" class="small-text" name="serv_close_hours" value="' . esc_attr( (string) $s['close_hours'] ) . '">'
							);
							?>
						</label>
					</p>
					<p class="description"><?php esc_html_e( '0 = no early closing. If a closing date is also set, whichever comes first applies.', 'simple-event-rsvp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="serv_fields"><?php esc_html_e( 'Extra attendee fields', 'simple-event-rsvp' ); ?></label></th>
				<td>
					<textarea id="serv_fields" name="serv_fields" rows="5" class="large-text code" placeholder="Phone | text | required&#10;Please bring your own cup. | info&#10;Dietary needs | select:None,Vegetarian,Vegan&#10;Comments | textarea&#10;I agree to the privacy policy | checkbox | required"><?php echo esc_textarea( $s['fields_raw'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One field per line: Label | type | required. Types: text, textarea, checkbox, select:Option A,Option B. With the type info, the text is only shown in the form at that place (no input). Name and email are always asked.', 'simple-event-rsvp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="serv_notify"><?php esc_html_e( 'Notify organizer', 'simple-event-rsvp' ); ?></label></th>
				<td>
					<input type="email" id="serv_notify" name="serv_notify" value="<?php echo esc_attr( $s['notify'] ); ?>" class="regular-text" placeholder="events@example.com">
					<p class="description"><?php esc_html_e( 'Optional. Gets an email for every new or changed RSVP.', 'simple-event-rsvp' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function save( int $post_id ): void {
		if ( ! isset( $_POST['serv_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['serv_meta_nonce'] ) ), 'serv_save_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$before = self::get( $post_id );

		self::set_flag( $post_id, '_serv_enabled', ! empty( $_POST['serv_enabled'] ) );
		self::set_flag( $post_id, '_serv_waitlist', ! empty( $_POST['serv_waitlist'] ) );
		update_post_meta( $post_id, '_serv_capacity', absint( $_POST['serv_capacity'] ?? 0 ) );
		$price = self::parse_price( sanitize_text_field( wp_unslash( $_POST['serv_price'] ?? '' ) ) );
		if ( '' === $price ) {
			delete_post_meta( $post_id, '_serv_price' );
		} else {
			update_post_meta( $post_id, '_serv_price', $price );
		}
		update_post_meta( $post_id, '_serv_max_qty', min( 50, max( 1, absint( $_POST['serv_max_qty'] ?? 1 ) ) ) );

		foreach ( self::window_fields() as $key => [ , $default_time ] ) {
			$date = sanitize_text_field( wp_unslash( $_POST[ 'serv_' . $key . '_date' ] ?? '' ) );
			$time = sanitize_text_field( wp_unslash( $_POST[ 'serv_' . $key . '_time' ] ?? '' ) );
			update_post_meta( $post_id, '_serv_' . $key, self::join_local( $date, $time, $default_time ) );
		}
		$close_hours = min( self::MAX_CLOSE_HOURS, absint( $_POST['serv_close_hours'] ?? 0 ) );
		if ( $close_hours > 0 ) {
			update_post_meta( $post_id, '_serv_close_hours', $close_hours );
		} else {
			delete_post_meta( $post_id, '_serv_close_hours' );
		}

		update_post_meta( $post_id, '_serv_fields', sanitize_textarea_field( wp_unslash( $_POST['serv_fields'] ?? '' ) ) );
		update_post_meta( $post_id, '_serv_notify', sanitize_email( wp_unslash( $_POST['serv_notify'] ?? '' ) ) );

		// Capacity raised (or removed): move people up from the waitlist.
		$after = self::get( $post_id );
		if ( $after['enabled'] && ( 0 === $after['capacity'] || $after['capacity'] > $before['capacity'] ) && DB::lock( $post_id ) ) {
			try {
				$promoted = Rsvp::promote_waitlist( $post_id );
			} finally {
				DB::unlock( $post_id );
			}
			Mailer::promoted_many( $promoted );
		}
	}

	private static function set_flag( int $post_id, string $key, bool $on ): void {
		if ( $on ) {
			update_post_meta( $post_id, $key, '1' );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	public static function on_delete( int $post_id ): void {
		if ( self::POST_TYPE === get_post_type( $post_id ) ) {
			DB::delete_for_event( $post_id );
		}
	}
}
