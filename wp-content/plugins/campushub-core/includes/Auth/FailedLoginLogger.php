<?php
/**
 * Logs failed logins and rejected SSO callbacks.
 *
 * @package CampusHub
 */

namespace CampusHub\Auth;

use CampusHub\Api\ClientIp;
use CampusHub\Contracts\AuthLogStore;
use CampusHub\Contracts\Hookable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Records authentication failures for brute-force detection, and prunes old entries.
 */
final class FailedLoginLogger implements Hookable {

	public const PRUNE_HOOK     = 'campushub_prune_auth_log';
	public const RETENTION_DAYS = 90;

	/**
	 * Returns the current time. Injectable so tests can control the clock.
	 *
	 * @var Closure(): DateTimeImmutable
	 */
	private Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param AuthLogStore $log       Where events are stored.
	 * @param ClientIp     $client_ip Resolves the client address (proxy-aware).
	 * @param Closure|null $clock     Returns the current time; defaults to now (UTC).
	 */
	public function __construct(
		private AuthLogStore $log,
		private ClientIp $client_ip,
		?Closure $clock = null
	) {
		$this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'wp_login_failed', array( $this, 'login_failed' ) );

		// The OIDC plugin rejected a callback: missing, unknown or expired "state" can mean a forged or replayed login.
		add_action( 'openid-connect-generic-no-state-provided', array( $this, 'sso_state_rejected' ) );
		add_action( 'openid-connect-generic-state-not-found', array( $this, 'sso_state_rejected' ) );
		add_action( 'openid-connect-generic-state-expired', array( $this, 'sso_state_rejected' ) );

		add_action( self::PRUNE_HOOK, array( $this, 'prune' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * A username/password login failed.
	 *
	 * @param mixed $username What was typed into the username field.
	 */
	public function login_failed( $username ): void {
		$this->record( 'login_failed', is_string( $username ) ? $username : '' );
	}

	/**
	 * An SSO callback was rejected.
	 */
	public function sso_state_rejected(): void {
		$this->record( 'sso_state_rejected', '' );
	}

	/**
	 * Delete entries older than the retention period (daily cron).
	 */
	public function prune(): void {
		$cutoff = ( $this->clock )()->modify( '-' . self::RETENTION_DAYS . ' days' );

		$this->log->prune( $cutoff->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Schedule the daily prune if it isn't scheduled yet.
	 */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Remove the schedule (on plugin deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::PRUNE_HOOK );
	}

	/**
	 * Store one event.
	 *
	 * @param string $event    Event type.
	 * @param string $typed    Username as typed (untrusted).
	 */
	private function record( string $event, string $typed ): void {
		$this->log->record( $event, $this->known_account( $typed ), $this->client(), ( $this->clock )()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * The account name, but only if it belongs to a real account.
	 *
	 * People sometimes type their password into the username field. Storing whatever was typed
	 * would write passwords into the log, so unknown names are recorded as ''.
	 *
	 * @param string $typed Username or email as typed.
	 */
	private function known_account( string $typed ): string {
		$typed = trim( $typed );

		if ( '' === $typed ) {
			return '';
		}

		$user = is_email( $typed ) ? get_user_by( 'email', $typed ) : get_user_by( 'login', $typed );

		return $user ? (string) $user->user_login : '';
	}

	/**
	 * Client identifier, using the same proxy-aware rules as the rate limiter.
	 */
	private function client(): string {
		$remote    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';

		return $this->client_ip->resolve( $remote, $forwarded );
	}
}
