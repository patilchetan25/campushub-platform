<?php
/**
 * Helpers for printing untrusted text in a terminal.
 *
 * @package CampusHub
 */

namespace CampusHub\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * Terminal-safe output.
 */
final class Output {

	/**
	 * Remove control characters, including ANSI escape codes a malicious feed could use to
	 * rewrite the terminal (fake "Success" lines, hidden text, changed window titles).
	 *
	 * @param string $text Untrusted text.
	 */
	public static function clean( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
	}
}
