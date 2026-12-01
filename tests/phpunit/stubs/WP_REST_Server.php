<?php
/**
 * Minimal stand-in for WordPress's WP_REST_Server class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class WP_REST_Server {
	public const READABLE  = 'GET';
	public const EDITABLE  = 'POST, PUT, PATCH';
	public const DELETABLE = 'DELETE';
}
