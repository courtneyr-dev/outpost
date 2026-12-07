<?php
/**
 * Recording stand-in for core's WP_REST_Post_Meta_Fields.
 *
 * Core's class validates each value against the registered schema, checks
 * `edit_post_meta` and writes the meta. Unit tests have no meta registry, so
 * this double records the post type, post ID and values it receives, and
 * answers with the result a test sets. The integration suite runs core's
 * own class. Load it only inside a separate PHPUnit process.
 *
 * @package Outpost\Tests
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_REST_Post_Meta_Fields' ) ) {
	class WP_REST_Post_Meta_Fields {

		/** @var list<array{post_type: string, post_id: int, meta: array<string, mixed>}> */
		public static array $writes = array();

		/** @var mixed What update_value() returns; null on success, as core does. */
		public static $result = null;

		private string $post_type;

		public function __construct( string $post_type ) {
			$this->post_type = $post_type;
		}

		/**
		 * @param array<string, mixed> $meta    Values by registered name.
		 * @param int                  $post_id Post ID.
		 * @return mixed
		 */
		public function update_value( $meta, $post_id ) {
			self::$writes[] = array(
				'post_type' => $this->post_type,
				'post_id'   => (int) $post_id,
				'meta'      => $meta,
			);
			return self::$result;
		}
	}
}
