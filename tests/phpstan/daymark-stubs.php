<?php
/**
 * PHPStan symbols for the Daymark 0.23.0 classes Outpost reads
 * (jeffpaul/daymark@2391a762). Signatures only; never loaded at runtime.
 *
 * @package Outpost
 */

// phpcs:ignoreFile -- signature stubs for static analysis.

class Daymark_Syndication_Links {
	/**
	 * @return array<int, array{url: string, label: string}>
	 */
	public static function links( int $post_id ): array {}

	public static function syndication_links_plugin_active(): bool {}

	public function append_links( string $content ): string {}
}

class Daymark_Plugin_Copies {
	/**
	 * @return array<int, array{service: string, label: string, url: string, plugin: string, plugin_label: string}>
	 */
	public static function for_post( int $post_id ): array {}

	public static function url_key( string $url ): string {}
}
