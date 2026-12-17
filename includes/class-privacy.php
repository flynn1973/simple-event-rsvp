<?php
declare(strict_types=1);

namespace SimpleEventRSVP;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into Tools → Export / Erase Personal Data (GDPR).
 */
final class Privacy {

	private const PAGE = 100;

	public static function boot(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'register_eraser' ] );
		add_action( 'admin_init', [ self::class, 'policy_text' ] );
	}

	public static function register_exporter( array $exporters ): array {
		$exporters['simple-event-rsvp'] = [
			'exporter_friendly_name' => __( 'Event RSVPs', 'simple-event-rsvp' ),
			'callback'               => [ self::class, 'export' ],
		];
		return $exporters;
	}

	public static function register_eraser( array $erasers ): array {
		$erasers['simple-event-rsvp'] = [
			'eraser_friendly_name' => __( 'Event RSVPs', 'simple-event-rsvp' ),
			'callback'             => [ self::class, 'erase' ],
		];
		return $erasers;
	}

	public static function export( string $email, int|string $page = 1 ): array {
		$rows  = DB::by_email( strtolower( $email ), self::PAGE, ( max( 1, (int) $page ) - 1 ) * self::PAGE );
		$items = [];
		foreach ( $rows as $r ) {
			$data = [
				[
					'name'  => __( 'Event', 'simple-event-rsvp' ),
					'value' => get_the_title( $r['event_id'] ),
				],
				[
					'name'  => __( 'Name', 'simple-event-rsvp' ),
					'value' => $r['name'],
				],
				[
					'name'  => __( 'Email', 'simple-event-rsvp' ),
					'value' => $r['email'],
				],
				[
					'name'  => __( 'Status', 'simple-event-rsvp' ),
					'value' => DB::status_label( $r['status'] ),
				],
				[
					'name'  => __( 'People', 'simple-event-rsvp' ),
					'value' => (string) $r['quantity'],
				],
				[
					'name'  => __( 'Registered', 'simple-event-rsvp' ),
					'value' => $r['created_at'] . ' UTC',
				],
			];
			if ( '' !== $r['checked_in_at'] ) {
				$data[] = [
					'name'  => __( 'Checked in', 'simple-event-rsvp' ),
					'value' => $r['checked_in_at'] . ' UTC',
				];
			}
			foreach ( $r['fields'] as $label => $value ) {
				$data[] = [
					'name'  => (string) $label,
					'value' => (string) $value,
				];
			}
			$items[] = [
				'group_id'    => 'serv-rsvp',
				'group_label' => __( 'Event RSVPs', 'simple-event-rsvp' ),
				'item_id'     => 'serv-rsvp-' . $r['id'],
				'data'        => $data,
			];
		}
		return [
			'data' => $items,
			'done' => count( $rows ) < self::PAGE,
		];
	}

	// $page is part of the WordPress eraser callback signature; erasure always reads the
	// first page because the rows of earlier pages have been deleted already.
	public static function erase( string $email, int|string $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$rows     = DB::by_email( strtolower( $email ), self::PAGE, 0 ); // Always page 1: rows are deleted as we go.
		$promoted = [];
		$by_event = [];
		foreach ( $rows as $r ) {
			$by_event[ $r['event_id'] ][] = $r;
		}
		foreach ( $by_event as $event_id => $event_rows ) {
			// Delete under the event lock, so it can't race with a registration or update.
			// Erasure must happen even if the lock can't be had; then only promotion is skipped.
			$locked = DB::lock( (int) $event_id );
			try {
				$freed = false;
				foreach ( $event_rows as $r ) {
					DB::delete( $r['id'] );
					$freed = $freed || 'going' === $r['status'];
				}
				if ( $locked && $freed ) {
					$promoted = array_merge( $promoted, Rsvp::promote_waitlist( (int) $event_id ) );
				}
			} finally {
				if ( $locked ) {
					DB::unlock( (int) $event_id );
				}
			}
		}
		Mailer::promoted_many( $promoted );
		return [
			'items_removed'  => count( $rows ) > 0,
			'items_retained' => false,
			'messages'       => [],
			'done'           => count( $rows ) < self::PAGE,
		];
	}

	public static function policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Simple Event RSVP',
				'<p>' . esc_html__( 'When you RSVP to an event we store your name, email address, the number of people you register, your response and any extra details the event form asks for. We use this to manage attendance and to email you about your RSVP. The event organizer can see and export this information.', 'simple-event-rsvp' ) . '</p>'
				. '<p>' . esc_html__( 'If the organizer checks guests in at the door, we also store the time you were checked in.', 'simple-event-rsvp' ) . '</p>'
				. '<p>' . esc_html__( 'Before a registration counts, we email you a link to confirm your address. Until you confirm, your details are kept for at most 24 hours and then deleted automatically.', 'simple-event-rsvp' ) . '</p>'
			);
		}
	}
}
