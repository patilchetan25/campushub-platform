<?php
/**
 * REST endpoints: PUT and DELETE /campushub/v1/occurrences/{id}/rsvp.
 *
 * @package CampusHub
 */

namespace CampusHub\Api;

use CampusHub\Contracts\Hookable;
use CampusHub\Service\RsvpOutcome;
use CampusHub\Service\RsvpService;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lets logged-in users reserve and cancel a seat.
 */
final class RsvpController implements Hookable {

	/**
	 * Constructor.
	 *
	 * @param RsvpService $rsvps RSVP business rules.
	 */
	public function __construct( private RsvpService $rsvps ) {}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the /occurrences/{id}/rsvp route.
	 */
	public function register_routes(): void {
		$args = array(
			'id' => array(
				'description'       => __( 'Occurrence ID.', 'campushub' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			EventsController::NAMESPACE,
			'/occurrences/(?P<id>\d+)/rsvp',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'reserve' ),
					'permission_callback' => array( $this, 'can_rsvp' ),
					'args'                => $args,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => array( $this, 'can_rsvp' ),
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * Only logged-in users with the basic "read" capability can RSVP.
	 *
	 * With cookie login, WordPress treats requests without a valid X-WP-Nonce as logged out,
	 * which is what protects these routes from CSRF.
	 *
	 * @return true|WP_Error
	 */
	public function can_rsvp() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in to RSVP.', 'campushub' ), array( 'status' => 401 ) );
		}

		if ( ! current_user_can( 'read' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not allowed to RSVP.', 'campushub' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Handle PUT: reserve a seat. Safe to repeat.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reserve( WP_REST_Request $request ) {
		return $this->respond( fn() => $this->rsvps->reserve( (int) $request['id'], get_current_user_id() ), (int) $request['id'] );
	}

	/**
	 * Handle DELETE: cancel a seat. Safe to repeat.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel( WP_REST_Request $request ) {
		return $this->respond( fn() => $this->rsvps->cancel( (int) $request['id'], get_current_user_id() ), (int) $request['id'] );
	}

	/**
	 * Run an RSVP action and turn its outcome into an HTTP response.
	 *
	 * @param callable $action        Returns an RsvpOutcome.
	 * @param int      $occurrence_id Occurrence ID, echoed back in the response.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( callable $action, int $occurrence_id ) {
		try {
			$outcome = $action();
		} catch ( RuntimeException $error ) {
			// Details go to the log, never to the client.
			error_log( 'CampusHub RSVP: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Server-side diagnostics.

			return new WP_Error( 'campushub_unavailable', __( 'RSVPs are temporarily unavailable. Please try again.', 'campushub' ), array( 'status' => 503 ) );
		}

		return match ( $outcome ) {
			RsvpOutcome::Reserved     => $this->status( $occurrence_id, 'going', 201 ),
			RsvpOutcome::AlreadyGoing => $this->status( $occurrence_id, 'going', 200 ),
			RsvpOutcome::Cancelled,
			RsvpOutcome::NotGoing     => new WP_REST_Response( null, 204 ),
			RsvpOutcome::Full         => new WP_Error( 'campushub_event_full', __( 'This event is full.', 'campushub' ), array( 'status' => 409 ) ),
			RsvpOutcome::Closed       => new WP_Error( 'campushub_rsvp_closed', __( 'RSVPs are closed for this event.', 'campushub' ), array( 'status' => 422 ) ),
			RsvpOutcome::NotFound     => new WP_Error( 'campushub_not_found', __( 'Event not found.', 'campushub' ), array( 'status' => 404 ) ),
		};
	}

	/**
	 * Response body describing the user's RSVP.
	 *
	 * @param int    $occurrence_id Occurrence ID.
	 * @param string $status        RSVP status.
	 * @param int    $http_status   HTTP status code.
	 */
	private function status( int $occurrence_id, string $status, int $http_status ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'occurrence_id' => $occurrence_id,
				'status'        => $status,
			),
			$http_status
		);
	}
}
