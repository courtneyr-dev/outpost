<?php
/**
 * The theme reader against WordPress's own merged theme data.
 *
 * The unit tests hand Outpost_Theme_Json_Reader a fixture array, so they
 * never call WP_Theme_JSON_Resolver::get_merged_data(). WordPress 7.2 caches
 * that data per origin for the whole request.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_Theme_Json_Reader;
use PHPUnit\Framework\TestCase;
use WP_Theme_JSON_Data;
use WP_Theme_JSON_Resolver;

final class ThemeJsonReaderCoreDataTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Outpost_Theme_Json_Reader::set_reader_for_tests( null );
		add_filter( 'wp_theme_json_data_theme', array( $this, 'theme_data' ) );
		add_filter( 'wp_theme_json_data_user', array( $this, 'site_data' ) );
		wp_clean_theme_json_cache();
	}

	protected function tearDown(): void {
		remove_filter( 'wp_theme_json_data_theme', array( $this, 'theme_data' ) );
		remove_filter( 'wp_theme_json_data_user', array( $this, 'site_data' ) );
		wp_clean_theme_json_cache();
		parent::tearDown();
	}

	public function theme_data( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data {
		return $data->update_with(
			array(
				'version'  => 2,
				'settings' => array(
					'color'      => array(
						'palette' => array(
							array(
								'slug'  => 'base',
								'color' => '#fafaf5',
								'name'  => 'Base',
							),
							array(
								'slug'  => 'accent',
								'color' => '#8a4b08',
								'name'  => 'Accent',
							),
							array(
								'slug'  => 'forest',
								'color' => '#0b5c3b',
								'name'  => 'Forest',
							),
						),
					),
					'typography' => array(
						'fontFamilies' => array(
							array(
								'slug'       => 'body',
								'fontFamily' => 'Georgia, serif',
								'name'       => 'Body',
							),
						),
					),
				),
				'styles'   => array(
					'color'    => array(
						'background' => 'var(--wp--preset--color--base)',
						'text'       => '#111111',
					),
					'elements' => array(
						'button' => array( 'color' => array( 'background' => 'var(--wp--preset--color--forest)' ) ),
					),
				),
			)
		);
	}

	public function site_data( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data {
		return $data->update_with(
			array(
				'version' => 2,
				'styles'  => array( 'color' => array( 'text' => '#223344' ) ),
			)
		);
	}

	public function test_reads_theme_colors_and_fonts_with_the_site_styles_on_top(): void {
		// Fill the theme-only cache first, as a page that renders styles does.
		WP_Theme_JSON_Resolver::get_merged_data( 'theme' );

		$first = Outpost_Theme_Json_Reader::read();

		$this->assertSame( '#fafaf5', $first['day']['colors']['bg'] ?? null );
		$this->assertSame( '#0b5c3b', $first['day']['colors']['accent'] ?? null, 'The button color comes before the palette\'s own accent.' );
		$this->assertSame( '#223344', $first['day']['colors']['text'] ?? null, 'The site\'s own text color replaces the theme\'s.' );
		$this->assertSame( 'Georgia, serif', $first['day']['fonts']['body'] ?? null );

		$this->assertSame( $first, Outpost_Theme_Json_Reader::read() );
	}
}
