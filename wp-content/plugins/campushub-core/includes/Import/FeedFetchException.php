<?php
/**
 * Raised when a feed can't be downloaded.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The feed couldn't be fetched; existing events must be left untouched.
 */
final class FeedFetchException extends RuntimeException {}
