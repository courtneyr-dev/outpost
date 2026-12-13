<?php
/**
 * WP_Mock 1.1.1 uses the deprecated object hash as an opaque string key.
 * Keep this override local to its namespace and the unit test process.
 *
 * @package Outpost\Tests
 */

namespace WP_Mock;

if ( ! function_exists( __NAMESPACE__ . '\\spl_object_hash' ) ) {
	function spl_object_hash( object $object ): string {
		return 'wp-mock-object-' . \spl_object_id( $object );
	}
}
