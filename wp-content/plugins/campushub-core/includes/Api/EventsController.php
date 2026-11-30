<?php
/**
 * REST endpoint: GET /campushub/v1/events.
 *
 * @package CampusHub
 */

namespace CampusHub\Api;

use CampusHub\Contracts\Hookable;
use CampusHub\Contracts\OccurrenceReader;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lists upcoming event occurrences from the occurrences table.
 */
final class EventsController implements Hookable {

	public const NAMESPACE = 'campushub/v1';

	private const DEFAULT_DAYS  = 30;
	private const MAX_SPAN_DAYS = 366;

	/**
	 * Constructor.
	 *
	 * @param OccurrenceReader $occurrences Read access to occurrences.
	 */
	public function __construct( private OccurrenceReader $occurrences ) {}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the /events route and its arguments.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				// Public data: the table only ever holds published events.
				'permission_callback' => '__return_true',
				'args'                => array(
					'from'     => array(
						'description'       => __( 'First day to include (Y-m-d, site timezone). Defaults to today.', 'campushub' ),
						'type'              => 'string',
						'validate_callback' => array( $this, 'validate_date' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'to'       => array(
						'description'       => __( 'Last day to include (Y-m-d, site timezone). Defaults to from + 30 days.', 'campushub' ),
						'type'              => 'string',
						'validate_callback' => array( $this, 'validate_date' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'     => array(
						'description'       => __( 'Page number, starting at 1.', 'campushub' ),
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
					'per_page' => array(
						'description'       => __( 'Items per page (1-100).', 'campushub' ),
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Accept only real calendar dates in Y-m-d format.
	 *
	 * @param mixed $value Raw parameter value.
	 */
	public function validate_date( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Handle GET /events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( WP_REST_Request $request ) {
		$timezone = wp_timezone();
		$from     = $request['from'] ? new DateTimeImmutable( $request['from'], $timezone ) : new DateTimeImmutable( 'today', $timezone );
		$to       = $request['to'] ? new DateTimeImmutable( $request['to'], $timezone ) : $from->modify( '+' . self::DEFAULT_DAYS . ' days' );

		if ( $to < $from ) {
			return new WP_Error( 'rest_invalid_param', __( '"to" must be on or after "from".', 'campushub' ), array( 'status' => 400 ) );
		}

		if ( $from->diff( $to )->days > self::MAX_SPAN_DAYS ) {
			return new WP_Error( 'rest_invalid_param', __( 'The date range can be at most 366 days.', 'campushub' ), array( 'status' => 400 ) );
		}

		// Whole days in the site timezone → [start of "from", start of the day after "to") in UTC.
		$utc      = new DateTimeZone( 'UTC' );
		$from_utc = $from->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$to_utc   = $to->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );

		$per_page = (int) $request['per_page'];
		$page     = (int) $request['page'];
		$total    = $this->occurrences->count_between( $from_utc, $to_utc );
		$rows     = $this->occurrences->find_between( $from_utc, $to_utc, $per_page, ( $page - 1 ) * $per_page );

		$response = new WP_REST_Response( array_map( array( $this, 'prepare_item' ), $rows ) );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per_page ) ) );

		return $response;
	}

	/**
	 * Shape one database row for the API.
	 *
	 * @param array<string, mixed> $row Occurrence row.
	 * @return array<string, mixed>
	 */
	public function prepare_item( array $row ): array {
		$utc      = new DateTimeZone( 'UTC' );
		$timezone = wp_timezone();
		$capacity = null === $row['capacity'] ? null : (int) $row['capacity'];

		return array(
			'occurrence_id' => (int) $row['id'],
			'event_id'      => (int) $row['event_id'],
			'title'         => (string) $row['title'],
			'starts_at'     => ( new DateTimeImmutable( $row['starts_at'], $utc ) )->setTimezone( $timezone )->format( DATE_ATOM ),
			'ends_at'       => ( new DateTimeImmutable( $row['ends_at'], $utc ) )->setTimezone( $timezone )->format( DATE_ATOM ),
			'all_day'       => (bool) $row['all_day'],
			'status'        => (string) $row['status'],
			'capacity'      => $capacity,
			'spots_left'    => null === $capacity ? null : max( 0, $capacity - (int) $row['rsvp_count'] ),
		);
	}
}
