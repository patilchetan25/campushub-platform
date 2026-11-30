<?php
/**
 * Contract for classes that attach WordPress hooks.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Something that registers WordPress actions and filters.
 */
interface Hookable {

	/**
	 * Attach actions and filters.
	 */
	public function register(): void;
}
