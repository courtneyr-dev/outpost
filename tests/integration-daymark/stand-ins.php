<?php
/**
 * ATmosphere's public functions, as Daymark 0.23.0 calls them, so Daymark
 * treats ATmosphere as connected and auto-publishing. The test class adds
 * the publish handlers that stand in for each helper's send.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Atmosphere;

if ( ! function_exists( __NAMESPACE__ . '\is_connected' ) ) {
	function is_connected(): bool {
		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\is_auto_publish_enabled' ) ) {
	function is_auto_publish_enabled(): bool {
		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\get_identity' ) ) {
	/** @return array<string, string> */
	function get_identity(): array {
		return array( 'handle' => 'writer.example.test' );
	}
}
