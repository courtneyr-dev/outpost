<?php
/**
 * Without Daymark, stored Daymark choices change nothing.
 *
 * Every choice is set, including ones that would drop the share target,
 * unlink the manifest, swap the launcher and hold Mastodon, and the
 * manifest, shell, settings tabs, Bridgy chips and a Micropub request stay
 * as they are on a site that never had Daymark.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class DaymarkChoicesAbsentTest extends TestCase {

	private const OPTION = 'outpost_settings_daymark_choices';

	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'Outpost_PWA_Shell' ) || ! defined( 'OUTPOST_TESTING_PWA_SHELL' ) ) {
			$this->markTestSkipped( 'Requires wp-env with Outpost loaded.' );
		}
		$this->assertFalse( class_exists( 'Daymark_Publish_Helpers', false ), 'This suite runs without Daymark.' );
		\Outpost_Bridgy_Publish_Settings::set_enabled( 'bridgy-mastodon', true );
		update_option(
			self::OPTION,
			array(
				'launcher'                            => 'outpost',
				'install'                             => 'daymark',
				'share_target'                        => 'daymark',
				'sender_mastodon_share-on-mastodon'   => 'hold',
			),
			false
		);
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
		\Outpost_Bridgy_Publish_Settings::clear_for_tests();
		parent::tearDown();
	}

	private static function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	public function test_entry_points_are_unchanged(): void {
		$manifest = json_decode( self::capture( array( \Outpost_PWA_Shell::class, 'render_manifest' ) ), true );

		$this->assertIsArray( $manifest );
		$this->assertSame( '/post/share-target', $manifest['share_target']['action'] ?? null );
		$this->assertSame( '/post/', $manifest['scope'] ?? null );
		$this->assertStringContainsString(
			'<link rel="manifest" href="/post/manifest.json">',
			self::capture( array( \Outpost_PWA_Shell::class, 'render_shell' ) )
		);
		$this->assertArrayNotHasKey( 'daymark_choices', \Outpost_Settings_Registry::get_tabs() );
	}

	public function test_senders_are_unchanged(): void {
		$chips = array_column( ( new \Outpost_Bridgy_Publish_Adapter() )->platform_chips(), 'id' );
		$this->assertContains( 'bridgy-mastodon', $chips );

		$input = array(
			'type'       => array( 'h-entry' ),
			'properties' => array(
				'content'         => array( 'Synthetic post.' ),
				'mp-syndicate-to' => array( 'https://brid.gy/publish/mastodon' ),
			),
		);
		$this->assertSame( $input, apply_filters( 'before_micropub', $input ) );

		$post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Daymark absent',
				'post_content' => 'Synthetic post.',
				'post_status'  => 'publish',
			)
		);
		$this->assertSame( '', get_post_meta( $post_id, '_outpost_daymark_held_helpers', true ) );
		$this->assertSame( '', get_post_meta( $post_id, 'atmosphere_disabled', true ) );
		$this->assertTrue( apply_filters( 'share_on_mastodon_enabled', true, $post_id ) );
		wp_delete_post( $post_id, true );
	}
}
