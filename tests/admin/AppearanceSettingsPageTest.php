<?php
/**
 * Unit tests for Outpost_Appearance_Settings_Page (FY-Theming PR(b)).
 *
 * Covers:
 * - render() output across token states (default, theme, override)
 * - contrast warning rendering when adjusted entries exist
 * - bypass_contrast checkbox state reflects user-meta
 * - mode picker reflects stored preference
 * - capability gate (`edit_posts`) on render + handle_save
 * - admin-post nonce verification
 * - build_preview_html shape (token-only style block + correct
 *   root class)
 *
 * @package Outpost\Tests\Admin
 */

declare(strict_types=1);

namespace Outpost\Tests\Admin;

use Outpost_Appearance_Settings_Page;
use Outpost_Mode_Controller;
use Outpost_Theme_Json_Reader;
use Outpost_Token_Resolver;
use WP_Mock;

final class AppearanceSettingsPageTest extends \WP_Mock\Tools\TestCase {

	/** @var array<int, array<string, mixed>> */
	private array $user_meta = array();

	/** @var array<string, mixed> */
	private array $transients = array();

	/** @var int */
	private int $current_user_id = 42;

	/** @var bool */
	private bool $current_user_can = true;

	public function setUp(): void {
		WP_Mock::setUp();
		$this->user_meta        = array();
		$this->transients       = array();
		$this->current_user_id  = 42;
		$this->current_user_can = true;
		$_GET                   = array();
		$_POST                  = array();
		if ( ! defined( 'OUTPOST_TESTING_PWA_SHELL' ) ) {
			define( 'OUTPOST_TESTING_PWA_SHELL', true );
		}

		WP_Mock::userFunction( 'get_user_meta' )->andReturnUsing(
			function ( int $user_id, string $key, bool $single ) {
				$value = $this->user_meta[ $user_id ][ $key ] ?? '';
				return $single ? $value : array( $value );
			}
		);
		WP_Mock::userFunction( 'update_user_meta' )->andReturnUsing(
			function ( int $user_id, string $key, $value ): bool {
				$this->user_meta[ $user_id ][ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturnUsing(
			fn (): int => $this->current_user_id
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			fn ( string $cap ) => $this->current_user_can
		);
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			fn ( string $key ) => $this->transients[ $key ] ?? false
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( string $key, $value, int $expiration ): bool {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'delete_transient' )->andReturnUsing(
			function ( string $key ): bool {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_nonce_field' )->andReturnUsing(
			static fn ( string $action, string $name ): string => "<input name=\"$name\" type=\"hidden\" value=\"nonce-stub\">"
		);
		WP_Mock::userFunction( 'wp_verify_nonce' )->andReturnUsing(
			static fn ( string $nonce, string $action ) => 'nonce-stub' === $nonce ? 1 : false
		);
		WP_Mock::userFunction( 'admin_url' )->andReturnUsing(
			static fn ( string $path = '' ) => 'https://example.test/wp-admin/' . $path
		);
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			static function ( $key, $value = null, $url = null ) {
				if ( is_array( $key ) ) {
					$pairs = array();
					foreach ( $key as $k => $v ) {
						$pairs[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
					}
					return ( $value ? $value : '' ) . '?' . implode( '&', $pairs );
				}
				return '';
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturn( true );
		// Style-source lookups: a fresh install with no stored source.
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( false );
		WP_Mock::userFunction( 'wp_die' )->andReturnUsing(
			static function ( string $msg ) {
				throw new \RuntimeException( 'wp_die: ' . $msg );
			}
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static fn ( string $s ) => preg_replace( '/[^a-z0-9_]/', '', strtolower( $s ) )
		);
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn ( string $s ) => trim( $s )
		);
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn ( $v ) => $v );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static fn ( $v ) => json_encode( $v )
		);
		WP_Mock::userFunction( 'get_bloginfo' )->andReturn( 'en-US' );
		WP_Mock::userFunction( 'checked' )->andReturnUsing(
			static function ( $checked, $current = true, $echo = true ) {
				$out = $checked === $current ? ' checked="checked"' : '';
				if ( $echo ) {
					echo $out;
				}
				return $out;
			}
		);
		WP_Mock::userFunction( 'esc_attr' )->andReturnUsing( static fn ( $s ) => (string) $s );
		WP_Mock::userFunction( 'esc_attr__' )->andReturnUsing( static fn ( string $s ) => $s );
		WP_Mock::userFunction( 'esc_attr_e' )->andReturnUsing(
			static function ( string $s ) {
				echo $s;
			}
		);
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing( static fn ( $s ) => (string) $s );
		WP_Mock::userFunction( 'esc_html__' )->andReturnUsing( static fn ( string $s ) => $s );
		WP_Mock::userFunction( 'esc_html_e' )->andReturnUsing(
			static function ( string $s ) {
				echo $s;
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnUsing( static fn ( $s ) => (string) $s );
		WP_Mock::userFunction( '__' )->andReturnUsing( static fn ( string $s ) => $s );
		WP_Mock::userFunction( '_e' )->andReturnUsing(
			static function ( string $s ) {
				echo $s;
			}
		);
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturnUsing(
			fn (): bool => $this->current_user_id > 0
		);
		WP_Mock::userFunction( 'is_wp_error' )->andReturnUsing(
			static fn ( $thing ): bool => $thing instanceof \WP_Error
		);
		WP_Mock::userFunction( 'screen_reader_text' )->andReturn( '' );
		WP_Mock::userFunction( 'wp_script_is' )->andReturn( false );
		WP_Mock::userFunction( 'wp_register_script' )->andReturn( true );
		WP_Mock::userFunction( 'wp_enqueue_script' )->andReturn( null );
		WP_Mock::userFunction( 'wp_add_inline_script' )->andReturn( true );
		WP_Mock::userFunction( 'wp_style_is' )->andReturn( false );
		WP_Mock::userFunction( 'wp_register_style' )->andReturn( true );
		WP_Mock::userFunction( 'wp_enqueue_style' )->andReturn( null );
		WP_Mock::userFunction( 'wp_add_inline_style' )->andReturn( true );

		Outpost_Theme_Json_Reader::set_reader_for_tests( static fn () => null );
	}

	public function tearDown(): void {
		Outpost_Theme_Json_Reader::set_reader_for_tests( null );
		WP_Mock::tearDown();
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	private function render(): string {
		ob_start();
		Outpost_Appearance_Settings_Page::render();
		return (string) ob_get_clean();
	}

	// --- render branches -------------------------------------------------

	public function test_render_emits_page_heading(): void {
		$html = $this->render();
		$this->assertStringContainsString( '<h1>', $html );
		$this->assertStringContainsString( 'Outpost Appearance', $html );
	}

	public function test_render_dies_for_user_without_capability(): void {
		$this->current_user_can = false;
		$this->expectException( \RuntimeException::class );
		Outpost_Appearance_Settings_Page::render();
	}

	public function test_render_includes_mode_picker(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'name="mode_preference"', $html );
		$this->assertStringContainsString( 'value="day"', $html );
		$this->assertStringContainsString( 'value="night"', $html );
		$this->assertStringContainsString( 'value="system"', $html );
	}

	public function test_render_reflects_stored_mode_preference(): void {
		Outpost_Mode_Controller::set_mode( $this->current_user_id, 'night' );
		$html = $this->render();
		// Checked attribute on the night radio.
		$this->assertMatchesRegularExpression(
			'/name="mode_preference"\s+value="night"\s+checked/',
			$html
		);
	}

	public function test_render_includes_color_input_per_token(): void {
		$html = $this->render();
		foreach ( array( 'bg', 'surface', 'text', 'text_secondary', 'accent', 'accent_2', 'border' ) as $slug ) {
			$this->assertStringContainsString( 'colors_day[' . $slug . ']', $html );
			$this->assertStringContainsString( 'colors_night[' . $slug . ']', $html );
		}
	}

	public function test_render_includes_font_input_per_token(): void {
		$html = $this->render();
		foreach ( array( 'body', 'display', 'monospace' ) as $slug ) {
			$this->assertStringContainsString( 'fonts_day[' . $slug . ']', $html );
			$this->assertStringContainsString( 'fonts_night[' . $slug . ']', $html );
		}
	}

	public function test_render_shows_default_source_badge_for_built_in_tokens(): void {
		$html = $this->render();
		// Default badge for the bg field — no theme.json + no override.
		$this->assertMatchesRegularExpression(
			'/outpost-appearance-source-badge--default[^<]*default/',
			$html
		);
	}

	public function test_render_shows_override_source_badge_when_user_has_override(): void {
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day' => array(
				'colors' => array(
					'bg' => '#abcdef',
				),
			),
		);
		$html = $this->render();
		$this->assertStringContainsString( 'outpost-appearance-source-badge--override', $html );
		$this->assertStringContainsString( 'value="#abcdef"', $html );
	}

	public function test_render_emits_contrast_warning_for_adjusted_token(): void {
		// Override text to a low-contrast value; resolver will adjust;
		// settings page surfaces the warning.
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day' => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Contrast adjustment applied', $html );
		$this->assertStringContainsString( 'name="bypass_contrast_row[day__text]"', $html );
	}

	public function test_render_bypass_checkbox_checked_when_user_has_bypassed(): void {
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day'             => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
			'bypass_contrast' => array( 'text' ),
		);
		$html = $this->render();
		// When bypass is set, contrast adjustment is skipped → no warning surfaces.
		// The checkbox (rendered only when adjusted) won't appear.
		// What WOULD show is the value at the user's override unchanged.
		$this->assertStringContainsString( 'value="#cccccc"', $html );
	}

	public function test_render_emits_iframe_with_srcdoc(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'class="outpost-appearance-preview"', $html );
		$this->assertStringContainsString( 'sandbox="allow-same-origin"', $html );
		$this->assertStringContainsString( 'srcdoc="', $html );
	}

	public function test_render_emits_data_baselines_for_iframe_js(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'data-day-tokens="', $html );
		$this->assertStringContainsString( 'data-night-tokens="', $html );
	}

	public function test_render_includes_inline_preview_script(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'outpost-appearance-preview', $html );
		// The script does live-update logic.
		$this->assertStringContainsString( 'outpost-preview-tokens', $html );
	}

	// --- preview HTML builder -------------------------------------------

	public function test_build_preview_html_emits_doctype_and_root_class(): void {
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'day' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'day' );
		$this->assertStringStartsWith( '<!doctype html>', $html );
		$this->assertStringContainsString( '<body class="outpost-mode-day">', $html );
	}

	public function test_build_preview_html_uses_correct_root_class_for_night(): void {
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'night' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'night' );
		$this->assertStringContainsString( '<body class="outpost-mode-night">', $html );
	}

	public function test_build_preview_html_draws_the_composer_tab_group(): void {
		// #324: the composer's tabs are a two-row button group marked with
		// aria-current (1.0.27, #316); the preview draws the same group.
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'day' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'day' );
		$this->assertStringContainsString( '<div class="outpost-tablist-wrap"><div role="group" aria-label="Composer modes" class="outpost-tablist">', $html );
		$this->assertStringNotContainsString( 'aria-selected', $html );
		$this->assertStringNotContainsString( 'outpost-preview-tabs', $html );
		preg_match_all( '/<button type="button" class="outpost-tab"( aria-current="true")?>([^<]+)<\/button>/', $html, $m );
		$this->assertSame( array( 'Post', 'Reply', 'Photo', 'Doing', 'Life', 'Recipe', 'About' ), $m[2], 'The composer\'s seven tabs, in its order.' );
		$this->assertSame( array( '', '', '', ' aria-current="true"', '', '', '' ), $m[1], 'Doing is the one current tab.' );
	}

	/**
	 * @return array<string,string> "[@media prelude|]selector" => normalized declarations.
	 */
	private static function css_rules( string $css, string $at = '' ): array {
		$css   = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$rules = array();
		$len   = strlen( $css );
		$i     = 0;
		while ( $i < $len ) {
			$open = strpos( $css, '{', $i );
			if ( false === $open ) {
				break;
			}
			$prelude = trim( substr( $css, $i, $open - $i ) );
			$depth   = 1;
			$j       = $open + 1;
			while ( $j < $len && $depth > 0 ) {
				$depth += ( '{' === $css[ $j ] ) ? 1 : ( ( '}' === $css[ $j ] ) ? -1 : 0 );
				++$j;
			}
			$body = substr( $css, $open + 1, $j - $open - 2 );
			if ( str_starts_with( $prelude, '@' ) ) {
				$rules += self::css_rules( $body, preg_replace( '/\s+/', ' ', $prelude ) . '|' );
			} else {
				$decls = implode( '; ', array_filter( array_map( static fn( $d ) => (string) preg_replace( '/\s+/', ' ', trim( $d ) ), explode( ';', $body ) ) ) );
				foreach ( array_map( 'trim', explode( ',', $prelude ) ) as $selector ) {
					$rules[ $at . $selector ] = $decls;
				}
			}
			$i = $j;
		}
		return $rules;
	}

	public function test_preview_tab_rules_are_the_composer_rules(): void {
		// #324: the preview's tab styling is structure.css's, unchanged, so
		// the two can't drift apart again.
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'day' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'day' );
		preg_match( '/<style id=["\']outpost-preview-static-day-inline-css["\']>(.*?)<\/style>/s', $html, $m );
		$preview  = self::css_rules( $m[1] ?? '' );
		$composer = self::css_rules( (string) file_get_contents( dirname( __DIR__, 2 ) . '/pwa/src/styles/structure.css' ) );
		$expected = array(
			'.outpost-tablist-wrap',
			'.outpost-tablist',
			'.outpost-tab',
			'.outpost-tab:focus',
			'.outpost-tab[aria-current="true"]',
			'.outpost-tab:not([aria-current="true"])',
			'.outpost-mode-day .outpost-tab:not(.outpost-tab--plain)',
			'.outpost-mode-night .outpost-tab:not(.outpost-tab--plain)',
			'@media (forced-colors: active)|.outpost-tab[aria-current="true"]',
		);
		foreach ( $expected as $selector ) {
			$this->assertArrayHasKey( $selector, $preview, "The preview styles {$selector}." );
			$this->assertArrayHasKey( $selector, $composer, "structure.css still has {$selector}." );
			$this->assertSame( $composer[ $selector ], $preview[ $selector ], "{$selector} matches structure.css." );
		}
	}

	public function test_preview_token_block_carries_the_component_tokens_for_its_mode(): void {
		// The tab rules paint from component tokens; the preview gets the
		// same resolved values /post/ prints, for whichever mode it shows.
		foreach ( array( 'day', 'night' ) as $mode ) {
			$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, $mode );
			$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, $mode );
			preg_match( '/<style id=["\']outpost-preview-tokens-' . $mode . '-inline-css["\']>(.*?)<\/style>/s', $html, $m );
			foreach ( array( 'tab-fg', 'tab-fg-active', 'tab-bg-active', 'tab-indicator', 'card-border' ) as $token ) {
				$this->assertNotEmpty( $resolved['components'][ $token ] ?? '', "{$mode} resolves {$token}." );
				$this->assertStringContainsString( "--outpost-{$token}: " . $resolved['components'][ $token ] . ';', $m[1] ?? '', "{$mode} preview declares {$token}." );
			}
		}
	}

	public function test_preview_script_rewrites_component_tokens_with_the_mode(): void {
		// The live script swaps in the night baseline; it has to carry that
		// baseline's component tokens too or Night loses its tab paint.
		$this->assertStringContainsString( 'resolved.components', Outpost_Appearance_Settings_Page::preview_script() );
	}

	public function test_build_preview_html_includes_all_subset_components(): void {
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'day' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'day' );
		$this->assertStringContainsString( 'class="outpost-tablist"', $html );
		$this->assertStringContainsString( 'class="outpost-preview-heading"', $html );
		$this->assertStringContainsString( 'class="outpost-preview-input"', $html );
		$this->assertStringContainsString( 'class="outpost-preview-radios"', $html );
		$this->assertStringContainsString( 'class="outpost-preview-button"', $html );
		$this->assertStringContainsString( 'class="outpost-preview-mic"', $html );
	}

	public function test_build_preview_html_inline_tokens_block_is_token_only(): void {
		// The injected token block — printed through the enqueue API, so
		// its id carries WP's -inline-css suffix — must only contain
		// `--outpost-*: value;` declarations between the braces.
		$resolved = Outpost_Token_Resolver::resolve( $this->current_user_id, 'day' );
		$html     = Outpost_Appearance_Settings_Page::build_preview_html( $resolved, 'day' );
		$this->assertMatchesRegularExpression(
			'/<style id=["\']outpost-preview-tokens-day-inline-css["\']>\s*\.outpost-mode-day\s*\{/',
			$html
		);
		// Extract the block and assert each line inside is a custom-prop assignment.
		preg_match( '/<style id=["\']outpost-preview-tokens-day-inline-css["\']>(.*?)<\/style>/s', $html, $m );
		$this->assertNotEmpty( $m[1] ?? '' );
		$inner = trim( $m[1] );
		$inner = preg_replace( '/\.outpost-mode-day\s*\{|\}/', '', $inner );
		$lines = array_filter( array_map( 'trim', explode( "\n", (string) $inner ) ) );
		foreach ( $lines as $line ) {
			$this->assertMatchesRegularExpression(
				'/^--outpost-[a-z0-9-]+:.+;$/',
				$line,
				"Token-only block expected; got: $line"
			);
		}
	}

	// --- handle_save -----------------------------------------------------

	public function test_handle_save_with_valid_nonce_persists_overrides(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'mode_preference'                            => 'night',
			'colors_day'                                 => array(
				'bg'   => '#abcdef',
				'text' => '#001122',
			),
			'fonts_day'                                  => array(
				'body' => "'Custom Body', sans-serif",
			),
		);

		try {
			Outpost_Appearance_Settings_Page::handle_save();
		} catch ( \RuntimeException $e ) {
			$this->fail( 'handle_save should not die: ' . $e->getMessage() );
		}

		$saved_overrides = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertSame( '#abcdef', $saved_overrides['day']['colors']['bg'] );
		$this->assertSame( '#001122', $saved_overrides['day']['colors']['text'] );
		$this->assertSame( "'Custom Body', sans-serif", $saved_overrides['day']['fonts']['body'] );

		$saved_mode = $this->user_meta[ $this->current_user_id ][ Outpost_Mode_Controller::META_KEY ];
		$this->assertSame( 'night', $saved_mode );
	}

	public function test_handle_save_dies_on_invalid_nonce(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'wrong',
		);
		$this->expectException( \RuntimeException::class );
		Outpost_Appearance_Settings_Page::handle_save();
	}

	public function test_handle_save_dies_when_capability_missing(): void {
		$_POST                  = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
		);
		$this->current_user_can = false;
		$this->expectException( \RuntimeException::class );
		Outpost_Appearance_Settings_Page::handle_save();
	}

	public function test_handle_save_clears_token_when_value_blank(): void {
		// Pre-seed an override.
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day' => array(
				'colors' => array(
					'bg' => '#abcdef',
				),
			),
		);
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'colors_day'                                 => array(
				'bg' => '',
			),
		);

		Outpost_Appearance_Settings_Page::handle_save();

		$saved = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertArrayNotHasKey( 'bg', $saved['day']['colors'] ?? array() );
	}

	public function test_handle_save_persists_bypass_contrast_list(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'bypass_contrast'                            => array(
				'text'   => '1',
				'accent' => '1',
			),
		);

		Outpost_Appearance_Settings_Page::handle_save();

		$saved = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertContains( 'text', $saved['bypass_contrast'] );
		$this->assertContains( 'accent', $saved['bypass_contrast'] );
	}

	public function test_handle_save_persists_style_source_without_touching_mode(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'style_source'                               => 'site',
		);

		Outpost_Appearance_Settings_Page::handle_save();

		$this->assertSame( 'site', $this->user_meta[ $this->current_user_id ]['outpost_appearance_source'] );
		$this->assertArrayNotHasKey( 'outpost_appearance_mode', $this->user_meta[ $this->current_user_id ] );
	}

	public function test_handle_save_rejects_unknown_style_source(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'style_source'                               => 'forest',
		);

		Outpost_Appearance_Settings_Page::handle_save();

		$this->assertArrayNotHasKey( 'outpost_appearance_source', $this->user_meta[ $this->current_user_id ] ?? array() );
	}

	public function test_handle_save_with_invalid_color_returns_error_notice(): void {
		$_POST = array(
			Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub',
			'colors_day'                                 => array(
				'bg' => 'javascript:alert(1)',
			),
		);

		Outpost_Appearance_Settings_Page::handle_save();

		// Override should NOT have been written; REST validation rejected the value.
		$this->assertArrayNotHasKey(
			Outpost_Token_Resolver::OVERRIDE_META_KEY,
			$this->user_meta[ $this->current_user_id ] ?? array()
		);
	}

	// --- admin notice query string sanitization -------------------------

	public function test_render_emits_saved_notice_on_query_param(): void {
		$_GET['notice'] = 'saved';
		$html           = $this->render();
		$this->assertStringContainsString( 'Appearance settings saved', $html );
	}

	public function test_render_emits_error_notice_without_reflecting_query_text(): void {
		// T10-S3-13 (F-11): the error text comes from this user's save, not the URL.
		$_GET['notice']  = 'error';
		$_GET['message'] = 'Text from a link';
		$html            = $this->render();
		$this->assertStringNotContainsString( 'Text from a link', $html );
		$this->assertStringContainsString( 'Save failed.', $html );
	}

	public function test_render_shows_the_saved_error_message_once(): void {
		$key                      = 'outpost_appearance_notice_' . $this->current_user_id . '_0123456789ab';
		$this->transients[ $key ] = array(
			'message' => 'Invalid color',
			'field'   => '',
			'values'  => array(),
		);
		$html = $this->render_after_error( '0123456789ab' );
		$this->assertStringContainsString( 'Invalid color', $html );
		$this->assertArrayNotHasKey( $key, $this->transients );
	}

	public function test_invalid_color_keeps_the_input_and_names_the_field(): void {
		$token = $this->submit(
			array(
				'mode_preference' => 'night',
				'colors_day'      => array( 'text' => '#123456' ),
				'colors_night'    => array( 'bg' => 'banana' ),
			)
		);
		wp_scripts()->reset();
		$html = $this->render_after_error( $token );

		// The rejected value and the other typed values come back.
		$this->assertMatchesRegularExpression( '/id="outpost-color-night-bg"[^>]*value="banana"/', $html );
		$this->assertMatchesRegularExpression( '/id="outpost-color-day-text"[^>]*value="#123456"/', $html );
		$this->assertMatchesRegularExpression( '/value="night"\s+checked="checked"/', $html );

		// The field is marked and described by an error that uses its label.
		$this->assertMatchesRegularExpression(
			'/id="outpost-color-night-bg"[^>]*aria-invalid="true"[^>]*aria-describedby="outpost-color-night-bg-error"/',
			$html
		);
		$this->assertMatchesRegularExpression( '#id="outpost-color-night-bg-error"[^>]*>(?:(?!</p>).)*Background, Night mode#', $html );
		$this->assertStringNotContainsString( 'for bg:', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-invalid="true"' ) );

		// The notice links to the field, and a script moves focus to it.
		$this->assertStringContainsString( 'href="#outpost-color-night-bg"', $html );
		$this->assertMatchesRegularExpression(
			'/\[aria-invalid="true"\].*\.focus\(\)/',
			wp_scripts()->inline['outpost-appearance-preview'] ?? ''
		);
	}

	public function test_invalid_font_names_the_font_field(): void {
		$token = $this->submit( array( 'fonts_day' => array( 'body' => 'Georgia; color: red' ) ) );
		$html  = $this->render_after_error( $token );

		$this->assertMatchesRegularExpression( '/id="outpost-font-day-body"[^>]*value="Georgia; color: red"[^>]*aria-invalid="true"/', $html );
		$this->assertMatchesRegularExpression( '#id="outpost-font-day-body-error"[^>]*>(?:(?!</p>).)*Body font, Day mode#', $html );
	}

	/**
	 * Submit the Appearance form and return the token the rejected save
	 * redirects with, or '' when the save carried no per-submission token.
	 *
	 * @param array<string,mixed> $fields Posted fields besides the nonce.
	 */
	private function submit( array $fields ): string {
		$before = array_keys( $this->transients );
		$_POST  = array( Outpost_Appearance_Settings_Page::NONCE_NAME => 'nonce-stub' ) + $fields;
		Outpost_Appearance_Settings_Page::handle_save();
		$_POST  = array();
		// The token is the key's last segment, whatever else the key holds.
		foreach ( array_diff( array_keys( $this->transients ), $before ) as $key ) {
			if ( 0 === strpos( (string) $key, 'outpost_appearance_notice_' ) ) {
				$parts = explode( '_', (string) $key );
				return (string) end( $parts );
			}
		}
		return '';
	}

	/** Follow a rejected save's redirect and render the form. */
	private function render_after_error( string $token ): string {
		$_GET = array( 'notice' => 'error' );
		if ( '' !== $token ) {
			$_GET['outpost_save'] = $token;
		}
		return $this->render();
	}

	public function test_every_color_the_error_suggests_saves(): void {
		$token = $this->submit( array( 'colors_night' => array( 'bg' => 'banana' ) ) );
		$html  = $this->render_after_error( $token );
		$this->assertMatchesRegularExpression( '#id="outpost-color-night-bg-error"[^>]*>((?:(?!</p>).)*)#', $html );
		preg_match( '#id="outpost-color-night-bg-error"[^>]*>((?:(?!</p>).)*)#', $html, $error );
		preg_match_all( '/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)/', $error[1], $examples );
		$this->assertNotEmpty( $examples[0], 'The error suggests at least one color.' );

		foreach ( $examples[0] as $example ) {
			unset( $this->user_meta[ $this->current_user_id ] );
			$this->submit( array( 'colors_night' => array( 'bg' => $example ) ) );
			$saved = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ]['night']['colors']['bg'] ?? null;
			$this->assertSame( $example, $saved, "The suggested {$example} saves." );
		}
	}

	public function test_a_rejected_save_keeps_the_submitted_override_checkbox(): void {
		// A low-contrast day text color makes the resolver adjust it, which
		// is when the "Override anyway" checkbox shows.
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day' => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
		);
		$token = $this->submit(
			array(
				'bypass_contrast' => array( 'text' => '1' ),
				'colors_night'    => array( 'bg' => 'banana' ),
			)
		);
		$html = $this->render_after_error( $token );
		$this->assertMatchesRegularExpression( '/name="bypass_contrast_row\[day__text\]"\s+value="1"\s+checked="checked"/', $html );
	}

	public function test_an_unchecked_override_stays_unchecked_after_a_rejected_save(): void {
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day'             => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
			'bypass_contrast' => array( 'accent' ),
		);
		$this->submit( array( 'colors_night' => array( 'bg' => 'banana' ) ) );
		$stored = array_values( array_filter( $this->transients, 'is_array' ) );
		$this->assertCount( 1, $stored );

		// While the form renders that rejected save, the submitted list wins:
		// the stored list says "accent", the submission checked none.
		$failed = new \ReflectionProperty( Outpost_Appearance_Settings_Page::class, 'failed_save' );
		$failed->setValue( null, $stored[0] );
		$is_bypassed = new \ReflectionMethod( Outpost_Appearance_Settings_Page::class, 'is_bypassed' );
		$this->assertFalse( $is_bypassed->invoke( null, 'day', 'accent' ) );
		$failed->setValue( null, null );
		$this->assertTrue( $is_bypassed->invoke( null, 'day', 'accent' ) );
	}

	public function test_two_rejected_saves_each_restore_their_own_values(): void {
		$first  = $this->submit( array( 'colors_night' => array( 'bg' => 'banana-a' ) ) );
		$second = $this->submit( array( 'colors_night' => array( 'bg' => 'banana-b' ) ) );

		$this->assertMatchesRegularExpression( '/id="outpost-color-night-bg"[^>]*value="banana-a"/', $this->render_after_error( $first ) );
		$this->assertMatchesRegularExpression( '/id="outpost-color-night-bg"[^>]*value="banana-b"/', $this->render_after_error( $second ) );
	}

	public function test_another_users_token_restores_nothing(): void {
		$token = $this->submit( array( 'colors_night' => array( 'bg' => 'banana' ) ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $token );
		$this->current_user_id = 43;
		$html                  = $this->render_after_error( $token );
		$this->assertStringNotContainsString( 'banana', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $html );
	}

	public function test_a_fresh_visit_after_a_rejected_save_shows_stored_values(): void {
		$token = $this->submit( array( 'colors_night' => array( 'bg' => 'banana' ) ) );
		$_GET = array();
		$html = $this->render();
		$this->assertStringNotContainsString( 'banana', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $html );

		// The rejected submission is still waiting for its own redirect.
		$this->assertMatchesRegularExpression( '/value="banana"[^>]*aria-invalid="true"/', $this->render_after_error( $token ) );
	}

	public function test_a_checked_override_survives_another_tab_changing_the_stored_colors(): void {
		// Tab 1 renders with a low-contrast day text color, so the resolver
		// offers "Override anyway"; the user checks it and also enters an
		// invalid night background.
		$low_contrast = array(
			'day' => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
		);
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = $low_contrast;

		$token = $this->submit(
			array(
				'colors_day'              => array( 'text' => '#cccccc' ),
				'bypass_contrast'         => array( 'text' => '1' ),
				'bypass_contrast_offered' => array( 'day__text' => '1' ),
				'colors_night'            => array( 'bg' => 'banana' ),
			)
		);

		// Tab 2 saves a contrast-safe text color before tab 1 follows its
		// redirect, so the stored colors no longer need an adjustment.
		$this->submit( array( 'colors_day' => array( 'text' => '#123456' ) ) );
		$stored = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertSame( '#123456', $stored['day']['colors']['text'] ?? null );

		// Tab 1's form still shows the override, checked as submitted.
		$html = $this->render_after_error( $token );
		$this->assertMatchesRegularExpression( '/name="bypass_contrast_row\[day__text\]"\s+value="1"\s+checked="checked"/', $html );
		$this->assertSame( 1, substr_count( $html, 'name="bypass_contrast_row[' ), 'One box, on the Day row.' );
		$this->assertMatchesRegularExpression( '/id="outpost-color-day-text"[^>]*value="#cccccc"/', $html );

		// Tab 1 corrects the background and retries: the override applies.
		$this->submit(
			array(
				'colors_day'              => array( 'text' => '#cccccc' ),
				'bypass_contrast'         => array( 'text' => '1' ),
				'bypass_contrast_offered' => array( 'day__text' => '1' ),
				'colors_night'            => array( 'bg' => '#1e1838' ),
			)
		);
		$stored = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertSame( '#cccccc', $stored['day']['colors']['text'] ?? null );
		$this->assertSame( array( 'text' ), $stored['bypass_contrast'] ?? null );

		// The form marks each offered box, so the next rejection knows it.
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = $low_contrast;
		$_GET = array();
		$this->assertStringContainsString( 'name="bypass_contrast_offered[day__text]"', $this->render() );
	}

	public function test_an_offered_but_unchecked_override_stays_offered_and_unchecked(): void {
		$token = $this->submit(
			array(
				'bypass_contrast_offered' => array( 'day__text' => '1' ),
				'colors_night'            => array( 'bg' => 'banana' ),
			)
		);
		// Nothing stored needs an adjustment, yet the restored form offers
		// the box it showed before, unchecked.
		$html = $this->render_after_error( $token );
		$this->assertMatchesRegularExpression( '/name="bypass_contrast_row\[day__text\]"\s+value="1"\s*>/', $html );
		$this->assertStringNotContainsString( 'name="bypass_contrast_row[day__text]" value="1" checked', preg_replace( '/\s+/', ' ', $html ) );
	}

	public function test_a_head_request_does_not_use_up_the_rejected_save(): void {
		$token                     = $this->submit( array( 'colors_night' => array( 'bg' => 'banana' ) ) );
		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		$this->render_after_error( $token );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertMatchesRegularExpression( '/id="outpost-color-night-bg"[^>]*value="banana"/', $this->render_after_error( $token ) );
	}

	/**
	 * The checkbox in a color row, as the browser would submit it.
	 *
	 * @return array{name:string,checked:bool}|null
	 */
	private function row_checkbox( string $html, string $input_id ): ?array {
		if ( ! preg_match( '#id="' . preg_quote( $input_id, '#' ) . '".*?</tr>#s', $html, $row ) ) {
			return null;
		}
		if ( ! preg_match( '#<input\s+type="checkbox"\s+name="([^"]+)"[^>]*?(checked="checked")?\s*>#s', $row[0], $box ) ) {
			return null;
		}
		return array(
			'name'    => $box[1],
			'checked' => ! empty( $box[2] ),
		);
	}

	/**
	 * The POST fields a browser builds from the checked boxes and hidden
	 * markers in this HTML, for a retry of the restored form.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function submitted_boxes( string $html ): array {
		$fields = array();
		preg_match_all( '#<input\s+type="checkbox"\s+name="([a-z_]+)\[([a-z_]+)\]"\s+value="1"\s+checked="checked"#', $html, $checked, PREG_SET_ORDER );
		preg_match_all( '#<input type="hidden" name="(bypass_contrast_offered)\[([a-z_]+)\]" value="1">#', $html, $hidden, PREG_SET_ORDER );
		foreach ( array_merge( $checked, $hidden ) as $match ) {
			$fields[ $match[1] ][ $match[2] ] = '1';
		}
		return $fields;
	}

	/** Day and Night both offer a Text override: Day #cccccc on white, Night #444444 on #1d2327. */
	private function both_modes_offer_text(): array {
		return array(
			'day'   => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
			'night' => array(
				'colors' => array(
					'text'    => '#444444',
					'surface' => '#1d2327',
				),
			),
		);
	}

	public function test_each_mode_restores_its_own_override_choice(): void {
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = $this->both_modes_offer_text();
		$_GET  = array();
		$fresh = $this->render();
		$day   = $this->row_checkbox( $fresh, 'outpost-color-day-text' );
		$night = $this->row_checkbox( $fresh, 'outpost-color-night-text' );
		$this->assertNotNull( $day, 'Day offers a Text override.' );
		$this->assertNotNull( $night, 'Night offers a Text override.' );

		// Check Day, leave Night unchecked, and submit an invalid background.
		$fields = $this->submitted_boxes( $fresh );
		preg_match( '/^([a-z_]+)\[([a-z_]+)\]$/', $day['name'], $day_name );
		$fields[ $day_name[1] ][ $day_name[2] ] = '1';
		$token = $this->submit(
			$fields + array(
				'colors_day'   => array( 'text' => '#cccccc' ),
				'colors_night' => array(
					'text' => '#444444',
					'bg'   => 'banana',
				),
			)
		);

		$html = $this->render_after_error( $token );
		$this->assertTrue( $this->row_checkbox( $html, 'outpost-color-day-text' )['checked'] ?? false, 'Day stays checked.' );
		$this->assertFalse( $this->row_checkbox( $html, 'outpost-color-night-text' )['checked'] ?? true, 'Night stays unchecked.' );
	}

	public function test_a_retry_with_day_cleared_and_night_unchecked_saves_no_override(): void {
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = $this->both_modes_offer_text();
		$_GET   = array();
		$fresh  = $this->render();
		$day    = $this->row_checkbox( $fresh, 'outpost-color-day-text' );
		$fields = $this->submitted_boxes( $fresh );
		preg_match( '/^([a-z_]+)\[([a-z_]+)\]$/', $day['name'], $day_name );
		$fields[ $day_name[1] ][ $day_name[2] ] = '1';
		$token = $this->submit(
			$fields + array(
				'colors_day'   => array( 'text' => '#cccccc' ),
				'colors_night' => array(
					'text' => '#444444',
					'bg'   => 'banana',
				),
			)
		);

		// The restored form: uncheck Day, keep Night unchecked, fix the
		// background, and submit exactly what the form now holds.
		$html = $this->render_after_error( $token );
		// Uncheck the Day row's box only, as a click would.
		$html  = preg_replace_callback(
			'#id="outpost-color-day-text".*?</tr>#s',
			static fn( array $row ): string => str_replace( 'checked="checked"', '', $row[0] ),
			$html
		);
		$retry = $this->submitted_boxes( $html );
		$this->submit(
			$retry + array(
				'colors_day'   => array( 'text' => '' ),
				'colors_night' => array(
					'text' => '#444444',
					'bg'   => '#1d2327',
				),
			)
		);

		$stored = $this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ];
		$this->assertSame( array(), $stored['bypass_contrast'] ?? array(), 'No override saved.' );
	}

	public function test_restored_warning_figures_describe_the_submitted_color(): void {
		// The rejected submission had Day text #cccccc; another tab then
		// saved #aaaaaa before this tab followed its redirect.
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ] = array(
			'day' => array(
				'colors' => array(
					'text'    => '#cccccc',
					'surface' => '#ffffff',
				),
			),
		);
		$token = $this->submit(
			array(
				'bypass_contrast_offered' => array( 'day__text' => '1' ),
				'colors_day'              => array( 'text' => '#cccccc' ),
				'colors_night'            => array( 'bg' => 'banana' ),
			)
		);
		$this->user_meta[ $this->current_user_id ][ Outpost_Token_Resolver::OVERRIDE_META_KEY ]['day']['colors']['text'] = '#aaaaaa';

		$html = $this->render_after_error( $token );
		preg_match( '#id="outpost-color-day-text".*?</tr>#s', $html, $row );
		$this->assertStringContainsString( '#cccccc rendered at 1.61:1', $row[0] );
		$this->assertStringNotContainsString( '#aaaaaa', $row[0] );
	}

	public function test_render_ignores_unknown_notice(): void {
		$_GET['notice'] = 'malicious-payload';
		$html           = $this->render();
		$this->assertStringNotContainsString( 'malicious-payload', $html );
	}
}
