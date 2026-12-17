<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class Attendees_Table extends \WP_List_Table {

	private int $event_id;

	public function __construct( int $event_id ) {
		$this->event_id = $event_id;
		parent::__construct(
			[
				'singular' => 'serv_attendee',
				'plural'   => 'serv_attendees',
				'ajax'     => false,
			]
		);
	}

	public function get_columns(): array {
		return [
			'cb'         => '<input type="checkbox" />',
			'name'       => __( 'Name', 'simple-event-rsvp' ),
			'email'      => __( 'Email', 'simple-event-rsvp' ),
			'status'     => __( 'Status', 'simple-event-rsvp' ),
			'quantity'   => __( 'People', 'simple-event-rsvp' ),
			'fields'     => __( 'Details', 'simple-event-rsvp' ),
			'created_at' => __( 'Registered', 'simple-event-rsvp' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'name'       => [ 'name', false ],
			'email'      => [ 'email', false ],
			'status'     => [ 'status', false ],
			'quantity'   => [ 'quantity', false ],
			'created_at' => [ 'created_at', true ],
		];
	}

	protected function get_bulk_actions(): array {
		return [
			'going'     => __( 'Move to Going', 'simple-event-rsvp' ),
			'waitlist'  => __( 'Move to waitlist', 'simple-event-rsvp' ),
			'not_going' => __( 'Cancel registration', 'simple-event-rsvp' ),
			'delete'    => __( 'Delete', 'simple-event-rsvp' ),
			'checkin'   => __( 'Check in', 'simple-event-rsvp' ),
			'uncheck'   => __( 'Undo check-in', 'simple-event-rsvp' ),
		];
	}

	private function current_status(): string {
		$status = sanitize_key( $_GET['status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $status, [ ...DB::STATUSES, 'checked_in' ], true ) ? $status : '';
	}

	/** Link for a single-row action, keeping the current filter and search. */
	private function row_url( string $action, int $id ): string {
		// phpcs:disable WordPress.Security.NonceVerification
		$keep = array_filter(
			[
				'status' => $this->current_status(),
				's'      => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
			]
		);
		// phpcs:enable
		return wp_nonce_url(
			Admin::page_url(
				$this->event_id,
				$keep + [
					'serv_action' => $action,
					'attendee'    => $id,
				]
			),
			'serv_row_' . $id
		);
	}

	protected function get_views(): array {
		$c       = DB::counts( $this->event_id );
		$current = $this->current_status();
		$views   = [
			''           => [ __( 'All', 'simple-event-rsvp' ), $c['going_rsvps'] + $c['waitlist_rsvps'] + $c['not_going'] ],
			'going'      => [ __( 'Going', 'simple-event-rsvp' ), $c['going_rsvps'] ],
			'waitlist'   => [ __( 'Waitlist', 'simple-event-rsvp' ), $c['waitlist_rsvps'] ],
			'not_going'  => [ DB::status_label( 'not_going' ), $c['not_going'] ],
			'checked_in' => [ __( 'Checked in', 'simple-event-rsvp' ), $c['checked_in_rsvps'] ],
		];
		$out     = [];
		foreach ( $views as $key => [ $label, $count ] ) {
			$url                  = Admin::page_url( $this->event_id, $key ? [ 'status' => $key ] : [] );
			$out[ $key ?: 'all' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$key === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$count
			);
		}
		return $out;
	}

	public function prepare_items(): void {
		$per   = $this->get_items_per_page( 'serv_attendees_per_page', 50 );
		$paged = $this->get_pagenum();
		// phpcs:disable WordPress.Security.NonceVerification
		$result = DB::query(
			[
				'event_id' => $this->event_id,
				'status'   => $this->current_status(),
				'search'   => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
				'orderby'  => sanitize_key( $_GET['orderby'] ?? 'created_at' ),
				'order'    => sanitize_key( $_GET['order'] ?? 'desc' ),
				'per_page' => $per,
				'offset'   => ( $paged - 1 ) * $per,
			]
		);
		// phpcs:enable
		$this->items           = $result['rows'];
		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns(), 'name' ];
		$this->set_pagination_args(
			[
				'total_items' => $result['total'],
				'per_page'    => $per,
			]
		);
	}

	public function no_items(): void {
		esc_html_e( 'No RSVPs yet.', 'simple-event-rsvp' );
	}

	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="attendee[]" value="%d" />', $item['id'] );
	}

	protected function column_name( $item ): string {
		$actions = [];
		foreach ( $this->get_bulk_actions() as $action => $label ) {
			if ( $action === $item['status'] || in_array( $action, [ 'checkin', 'uncheck' ], true ) ) {
				continue; // Check-in has its own button below the name.
			}
			$extra              = 'delete' === $action ? ' class="submitdelete" onclick="return confirm(\'' . esc_js( __( 'Delete this RSVP?', 'simple-event-rsvp' ) ) . '\')"' : '';
			$actions[ $action ] = '<a href="' . esc_url( $this->row_url( $action, $item['id'] ) ) . '"' . $extra . '>' . esc_html( $label ) . '</a>';
		}
		return '<strong>' . esc_html( $item['name'] ) . '</strong>' . $this->check_in_button( $item ) . $this->row_actions( $actions );
	}

	/**
	 * Check-in button for people who are going, in the name column so that it is also
	 * shown on phones (where the list shows only that column). Shows the number of people.
	 */
	private function check_in_button( array $item ): string {
		if ( 'going' !== $item['status'] ) {
			return '';
		}
		/* translators: %d: number of people */
		$people = esc_html( sprintf( _n( '%d person', '%d people', $item['quantity'], 'simple-event-rsvp' ), $item['quantity'] ) );
		if ( '' === $item['checked_in_at'] ) {
			return sprintf(
				'<div class="serv-checkin" style="margin:6px 0 2px"><a class="button button-primary" href="%s">%s</a> %s</div>',
				esc_url( $this->row_url( 'checkin', $item['id'] ) ),
				esc_html__( 'Check in', 'simple-event-rsvp' ),
				$people
			);
		}
		return sprintf(
			'<div class="serv-checkin" style="margin:6px 0 2px"><span class="dashicons dashicons-yes-alt" style="color:#00a32a" aria-hidden="true"></span> %s · %s · <a href="%s">%s</a></div>',
			esc_html(
				sprintf(
					/* translators: %s: time */
					__( 'Checked in %s', 'simple-event-rsvp' ),
					get_date_from_gmt( $item['checked_in_at'], (string) get_option( 'time_format' ) )
				)
			),
			$people,
			esc_url( $this->row_url( 'uncheck', $item['id'] ) ),
			esc_html__( 'Undo', 'simple-event-rsvp' )
		);
	}

	protected function column_email( $item ): string {
		return '<a href="mailto:' . esc_attr( $item['email'] ) . '">' . esc_html( $item['email'] ) . '</a>';
	}

	protected function column_status( $item ): string {
		return esc_html( DB::status_label( $item['status'] ) );
	}

	protected function column_quantity( $item ): string {
		return esc_html( (string) $item['quantity'] );
	}

	protected function column_fields( $item ): string {
		$lines = [];
		foreach ( $item['fields'] as $label => $value ) {
			if ( '' !== (string) $value ) {
				$lines[] = '<strong>' . esc_html( (string) $label ) . ':</strong> ' . esc_html( (string) $value );
			}
		}
		return implode( '<br>', $lines );
	}

	protected function column_created_at( $item ): string {
		return esc_html( get_date_from_gmt( $item['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}
}
