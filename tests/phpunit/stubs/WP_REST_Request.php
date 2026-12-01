<?php
/**
 * Minimal stand-in for WordPress's WP_REST_Request class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class WP_REST_Request implements ArrayAccess {
	private array $params = array();

	public function __construct( private string $method = 'GET', private string $route = '' ) {}

	public function get_route(): string {
		return $this->route;
	}

	public function set_param( string $key, mixed $value ): void {
		$this->params[ $key ] = $value;
	}

	public function offsetExists( mixed $offset ): bool {
		return isset( $this->params[ $offset ] );
	}

	public function offsetGet( mixed $offset ): mixed {
		return $this->params[ $offset ] ?? null;
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		$this->params[ $offset ] = $value;
	}

	public function offsetUnset( mixed $offset ): void {
		unset( $this->params[ $offset ] );
	}
}
