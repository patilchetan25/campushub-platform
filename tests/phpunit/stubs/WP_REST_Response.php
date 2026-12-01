<?php
/**
 * Minimal stand-in for WordPress's WP_REST_Response class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class WP_REST_Response {
	private array $headers = array();

	public function __construct( private mixed $data = null, private int $status = 200 ) {}

	public function get_status(): int {
		return $this->status;
	}

	public function header( string $key, string $value ): void {
		$this->headers[ $key ] = $value;
	}

	public function get_headers(): array {
		return $this->headers;
	}

	public function get_data(): mixed {
		return $this->data;
	}
}
