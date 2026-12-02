<?php
/**
 * Fixed-window rate limiting for the campushub/v1 REST API.
 *
 * @package CampusHub
 */

namespace CampusHub\Api;

use CampusHub\Contracts\CounterStore;
use CampusHub\Contracts\Hookable;
use Closure;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Limits requests per client per minute and reports limits in response headers.
 */
final class RateLimiter implements Hookable {

	public const WINDOW_SECONDS  = 60;
	public const LIMIT_ANONYMOUS = 60;
	public const LIMIT_USER      = 300;

	/**
	 * Returns the current Unix time. Injectable so tests can control the clock.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Limit state for the current request, used to add headers afterwards.
	 *
	 * @var array{limit: int, remaining: int, reset: int}|null
	 */
	private ?array $state = null;

	/**
	 * Constructor.
	 *
	 * @param CounterStore $counters  Shared atomic counters.
	 * @param ClientIp     $client_ip Client IP resolver.
	 * @param Closure|null $clock     Returns the current Unix time; defaults to time().
	 */
	public function __construct(
		private CounterStore $counters,
		private ClientIp $client_ip,
		?Closure $clock = null
	) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'check' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'add_headers' ), 10, 3 );
	}

	/**
	 * Count the request and stop it with a 429 when the client is over its limit.
	 *
	 * @param mixed           $result  Response so far; null means "not handled yet".
	 * @param mixed           $server  REST server (unused).
	 * @param WP_REST_Request $request Request.
	 * @return mixed The unchanged $result, or a WP_Error to stop the request.
	 */
	public function check( $result, $server, $request ) {
		$this->state = null;

		if ( null !== $result || ! $this->applies_to( $request ) ) {
			return $result;
		}

		// Logged-in users are counted by account, so a whole dorm behind one IP isn't blocked together.
		$user_id = get_current_user_id();
		$limit   = $this->limit_for( (bool) $user_id );
		$client  = $user_id ? 'user:' . $user_id : 'ip:' . $this->client_ip->resolve( $this->server_value( 'REMOTE_ADDR' ), $this->server_value( 'HTTP_X_FORWARDED_FOR' ) );

		$now    = ( $this->clock )();
		$window = intdiv( $now, self::WINDOW_SECONDS );
		$reset  = ( $window + 1 ) * self::WINDOW_SECONDS - $now;
		$count  = $this->counters->increment( $client . ':' . $window, self::WINDOW_SECONDS );

		// Fail open: if Redis is unavailable, serve the request rather than take the API down.
		if ( null === $count ) {
			return $result;
		}

		$this->state = array(
			'limit'     => $limit,
			'remaining' => max( 0, $limit - $count ),
			'reset'     => $reset,
		);

		if ( $count > $limit ) {
			return new WP_Error(
				'campushub_rate_limited',
				__( 'Too many requests. Please wait and try again.', 'campushub' ),
				array(
					'status'      => 429,
					'retry_after' => $reset,
				)
			);
		}

		return $result;
	}

	/**
	 * Tell the client its limit, what's left, and when to retry.
	 *
	 * @param mixed           $response Response.
	 * @param mixed           $server   REST server (unused).
	 * @param WP_REST_Request $request  Request (unused).
	 * @return mixed The response, with headers when a limit applied.
	 */
	public function add_headers( $response, $server, $request ) {
		if ( null === $this->state || ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		$response->header( 'X-RateLimit-Limit', (string) $this->state['limit'] );
		$response->header( 'X-RateLimit-Remaining', (string) $this->state['remaining'] );

		if ( 429 === $response->get_status() ) {
			$response->header( 'Retry-After', (string) $this->state['reset'] );
		}

		return $response;
	}

	/**
	 * Only our own namespace is limited; WordPress core routes are left alone.
	 *
	 * @param mixed $request Request.
	 */
	private function applies_to( $request ): bool {
		return $request instanceof WP_REST_Request && str_starts_with( $request->get_route(), '/campushub/v1' );
	}

	/**
	 * Limits per window. Override with CAMPUSHUB_RATE_LIMIT_ANONYMOUS / CAMPUSHUB_RATE_LIMIT_USER in wp-config.php
	 * (e.g. for load tests); invalid values fall back to the defaults.
	 *
	 * @param bool $logged_in Whether the request is from a logged-in user.
	 */
	private function limit_for( bool $logged_in ): int {
		$constant = $logged_in ? 'CAMPUSHUB_RATE_LIMIT_USER' : 'CAMPUSHUB_RATE_LIMIT_ANONYMOUS';
		$default  = $logged_in ? self::LIMIT_USER : self::LIMIT_ANONYMOUS;
		$value    = defined( $constant ) ? (int) constant( $constant ) : $default;

		return $value > 0 ? $value : $default;
	}

	/**
	 * Read and sanitize a $_SERVER value.
	 *
	 * @param string $key Key such as REMOTE_ADDR.
	 */
	private function server_value( string $key ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}
}
