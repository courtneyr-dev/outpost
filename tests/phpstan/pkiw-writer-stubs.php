<?php
/**
 * PHPStan symbols for the Post Kinds for IndieWeb catalog writer Outpost
 * calls (post-kinds-for-indieweb@2f979840, #652). Signatures only; never
 * loaded at runtime. Returns are `mixed`: Outpost checks the shape of every
 * answer, because the writer is another plugin and may change.
 *
 * @package Outpost
 */

// phpcs:ignoreFile -- signature stubs for static analysis.

namespace PKIW\Integrations;

final class Games_Collector_Writer {
	public static function gate(): mixed {}

	/**
	 * @param array<string, mixed> $request
	 */
	public static function create_draft( array $request ): mixed {}
}
