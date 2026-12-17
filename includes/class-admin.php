<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * RSVP → Attendees screen, CSV export and the events list column.
 */
final class Admin {

	public const SLUG = 'serv-attendees';

	private ?Attendees_Table $table = null;

	public static function capability(): string {
		return (string) apply_filters( 'serv_capability', 'edit_tribe_events' );
	}

	/** Site-wide RSVP settings (email templates, spam protection). */
	public static function settings_capability(): string {
		return (string) apply_filters( 'serv_settings_capability', 'manage_options' );
	}

	/**
	 * May the current user see and manage this event's attendees? Needs the general
	 * capability and the right to edit this particular event (TEC gives Contributors
	 * edit_tribe_events, but only for their own unpublished events).
	 */
	public static function can_manage_event( int $event_id ): bool {
		return $event_id > 0
			&& EventSettings::POST_TYPE === get_post_type( $event_id )
			&& current_user_can( self::capability() )
			&& current_user_can( 'edit_post', $event_id );
	}

	public static function page_url( int $event_id = 0, array $extra = [] ): string {
		$args = [ 'page' => self::SLUG ];
		if ( $event_id ) {
			$args['event'] = $event_id;
		}
		return add_query_arg( $args + $extra, admin_url( 'admin.php' ) );
	}

	public function boot(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_init', [ self::class, 'redirect_old_urls' ] );
		add_action( 'admin_post_serv_export', [ $this, 'export' ] );
		add_action( 'admin_post_serv_broadcast', [ $this, 'broadcast' ] );
		add_filter( 'manage_' . EventSettings::POST_TYPE . '_posts_columns', [ $this, 'add_column' ] );
		add_action( 'manage_' . EventSettings::POST_TYPE . '_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
	}

	public function menu(): void {
		$hook = add_menu_page(
			__( 'RSVP Attendees', 'simple-event-rsvp' ),
			__( 'RSVP', 'simple-event-rsvp' ),
			self::capability(),
			self::SLUG,
			[ $this, 'render_page' ],
			'dashicons-groups',
			7
		);
		// Same slug as the parent: renames the first submenu item from "RSVP" to "Attendees".
		add_submenu_page(
			self::SLUG,
			__( 'RSVP Attendees', 'simple-event-rsvp' ),
			__( 'Attendees', 'simple-event-rsvp' ),
			self::capability(),
			self::SLUG,
			[ $this, 'render_page' ]
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, [ $this, 'load_page' ] );
		}
	}

	/**
	 * Up to 1.8.4 the plugin's pages were under the Events menu
	 * (edit.php?post_type=tribe_events&page=…). Send old bookmarks to the new place.
	 */
	public static function redirect_old_urls(): void {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		if ( 'edit.php' !== $pagenow || ! in_array( $page, [ self::SLUG, Settings::SLUG ], true ) ) {
			return;
		}
		$args = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		// phpcs:enable
		unset( $args['post_type'] );
		wp_safe_redirect( add_query_arg( urlencode_deep( $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function load_page(): void {
		require_once __DIR__ . '/class-attendees-table.php';
		$this->handle_actions();
		add_screen_option(
			'per_page',
			[
				'label'   => __( 'Attendees per page', 'simple-event-rsvp' ),
				'default' => 50,
				'option'  => 'serv_attendees_per_page',
			]
		);
		add_filter( 'set_screen_option_serv_attendees_per_page', static fn( $keep, $option, $value ) => (int) $value, 10, 3 );
	}

	private function handle_actions(): void {
		$event_id = absint( $_REQUEST['event'] ?? 0 );
		if ( ! self::can_manage_event( $event_id ) ) {
			return;
		}

		$action = '';
		$ids    = [];
		if ( ! empty( $_GET['serv_action'] ) && ! empty( $_GET['attendee'] ) && ! is_array( $_GET['attendee'] ) ) {
			$id = absint( $_GET['attendee'] );
			check_admin_referer( 'serv_row_' . $id );
			$action = sanitize_key( $_GET['serv_action'] );
			$ids    = [ $id ];
		} elseif ( ! empty( $_REQUEST['attendee'] ) && is_array( $_REQUEST['attendee'] ) ) {
			$action = sanitize_key( $_REQUEST['action'] ?? '-1' );
			if ( '' === $action || '1' === $action ) { // "-1" sanitises to "1".
				$action = sanitize_key( $_REQUEST['action2'] ?? '' );
			}
			check_admin_referer( 'bulk-serv_attendees' );
			$ids = array_filter( array_map( 'absint', (array) $_REQUEST['attendee'] ) );
		}
		if ( ! $ids || ! in_array( $action, [ 'going', 'waitlist', 'not_going', 'delete' ], true ) ) {
			return;
		}

		if ( ! DB::lock( $event_id ) ) {
			wp_die( esc_html__( 'Could not lock the event, please try again.', 'simple-event-rsvp' ) );
		}
		$freed    = false;
		$manual   = [];
		$promoted = [];
		$done     = 0;
		try {
			foreach ( $ids as $id ) {
				$a = DB::get( $id );
				if ( ! $a || $a['event_id'] !== $event_id ) {
					continue;
				}
				if ( 'going' === $a['status'] && 'going' !== $action ) {
					$freed = true; // Moved to the waitlist (back of the queue), cancelled or deleted.
				}
				if ( 'delete' === $action ) {
					DB::delete( $id );
				} else {
					$data = [ 'status' => $action ];
					if ( 'not_going' === $action ) {
						$data['quantity'] = 0;
					} elseif ( 0 === $a['quantity'] ) {
						$data['quantity'] = 1;
					}
					DB::update( $id, $data );
					if ( 'going' === $action && 'waitlist' === $a['status'] ) {
						$manual[] = array_merge( $a, $data );
					}
				}
				++$done;
			}
			if ( $freed ) {
				$promoted = Rsvp::promote_waitlist( $event_id );
			}
		} finally {
			DB::unlock( $event_id );
		}
		Mailer::promoted_many( array_merge( $manual, $promoted ) );

		$status = sanitize_key( $_REQUEST['status'] ?? '' );
		wp_safe_redirect(
			self::page_url(
				$event_id,
				array_filter(
					[
						'status'        => $status,
						'serv_done'     => $done,
						'serv_promoted' => count( $promoted ),
					]
				)
			)
		);
		exit;
	}

	/** RSVP-enabled events the current user may manage. */
	private static function rsvp_events(): array {
		$events = get_posts(
			[
				'post_type'                    => EventSettings::POST_TYPE,
				'post_status'                  => [ 'publish', 'future', 'draft', 'pending', 'private' ],
				'numberposts'                  => (int) apply_filters( 'serv_admin_events_limit', 500 ),
				'tribe_suppress_query_filters' => true,
				'meta_query'                   => [ // phpcs:ignore WordPress.DB.SlowDBQuery
					'enabled' => [
			'key'   => '_serv_enabled',
			'value' => '1',
					],
					'start'   => [
					'key'     => '_EventStartDate',
					'compare' => 'EXISTS',
					],
				],
				'orderby'                      => [ 'start' => 'DESC' ],
			]
		);
		return array_values( array_filter( $events, static fn( \WP_Post $e ): bool => current_user_can( 'edit_post', $e->ID ) ) );
	}

	public function render_page(): void {
		$events   = self::rsvp_events();
		$event_id = absint( $_GET['event'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $event_id && $events ) {
			$event_id = $events[0]->ID;
		}
		// The list holds the newest RSVP_EVENTS_LIMIT events; older ones are reached by link
		// (e.g. from the events list column) and are added so the dropdown shows them.
		if ( $event_id && self::can_manage_event( $event_id ) && ! in_array( $event_id, wp_list_pluck( $events, 'ID' ), true ) ) {
			$current = get_post( $event_id );
			if ( $current ) {
				$events[] = $current;
			}
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'RSVP Attendees', 'simple-event-rsvp' ); ?></h1>
			<hr class="wp-header-end">
			<?php
			if ( ! $events && ! $event_id ) {
				echo '<p>' . esc_html__( "No events have RSVP enabled yet. Edit an event and tick 'Enable RSVP for this event' in the RSVP box.", 'simple-event-rsvp' ) . '</p></div>';
				return;
			}

			if ( isset( $_GET['serv_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$msg = sprintf(
					/* translators: %d: number of attendees */
					_n( '%d attendee updated.', '%d attendees updated.', absint( $_GET['serv_done'] ), 'simple-event-rsvp' ), // phpcs:ignore WordPress.Security.NonceVerification
					absint( $_GET['serv_done'] ) // phpcs:ignore WordPress.Security.NonceVerification
				);
				$promoted = absint( $_GET['serv_promoted'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
				if ( $promoted ) {
					/* translators: %d: number of attendees */
					$msg .= ' ' . sprintf( _n( '%d moved up from the waitlist and notified.', '%d moved up from the waitlist and notified.', $promoted, 'simple-event-rsvp' ), $promoted );
				}
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
			}
			$this->render_broadcast_notice();
			?>
			<form method="get" style="margin:1em 0">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="serv-event-select"><strong><?php esc_html_e( 'Event:', 'simple-event-rsvp' ); ?></strong></label>
				<select id="serv-event-select" name="event" onchange="this.form.submit()">
					<?php foreach ( $events as $e ) : ?>
						<?php $start = (string) get_post_meta( $e->ID, '_EventStartDate', true ); ?>
						<option value="<?php echo esc_attr( (string) $e->ID ); ?>" <?php selected( $e->ID, $event_id ); ?>>
							<?php echo esc_html( ( $start ? mysql2date( get_option( 'date_format' ), $start ) . ' — ' : '' ) . get_the_title( $e ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<noscript><?php submit_button( __( 'Show', 'simple-event-rsvp' ), 'secondary', '', false ); ?></noscript>
			</form>
			<?php
			if ( ! self::can_manage_event( $event_id ) ) {
				if ( EventSettings::POST_TYPE === get_post_type( $event_id ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'You are not allowed to manage the attendees of this event.', 'simple-event-rsvp' ) . '</p></div>';
				}
				echo '</div>';
				return;
			}
			$s = EventSettings::get( $event_id );
			$c = DB::counts( $event_id );
			?>
			<p>
				<?php
				printf(
					/* translators: 1: going, 2: capacity, 3: waitlist people, 4: cancelled registrations */
					esc_html__( 'Going: %1$d / %2$s · Waitlist: %3$d · Cancelled: %4$d', 'simple-event-rsvp' ),
					(int) $c['going'],
					esc_html( $s['capacity'] ? (string) $s['capacity'] : '∞' ),
					(int) $c['waitlist'],
					(int) $c['not_going']
				);
				?>
				&nbsp;
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=serv_export&event=' . $event_id ), 'serv_export_' . $event_id ) ); ?>"><?php esc_html_e( 'Export CSV', 'simple-event-rsvp' ); ?></a>
				<a class="button-link" href="<?php echo esc_url( (string) get_edit_post_link( $event_id ) ); ?>"><?php esc_html_e( 'Edit event', 'simple-event-rsvp' ); ?></a> ·
				<a class="button-link" href="<?php echo esc_url( (string) get_permalink( $event_id ) ); ?>"><?php esc_html_e( 'View event', 'simple-event-rsvp' ); ?></a>
			</p>
			<?php
			$this->table = new Attendees_Table( $event_id );
			$this->table->prepare_items();
			$this->table->views();
			?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="hidden" name="event" value="<?php echo esc_attr( (string) $event_id ); ?>">
				<?php if ( ! empty( $_GET['status'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( sanitize_key( $_GET['status'] ) ); // phpcs:ignore WordPress.Security.NonceVerification ?>">
				<?php endif; ?>
				<?php
				$this->table->search_box( __( 'Search attendees', 'simple-event-rsvp' ), 'serv-search' );
				$this->table->display();
				?>
			</form>
			<?php $this->render_broadcast_form( $event_id, $c ); ?>
		</div>
		<?php
	}

	private function render_broadcast_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['serv_test'] ) ) {
			$ok = '1' === $_GET['serv_test'];
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				$ok ? 'success' : 'error',
				esc_html( $ok ? __( 'Test email sent to your address.', 'simple-event-rsvp' ) : __( 'The test email could not be sent. Check your site\'s mail setup.', 'simple-event-rsvp' ) )
			);
		}
		if ( isset( $_GET['serv_queued'] ) ) {
			$queued = absint( $_GET['serv_queued'] );
			/* translators: %d: number of attendees */
			$msg = sprintf( _n( 'Message queued for %d attendee. It is sent in the background; see "Sent messages" below for progress.', 'Message queued for %d attendees. It is sent in the background; see "Sent messages" below for progress.', $queued, 'simple-event-rsvp' ), $queued );
			if ( ! empty( $_GET['serv_closed'] ) ) {
				$msg .= ' ' . __( 'RSVPs for this event are now closed.', 'simple-event-rsvp' );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		if ( isset( $_GET['serv_mail_error'] ) ) {
			$err = sanitize_key( $_GET['serv_mail_error'] );
			$txt = 'norecipients' === $err ? __( 'No attendees match the selected groups.', 'simple-event-rsvp' ) : __( 'Please enter a subject and a message and pick at least one group.', 'simple-event-rsvp' );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $txt ) . '</p></div>';
		}
		// phpcs:enable
	}

	private function render_broadcast_form( int $event_id, array $c ): void {
		$groups = [
			'going'     => [ __( 'Going', 'simple-event-rsvp' ), $c['going_rsvps'], true ],
			'waitlist'  => [ __( 'Waitlist', 'simple-event-rsvp' ), $c['waitlist_rsvps'], true ],
			'not_going' => [ DB::status_label( 'not_going' ), $c['not_going'], false ],
		];
		$log    = array_reverse( (array) get_post_meta( $event_id, '_serv_mail_log', false ) );
		?>
		<h2 id="serv-email"><?php esc_html_e( 'Email attendees', 'simple-event-rsvp' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Send a message to everyone in the selected groups, for example when the event is cancelled, moved or changed. Each attendee gets their own email; addresses are never shown to other attendees.', 'simple-event-rsvp' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="serv_broadcast">
			<input type="hidden" name="event" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php wp_nonce_field( 'serv_broadcast_' . $event_id ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Send to', 'simple-event-rsvp' ); ?></th>
					<td>
						<?php foreach ( $groups as $key => [ $label, $count, $default ] ) : ?>
							<label style="margin-right:1.5em"><input type="checkbox" name="serv_groups[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $default ); ?>> <?php echo esc_html( $label ); ?> (<?php echo (int) $count; ?>)</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="serv-mail-subject"><?php esc_html_e( 'Subject', 'simple-event-rsvp' ); ?></label></th>
					<td><input type="text" id="serv-mail-subject" name="serv_subject" class="large-text" required value="<?php echo esc_attr( __( 'Important update: {event}', 'simple-event-rsvp' ) ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="serv_mail_body"><?php esc_html_e( 'Message', 'simple-event-rsvp' ); ?></label></th>
					<td>
						<?php Settings::editor( __( "Hi {name},\n\nunfortunately we have to cancel {event} ({date}).\n\nWe're sorry for the inconvenience.", 'simple-event-rsvp' ), 'serv_mail_body', 'serv_message', 10 ); ?>
						<p class="description">
							<?php esc_html_e( 'Placeholders:', 'simple-event-rsvp' ); ?>
							<code>{name}</code> <code>{event}</code> <code>{date}</code> <code>{people}</code> <code>{status}</code> <code>{event_link}</code> <code>{cancel_link}</code>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Event cancelled?', 'simple-event-rsvp' ); ?></th>
					<td><label><input type="checkbox" name="serv_close" value="1"> <?php esc_html_e( 'Also close RSVPs for this event now, so nobody new can register', 'simple-event-rsvp' ); ?></label></td>
				</tr>
			</table>
			<p>
				<button type="submit" name="serv_test" value="1" class="button"><?php esc_html_e( 'Send test to me', 'simple-event-rsvp' ); ?></button>
				<button type="submit" class="button button-primary" onclick="return confirm('<?php echo esc_js( __( 'Send this message to all attendees in the selected groups now?', 'simple-event-rsvp' ) ); ?>')"><?php esc_html_e( 'Send to attendees', 'simple-event-rsvp' ); ?></button>
			</p>
		</form>
		<?php if ( $log ) : ?>
			<h3><?php esc_html_e( 'Sent messages', 'simple-event-rsvp' ); ?></h3>
			<table class="widefat striped" style="max-width:60em">
				<thead><tr><th><?php esc_html_e( 'Date', 'simple-event-rsvp' ); ?></th><th><?php esc_html_e( 'Subject', 'simple-event-rsvp' ); ?></th><th><?php esc_html_e( 'Groups', 'simple-event-rsvp' ); ?></th><th><?php esc_html_e( 'Sent', 'simple-event-rsvp' ); ?></th><th><?php esc_html_e( 'By', 'simple-event-rsvp' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( array_slice( $log, 0, 20 ) as $entry ) : ?>
					<?php
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$user = get_userdata( (int) ( $entry['user'] ?? 0 ) );
					?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $entry['time'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( (string) ( $entry['subject'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( implode( ', ', array_map( [ DB::class, 'status_label' ], (array) ( $entry['groups'] ?? [] ) ) ) ); ?></td>
						<td><?php self::render_log_progress( $entry ); ?></td>
						<td><?php echo esc_html( $user ? $user->display_name : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/** "Sent" column of the message log; also restarts stalled background jobs. */
	private static function render_log_progress( array $entry ): void {
		$sent   = (int) ( $entry['sent'] ?? 0 );
		$failed = (int) ( $entry['failed'] ?? 0 );
		if ( isset( $entry['total'] ) ) {
			echo esc_html( $sent . ' / ' . (int) $entry['total'] );
		} else {
			echo (int) $sent; // Entries from before background sending.
		}
		if ( $failed ) {
			echo ' (' . (int) $failed . ' ' . esc_html__( 'failed', 'simple-event-rsvp' ) . ')';
		}
		if ( isset( $entry['done'] ) && ! $entry['done'] ) {
			echo ' — <em>' . esc_html__( 'sending…', 'simple-event-rsvp' ) . '</em>';
			if ( ! empty( $entry['job'] ) ) {
				Broadcast::ensure_running( (string) $entry['job'] );
			}
		}
	}

	public function broadcast(): void {
		$event_id = absint( $_POST['event'] ?? 0 );
		check_admin_referer( 'serv_broadcast_' . $event_id );
		if ( ! self::can_manage_event( $event_id ) ) {
			wp_die( esc_html__( 'You are not allowed to email attendees.', 'simple-event-rsvp' ), '', [ 'response' => 403 ] );
		}

		$back    = static function ( array $args ) use ( $event_id ): never {
			wp_safe_redirect( self::page_url( $event_id, $args ) . '#serv-email' );
			exit;
		};
		$groups  = array_values( array_intersect( DB::STATUSES, array_map( 'sanitize_key', (array) ( $_POST['serv_groups'] ?? [] ) ) ) );
		$subject = sanitize_text_field( wp_unslash( $_POST['serv_subject'] ?? '' ) );
		$message = trim( Mailer::kses( str_replace( "\r\n", "\n", (string) wp_unslash( $_POST['serv_message'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised by Mailer::kses().
		if ( '' === $subject || '' === trim( wp_strip_all_tags( $message ) ) || ! $groups ) {
			$back( [ 'serv_mail_error' => 'empty' ] );
		}

		// Test: send to the current user with sample data.
		if ( ! empty( $_POST['serv_test'] ) ) {
			$me     = wp_get_current_user();
			$sample = [
				'id'       => 0,
				'event_id' => $event_id,
				'status'   => 'going',
				'quantity' => 2,
				'name'     => $me->display_name,
				'email'    => $me->user_email,
				'token'    => str_repeat( '0', 32 ),
			];
			$ok     = Mailer::broadcast( $sample, '[TEST] ' . $subject, $message );
			$back( [ 'serv_test' => $ok ? '1' : '0' ] );
		}

		$queued = Broadcast::queue( $event_id, $groups, $subject, $message );
		if ( ! $queued ) {
			$back( [ 'serv_mail_error' => 'norecipients' ] );
		}

		$closed = false;
		if ( ! empty( $_POST['serv_close'] ) ) {
			update_post_meta( $event_id, '_serv_closes', current_datetime()->format( 'Y-m-d\TH:i' ) );
			$closed = true;
		}

		$back(
			array_filter(
				[
					'serv_queued' => $queued,
					'serv_closed' => $closed ? 1 : 0,
				]
			)
		);
	}

	public function export(): void {
		$event_id = absint( $_GET['event'] ?? 0 );
		check_admin_referer( 'serv_export_' . $event_id );
		if ( ! self::can_manage_event( $event_id ) ) {
			wp_die( esc_html__( 'You are not allowed to export attendees.', 'simple-event-rsvp' ), '', [ 'response' => 403 ] );
		}

		$rows   = DB::for_event( $event_id );
		$labels = array_column( array_filter( EventSettings::get( $event_id )['fields'], static fn( array $f ): bool => 'info' !== $f['type'] ), 'label' );
		foreach ( $rows as $r ) { // Keep data from fields that were renamed or removed later.
			foreach ( array_keys( $r['fields'] ) as $label ) {
				if ( ! in_array( $label, $labels, true ) ) {
					$labels[] = (string) $label;
				}
			}
		}

		// German-locale Excel expects ";" as the separator.
		$delim    = (string) apply_filters( 'serv_csv_delimiter', str_starts_with( determine_locale(), 'de' ) ? ';' : ',' );
		$filename = sanitize_file_name( 'rsvp-' . get_post_field( 'post_name', $event_id ) . '-' . wp_date( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// Streamed straight to the browser: WP_Filesystem does not apply to php://output.
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 BOM so Excel shows umlauts correctly.
		$header = array_merge(
			[ 'ID', __( 'Name', 'simple-event-rsvp' ), __( 'Email', 'simple-event-rsvp' ), __( 'Status', 'simple-event-rsvp' ), __( 'People', 'simple-event-rsvp' ), __( 'Registered', 'simple-event-rsvp' ) ],
			$labels
		);
		fputcsv( $out, array_map( [ self::class, 'cell' ], $header ), $delim, '"', '' );
		foreach ( $rows as $r ) {
			$line = [
				$r['id'],
				$r['name'],
				$r['email'],
				DB::status_label( $r['status'] ),
				$r['quantity'],
				get_date_from_gmt( $r['created_at'], 'Y-m-d H:i' ),
			];
			foreach ( $labels as $label ) {
				$line[] = $r['fields'][ $label ] ?? '';
			}
			fputcsv( $out, array_map( [ self::class, 'cell' ], $line ), $delim, '"', '' );
		}
		fclose( $out );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Neutralise spreadsheet formula injection. */
	private static function cell( mixed $value ): string {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	public function add_column( array $columns ): array {
		$columns['serv_rsvp'] = __( 'RSVPs', 'simple-event-rsvp' );
		return $columns;
	}

	public function render_column( string $column, int $post_id ): void {
		if ( 'serv_rsvp' !== $column ) {
			return;
		}
		$s = EventSettings::get( $post_id );
		if ( ! $s['enabled'] ) {
			echo '—';
			return;
		}
		$c    = DB::counts( $post_id );
		$text = $c['going'] . ' / ' . ( $s['capacity'] ? $s['capacity'] : '∞' );
		if ( $c['waitlist'] ) {
			/* translators: %d: people on waitlist */
			$text .= ' ' . sprintf( __( '(+%d waitlist)', 'simple-event-rsvp' ), $c['waitlist'] );
		}
		if ( self::can_manage_event( $post_id ) ) {
			echo '<a href="' . esc_url( self::page_url( $post_id ) ) . '">' . esc_html( $text ) . '</a>';
		} else {
			echo esc_html( $text );
		}
	}
}
