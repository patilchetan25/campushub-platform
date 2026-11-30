<?php
/**
 * Event Details meta box: start, end and capacity.
 *
 * @package CampusHub
 */

namespace CampusHub\Admin;

use CampusHub\Contracts\Hookable;
use CampusHub\PostTypes\EventPostType;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Adds and saves the Event Details meta box.
 */
final class EventMetaBox implements Hookable {

	public const META_STARTS_AT = '_campushub_starts_at';
	public const META_ENDS_AT   = '_campushub_ends_at';
	public const META_CAPACITY  = '_campushub_capacity';

	private const NONCE_ACTION = 'campushub_save_event_details';
	private const NONCE_FIELD  = 'campushub_event_details_nonce';

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes_' . EventPostType::SLUG, array( $this, 'add' ) );
		add_action( 'save_post_' . EventPostType::SLUG, array( $this, 'save' ) );
	}

	/**
	 * Add the meta box to the Event editor.
	 */
	public function add(): void {
		add_meta_box(
			'campushub-event-details',
			__( 'Event Details', 'campushub' ),
			array( $this, 'render' ),
			EventPostType::SLUG,
			'side'
		);
	}

	/**
	 * Print the form fields.
	 *
	 * @param \WP_Post $post Event being edited.
	 */
	public function render( \WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$starts   = $this->to_local_input( (string) get_post_meta( $post->ID, self::META_STARTS_AT, true ) );
		$ends     = $this->to_local_input( (string) get_post_meta( $post->ID, self::META_ENDS_AT, true ) );
		$capacity = (string) get_post_meta( $post->ID, self::META_CAPACITY, true );
		?>
		<p>
			<label for="campushub-starts-at"><?php esc_html_e( 'Starts', 'campushub' ); ?></label><br>
			<input type="datetime-local" id="campushub-starts-at" name="campushub_starts_at" value="<?php echo esc_attr( $starts ); ?>">
		</p>
		<p>
			<label for="campushub-ends-at"><?php esc_html_e( 'Ends', 'campushub' ); ?></label><br>
			<input type="datetime-local" id="campushub-ends-at" name="campushub_ends_at" value="<?php echo esc_attr( $ends ); ?>">
		</p>
		<p>
			<label for="campushub-capacity"><?php esc_html_e( 'Capacity (empty = unlimited)', 'campushub' ); ?></label><br>
			<input type="number" id="campushub-capacity" name="campushub_capacity" min="1" step="1" value="<?php echo esc_attr( $capacity ); ?>">
		</p>
		<?php
	}

	/**
	 * Validate and save the submitted fields.
	 *
	 * @param int $post_id Event ID.
	 */
	public function save( int $post_id ): void {
		// 1. Is this our form, submitted on purpose? (CSRF protection)
		if ( ! isset( $_POST[ self::NONCE_FIELD ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		// 2. Autosaves don't include our fields; ignore them.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// 3. Is this user allowed to edit this event?
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// 4. Sanitize and validate, then save.
		$starts = $this->to_utc( sanitize_text_field( wp_unslash( $_POST['campushub_starts_at'] ?? '' ) ) );
		$ends   = $this->to_utc( sanitize_text_field( wp_unslash( $_POST['campushub_ends_at'] ?? '' ) ) );

		if ( null !== $starts && null !== $ends && $ends >= $starts ) {
			update_post_meta( $post_id, self::META_STARTS_AT, $starts );
			update_post_meta( $post_id, self::META_ENDS_AT, $ends );
		}

		$capacity = absint( $_POST['campushub_capacity'] ?? 0 );

		if ( $capacity > 0 ) {
			update_post_meta( $post_id, self::META_CAPACITY, $capacity );
		} else {
			delete_post_meta( $post_id, self::META_CAPACITY );
		}
	}

	/**
	 * Convert a datetime-local value (site timezone) to a UTC database string.
	 *
	 * @param string $local Value like 2026-12-03T10:00.
	 * @return string|null  Value like 2026-12-03 15:00:00, or null if invalid.
	 */
	private function to_utc( string $local ): ?string {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $local, wp_timezone() );

		// Reject impossible dates like 2026-13-45, which PHP would otherwise roll over.
		if ( false === $date || $date->format( 'Y-m-d\TH:i' ) !== $local ) {
			return null;
		}

		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Convert a stored UTC string back to a datetime-local value in the site timezone.
	 *
	 * @param string $utc Value like 2026-12-03 15:00:00.
	 * @return string     Value like 2026-12-03T10:00, or '' if empty or invalid.
	 */
	private function to_local_input( string $utc ): string {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );

		return $date ? $date->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ) : '';
	}
}
