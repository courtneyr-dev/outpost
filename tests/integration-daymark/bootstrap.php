<?php
/**
 * Bootstrap for the Daymark suite: the integration bootstrap plus real
 * Daymark 0.23.0 and stand-ins for the helper plugins Daymark manages.
 *
 * CI checks Daymark out at 2391a7629bee47dba82aab73b530e0ec03e444a0 into
 * `.cache/daymark`. The run stops when that checkout is missing or isn't
 * 0.23.0, so a missing fixture can't pass as a skipped suite.
 *
 * @package Outpost
 */

declare(strict_types=1);

$outpost_daymark_file = dirname( __DIR__, 2 ) . '/.cache/daymark/daymark.php';
if ( ! file_exists( $outpost_daymark_file ) ) {
	fwrite( STDERR, "Daymark checkout missing at {$outpost_daymark_file}\n" );
	exit( 1 );
}

$outpost_wp_tests_dir = getenv( 'WP_TESTS_DIR' );
require_once ( $outpost_wp_tests_dir ? $outpost_wp_tests_dir : '/wordpress-phpunit' ) . '/includes/functions.php';
require_once __DIR__ . '/stand-ins.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $outpost_daymark_file ): void {
		require $outpost_daymark_file;
		// Daymark detects helpers by their folder in `active_plugins`.
		add_filter(
			'option_active_plugins',
			static function ( $plugins ) {
				$plugins = is_array( $plugins ) ? $plugins : array();
				foreach ( array( 'atmosphere/atmosphere.php', 'share-on-mastodon/share-on-mastodon.php', 'autoshare-for-twitter/autoshare-for-twitter.php' ) as $slug ) {
					if ( ! in_array( $slug, $plugins, true ) ) {
						$plugins[] = $slug;
					}
				}
				return $plugins;
			}
		);
	},
	5
);

require dirname( __DIR__ ) . '/integration/bootstrap.php';

if ( ! defined( 'DAYMARK_VERSION' ) || '0.23.0' !== DAYMARK_VERSION || ! class_exists( 'Daymark_Publish_Helpers' ) ) {
	fwrite( STDERR, "Daymark 0.23.0 did not load.\n" );
	exit( 1 );
}
