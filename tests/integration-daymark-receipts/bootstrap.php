<?php
/**
 * PHPUnit bootstrap for the Daymark receipt suite (TASK-OUTPOST-RECEIPTS).
 *
 * Runs inside wp-env's tests-cli container. Loads Daymark 0.23.0 from the
 * checkout named by OUTPOST_TESTS_DAYMARK_FILE (CI checks it out at
 * jeffpaul/daymark@2391a762 into .cache/daymark), then Outpost, in WordPress's
 * alphabetical plugin order. A missing checkout or test library stops the
 * run instead of skipping it.
 *
 * @package Outpost\Tests\IntegrationDaymark
 */

declare(strict_types=1);

$outpost_root    = dirname( __DIR__, 2 );
$outpost_daymark = getenv( 'OUTPOST_TESTS_DAYMARK_FILE' );
if ( false === $outpost_daymark || '' === $outpost_daymark ) {
	$outpost_daymark = $outpost_root . '/.cache/daymark/daymark.php';
}
if ( ! is_file( $outpost_daymark ) ) {
	fwrite( STDERR, "Daymark not found at {$outpost_daymark}. Set OUTPOST_TESTS_DAYMARK_FILE to a Daymark 0.23.0 checkout's daymark.php.\n" );
	exit( 1 );
}

require_once $outpost_root . '/vendor/autoload.php';

if ( ! defined( 'OUTPOST_TESTING_PWA_SHELL' ) ) {
	define( 'OUTPOST_TESTING_PWA_SHELL', true );
}

$outpost_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $outpost_tests_dir || '' === $outpost_tests_dir ) {
	$outpost_tests_dir = '/wordpress-phpunit';
}
if ( ! is_file( $outpost_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WP test suite not found at {$outpost_tests_dir}/includes/functions.php\n" );
	exit( 1 );
}

require_once $outpost_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $outpost_daymark, $outpost_root ): void {
		require $outpost_daymark;
		require $outpost_root . '/outpost.php';
	}
);

require_once $outpost_tests_dir . '/includes/bootstrap.php';
