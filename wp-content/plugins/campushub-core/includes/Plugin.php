<?php
/**
 * Plugin composition root.
 *
 * @package CampusHub
 */

namespace CampusHub;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the plugin's services and registers their hooks.
 */
final class Plugin {

	/**
	 * Services to register.
	 *
	 * @var Hookable[]
	 */
	private array $services;

	/**
	 * Constructor.
	 *
	 * @param Hookable ...$services Services to register.
	 */
	public function __construct( Hookable ...$services ) {
		$this->services = $services;
	}

	/**
	 * Register every service's hooks.
	 */
	public function boot(): void {
		foreach ( $this->services as $service ) {
			$service->register();
		}
	}
}
