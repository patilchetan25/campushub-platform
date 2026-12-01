<?php
/**
 * Downloads feeds safely.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are plain text for logs and import reports; they are escaped where they are displayed.

/**
 * HTTP client for feeds: SSRF-safe, size- and time-limited, with conditional requests.
 */
final class FeedFetcher {

	public const TIMEOUT_SECONDS = 15;
	public const MAX_BYTES       = 5 * 1024 * 1024;
	public const MAX_REDIRECTS   = 3;

	/**
	 * Download a feed.
	 *
	 * @param string      $url           Feed URL (http or https).
	 * @param string|null $etag          ETag from the previous successful fetch.
	 * @param string|null $last_modified Last-Modified from the previous successful fetch.
	 * @throws FeedFetchException When the feed can't be fetched or the response is unusable.
	 */
	public function fetch( string $url, ?string $etag = null, ?string $last_modified = null ): FetchResult {
		$headers = array( 'Accept' => 'text/calendar, application/json;q=0.9, */*;q=0.1' );

		// Conditional request: if nothing changed, the server can answer "304" with no body.
		if ( null !== $etag ) {
			$headers['If-None-Match'] = $etag;
		}
		if ( null !== $last_modified ) {
			$headers['If-Modified-Since'] = $last_modified;
		}

		// wp_safe_remote_get() refuses private, loopback and link-local addresses (SSRF protection),
		// also after redirects, and only allows standard web ports.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => self::MAX_REDIRECTS,
				'limit_response_size' => self::MAX_BYTES + 1,
				'user-agent'          => 'CampusHub/' . ( defined( 'CAMPUSHUB_VERSION' ) ? CAMPUSHUB_VERSION : 'dev' ),
				'headers'             => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new FeedFetchException( 'Could not download feed: ' . $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $status ) {
			return new FetchResult( true, '', $etag, $last_modified );
		}

		if ( 200 !== $status ) {
			throw new FeedFetchException( sprintf( 'Feed returned HTTP %d.', $status ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );

		// We asked for one byte more than the limit: if we got it, the feed is too big (and the body is cut off).
		if ( strlen( $body ) > self::MAX_BYTES ) {
			throw new FeedFetchException( 'Feed is larger than 5 MB.' );
		}

		if ( '' === trim( $body ) ) {
			throw new FeedFetchException( 'Feed is empty.' );
		}

		return new FetchResult(
			false,
			$body,
			$this->header( $response, 'etag' ),
			$this->header( $response, 'last-modified' )
		);
	}

	/**
	 * A response header, or null when it's absent.
	 *
	 * @param array  $response HTTP response.
	 * @param string $name     Header name.
	 */
	private function header( array $response, string $name ): ?string {
		$value = wp_remote_retrieve_header( $response, $name );

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
