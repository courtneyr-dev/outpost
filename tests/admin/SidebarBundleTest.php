<?php
/**
 * OUT-04: the editor sidebar bundle uses the supported slot components.
 *
 * PluginSidebar and PluginSidebarMoreMenuItem moved from @wordpress/edit-post
 * to @wordpress/editor in WordPress 6.6, and the edit-post exports log a
 * deprecation warning in the editor console. The shipped bundle is what the
 * editor loads, so this reads the committed build rather than the source.
 *
 * @package Outpost\Tests\Admin
 */

declare(strict_types=1);

namespace Outpost\Tests\Admin;

use PHPUnit\Framework\TestCase;

final class SidebarBundleTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	public function test_bundle_depends_on_the_editor_package_not_edit_post(): void {
		$asset_file = self::ROOT . '/build/index.asset.php';
		$this->assertFileExists( $asset_file, 'the editor bundle asset file is committed' );
		$asset = require $asset_file;
		$this->assertIsArray( $asset['dependencies'] ?? null, 'the asset file lists dependencies' );
		$this->assertContains( 'wp-editor', $asset['dependencies'], 'the bundle takes PluginSidebar from wp-editor' );
		$this->assertNotContains( 'wp-edit-post', $asset['dependencies'], 'the bundle no longer loads the deprecated wp-edit-post exports' );
	}

	public function test_source_imports_the_sidebar_slots_from_the_editor_package(): void {
		$source = (string) file_get_contents( self::ROOT . '/src/sidebar/outpost-sidebar.js' );
		$this->assertNotSame( '', $source, 'the sidebar source exists' );
		$this->assertFalse( str_contains( $source, '@wordpress/edit-post' ), 'the source no longer imports @wordpress/edit-post' );
		$this->assertMatchesRegularExpression( "/import\s*\{[^}]*PluginSidebar[^}]*\}\s*from\s*'@wordpress\/editor'/", $source );
	}

	public function test_placeholder_copy_is_gone_from_the_shipped_bundle(): void {
		$bundle = (string) file_get_contents( self::ROOT . '/build/index.js' );
		$this->assertNotSame( '', $bundle, 'the editor bundle is committed' );
		$this->assertFalse( str_contains( $bundle, 'Components will appear here as features ship' ), 'the placeholder card copy is not in build/index.js' );
	}
}
