<?php
/**
 * Parser for iCalendar (.ics) feeds, as exported by Google Calendar, Outlook and most campus calendars.
 *
 * @package CampusHub
 */

namespace CampusHub\Import\Parser;

use CampusHub\Contracts\FeedParser;
use CampusHub\Domain\EventData;
use CampusHub\Domain\ParseResult;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are plain text for logs and import reports; they are escaped where they are displayed.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- sabre/vobject exposes iCal properties in upper case ($event->DTSTART).

/**
 * Reads VEVENTs with sabre/vobject (RFC 5545: timezones, line folding, escaping, all-day dates).
 */
final class IcalParser implements FeedParser {

	public const MAX_EVENTS = 5000;

	/**
	 * Constructor.
	 *
	 * @param DateTimeZone $floating_timezone Timezone for "floating" times that have no timezone (usually the site's).
	 */
	public function __construct( private DateTimeZone $floating_timezone ) {}

	/**
	 * Parse a feed. Bad items are skipped and reported; a completely unreadable feed throws.
	 *
	 * @param string $body Raw feed contents.
	 * @throws InvalidArgumentException When the feed as a whole can't be read.
	 */
	public function parse( string $body ): ParseResult {
		try {
			$calendar = Reader::read( $body );
		} catch ( ParseException $error ) {
			throw new InvalidArgumentException( 'Feed is not valid iCalendar: ' . $error->getMessage(), 0, $error );
		}

		if ( ! $calendar instanceof VCalendar ) {
			throw new InvalidArgumentException( 'Feed must be a VCALENDAR.' );
		}

		$vevents = $calendar->select( 'VEVENT' );

		if ( count( $vevents ) > self::MAX_EVENTS ) {
			throw new InvalidArgumentException( 'Feed has more than ' . self::MAX_EVENTS . ' events.' );
		}

		$events = array();
		$errors = array();

		foreach ( $vevents as $index => $vevent ) {
			// A RECURRENCE-ID entry changes one date of a recurring series; series aren't expanded yet.
			if ( isset( $vevent->{'RECURRENCE-ID'} ) ) {
				$errors[] = sprintf( 'Event %d skipped: changes one date of a recurring series (not supported yet).', $index );
				continue;
			}

			// Leaving a cancelled event out lets the importer cancel it like any event that disappeared.
			if ( 'CANCELLED' === strtoupper( (string) $vevent->STATUS ) ) {
				$errors[] = sprintf( 'Event %d skipped: cancelled in the feed.', $index );
				continue;
			}

			try {
				$event = $this->to_event( $vevent );
			} catch ( InvalidArgumentException $error ) {
				$errors[] = sprintf( 'Event %d skipped: %s', $index, $error->getMessage() );
				continue;
			}

			if ( isset( $vevent->RRULE ) ) {
				$errors[] = sprintf( 'Event %d ("%s") repeats; only its first date was imported.', $index, $event->uid );
			}

			if ( isset( $events[ $event->uid ] ) ) {
				$errors[] = sprintf( 'Event %d: duplicate UID "%s", later entry wins.', $index, $event->uid );
			}

			$events[ $event->uid ] = $event;
		}//end foreach

		return new ParseResult( array_values( $events ), $errors );
	}

	/**
	 * End time following RFC 5545: DTEND if present, else DTSTART + DURATION,
	 * else one day for all-day events and zero length for timed events.
	 *
	 * @param VEvent            $vevent    Event component.
	 * @param DateTimeImmutable $starts_at Start.
	 * @param bool              $all_day   Whether DTSTART is a date without a time.
	 */
	private function end_of( VEvent $vevent, DateTimeImmutable $starts_at, bool $all_day ): DateTimeImmutable {
		if ( isset( $vevent->DTEND ) ) {
			return $vevent->DTEND->getDateTime( $this->floating_timezone );
		}

		if ( isset( $vevent->DURATION ) ) {
			return $starts_at->add( $vevent->DURATION->getDateInterval() );
		}

		return $all_day ? $starts_at->modify( '+1 day' ) : $starts_at;
	}

	/**
	 * Turn one VEVENT into EventData.
	 *
	 * @param VEvent $vevent Event component.
	 * @throws InvalidArgumentException When required data is missing or invalid.
	 */
	private function to_event( VEvent $vevent ): EventData {
		if ( ! isset( $vevent->DTSTART ) ) {
			throw new InvalidArgumentException( 'Missing DTSTART.' );
		}

		try {
			// Floating times (no timezone) are read in the site timezone; TZID and UTC ("Z") times keep their own.
			$starts_at = $vevent->DTSTART->getDateTime( $this->floating_timezone );
			$all_day   = ! $vevent->DTSTART->hasTime();

			$ends_at = $this->end_of( $vevent, $starts_at, $all_day );
		} catch ( Throwable $error ) {
			throw new InvalidArgumentException( 'Unreadable date: ' . $error->getMessage(), 0, $error );
		}

		$url = trim( (string) $vevent->URL );

		return new EventData(
			uid: trim( (string) $vevent->UID ),
			title: trim( (string) $vevent->SUMMARY ),
			description: (string) $vevent->DESCRIPTION,
			starts_at: $starts_at,
			ends_at: $ends_at,
			capacity: null,
			url: '' === $url ? null : $url,
			all_day: $all_day
		);
	}
}
