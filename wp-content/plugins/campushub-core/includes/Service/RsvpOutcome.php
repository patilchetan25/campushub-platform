<?php
/**
 * Possible results of an RSVP action.
 *
 * @package CampusHub
 */

namespace CampusHub\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Every way an RSVP or cancellation can end.
 */
enum RsvpOutcome: string {
	case Reserved     = 'reserved';
	case AlreadyGoing = 'already_going';
	case Full         = 'full';
	case Closed       = 'closed';
	case NotFound     = 'not_found';
	case Cancelled    = 'cancelled';
	case NotGoing     = 'not_going';
}
