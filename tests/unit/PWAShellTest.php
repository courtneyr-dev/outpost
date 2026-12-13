<?php
/**
 * Unit tests for Outpost_PWA_Shell.
 *
 * The shell has two main rendering branches and two artefact endpoints:
 *
 *  - render() emits the composer shell HTML when outpost_is_ready() is true.
 *  - render() emits the install-prompt page when first_unsatisfied() returns
 *    a chain entry. The page consumes outpost_dependency_presentation() so
 *    the label/wp.org slug stay in sync with the admin notice path.
 *  - render_manifest() emits a JSON manifest with name + scope + start_url.
 *  - render_service_worker() emits a JS stub with at least one event listener.
 *
 * Body assertions stay light — exact HTML belongs in an integration suite,
 * not here. We assert on the structural hooks the rest of the system reads:
 *  - the install-prompt root class (`outpost-install-prompt`)
 *  - the composer root class (`outpost-composer-shell`)
 *  - manifest scope (`/post/`)
 *  - service worker scope is also `/post/` (Decision #128 in CLAUDE.md)
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Mock;
use Outpost_PWA_Shell;

/**
 * @covers \Outpost_PWA_Shell
 */
final class PWAShellTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		WP_Mock::userFunction( 'nocache_headers' )->andReturnNull();
		// Workaround for WP_Mock 1.x: Filter::$filtersWithAnyArgs is static and
		// leaks across tests. A prior test that called ->withAnyArgs() will
		// poison every subsequent apply_filters() call for that filter name —
		// the static gets read on apply() and the input value is replaced with
		// a random integer, which then fails any downstream array lookup.
		$ref  = new \ReflectionClass( \WP_Mock\Filter::class );
		$prop = $ref->getProperty( 'filtersWithAnyArgs' );
		$prop->setValue( null, array() );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		parent::tearDown();
	}

	/**
	 * Stub WP env so outpost_is_ready() returns true.
	 *
	 * Uses andReturnUsing closures throughout so stubs match every invocation
	 * regardless of how many times the SUT calls them. (The detector tests
	 * established this pattern in A1.)
	 */
	private function stub_ready_environment(): void {
		WP_Mock::userFunction( 'get_bloginfo' )
			->andReturnUsing( static fn(): string => '6.9' );
		WP_Mock::userFunction( 'is_plugin_active' )
			->andReturnUsing(
				static function ( $file ): bool {
					return in_array(
						$file,
						array(
							OUTPOST_INDIEAUTH_PLUGIN_FILE,
							OUTPOST_MICROPUB_PLUGIN_FILE,
						),
						true
					);
				}
			);
		WP_Mock::userFunction( 'get_plugins' )
			->andReturnUsing(
				static fn(): array => array(
					OUTPOST_INDIEAUTH_PLUGIN_FILE => array( 'Name' => 'IndieAuth' ),
					OUTPOST_MICROPUB_PLUGIN_FILE  => array( 'Name' => 'Micropub' ),
				)
			);
		WP_Mock::userFunction( 'home_url' )
			->andReturnUsing( static fn( string $path = '' ): string => 'https://example.test' . $path );
	}

	/**
	 * Stub WP env so IndieAuth is missing — first_unsatisfied() returns the IndieAuth file.
	 */
	private function stub_indieauth_missing_environment(): void {
		WP_Mock::userFunction( 'get_bloginfo' )
			->andReturnUsing( static fn(): string => '6.9' );
		WP_Mock::userFunction( 'is_plugin_active' )
			->andReturnUsing( static fn(): bool => false );
		WP_Mock::userFunction( 'get_plugins' )
			->andReturnUsing( static fn(): array => array() );
		WP_Mock::userFunction( 'self_admin_url' )
			->andReturnUsing( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		WP_Mock::userFunction( 'wp_nonce_url' )
			->andReturnUsing( static fn( string $url ): string => $url . '&_wpnonce=test' );
	}

	/** @test */
	public function render_emits_composer_shell_when_ready(): void {
		$this->stub_ready_environment();
		// The shell prints the stored appearance mode as a body class; the
		// unit bootstrap defines neither user function, so stub both.
		WP_Mock::userFunction( 'get_current_user_id' )
			->andReturnUsing( static fn(): int => 7 );
		WP_Mock::userFunction( 'get_user_meta' )
			->andReturnUsing(
				static fn( int $user_id, string $key ): string => array(
					'outpost_appearance_mode'   => 'night',
					'outpost_appearance_source' => 'outpost',
				)[ $key ] ?? ''
			);

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'outpost-source-outpost',
			$out,
			'The stored style source must reach the shell body class.'
		);
		$this->assertStringNotContainsString(
			'outpost-appearance-user',
			$out,
			'Outpost Default without overrides prints no per-user token CSS.'
		);
		$this->assertStringContainsString(
			'assets/js/appearance-boot.js',
			$out,
			'The appearance boot script must load before the composer root.'
		);
		$this->assertLessThan(
			strpos( $out, 'id="outpost-root"' ),
			strpos( $out, 'appearance-boot.js' ),
			'The boot script must run before the composer root is parsed.'
		);

		$this->assertStringContainsString(
			'outpost-composer-shell',
			$out,
			'Ready state must render the composer shell root.'
		);
		$this->assertStringNotContainsString(
			'outpost-install-prompt',
			$out,
			'Ready state must NOT render the install-prompt fallback.'
		);
		$this->assertStringContainsString(
			'outpost-mode-night',
			$out,
			'The stored per-user mode must reach the shell body class.'
		);
	}

	/** @test */
	public function render_uses_system_mode_class_when_current_user_id_is_null(): void {
		$this->stub_ready_environment();
		WP_Mock::userFunction( 'get_current_user_id' )
			->andReturnUsing( static fn() => null );

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'outpost-mode-system',
			$out,
			'Null current-user IDs must fall back to system mode without errors.'
		);
	}

	/** @test */
	public function render_preserves_valid_filtered_mode_class(): void {
		$this->stub_ready_environment();

		WP_Mock::onFilter( 'outpost_shell_mode_class' )
			->withAnyArgs()
			->reply( 'outpost-mode-night' );

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'outpost-mode-night',
			$out,
			'Valid mode-class filter values must be preserved.'
		);
	}

	/** @test */
	public function render_falls_back_to_system_for_invalid_filtered_mode_class(): void {
		$this->stub_ready_environment();

		WP_Mock::onFilter( 'outpost_shell_mode_class' )
			->withAnyArgs()
			->reply( 'outpost-mode-invalid' );

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'outpost-mode-system',
			$out,
			'Invalid mode-class filter values must collapse to system mode.'
		);
	}

	/** @test */
	public function render_emits_install_prompt_when_indieauth_missing(): void {
		$this->stub_indieauth_missing_environment();

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'outpost-install-prompt', $out );
		$this->assertStringContainsString( 'IndieAuth', $out, 'Install prompt must show the IndieAuth label from the presentation map.' );
		$this->assertStringContainsString( 'install-plugin', $out, 'Install prompt for an absent plugin must offer an install link.' );
	}

	/** @test */
	public function render_install_prompt_consumes_filtered_presentation(): void {
		$this->stub_indieauth_missing_environment();

		WP_Mock::onFilter( 'outpost_dependency_presentation' )
			->withAnyArgs()
			->reply(
				array(
					OUTPOST_INDIEAUTH_PLUGIN_FILE => array(
						'label' => 'Custom Auth Plugin',
						'slug'  => 'indieauth',
					),
					OUTPOST_MICROPUB_PLUGIN_FILE  => array(
						'label' => 'Micropub',
						'slug'  => 'micropub',
					),
				)
			);

		ob_start();
		Outpost_PWA_Shell::render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Custom Auth Plugin', $out );
		$this->assertStringNotContainsString( '>IndieAuth<', $out, 'Filtered label must replace the default.' );
	}

	/** @test */
	public function render_manifest_emits_json_with_post_scope(): void {
		WP_Mock::userFunction( 'home_url' )
			->andReturnUsing( static fn( string $path = '' ): string => 'https://example.test' . $path );

		ob_start();
		Outpost_PWA_Shell::render_manifest();
		$out = ob_get_clean();

		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 'Outpost', $decoded['name'] );
		$this->assertSame( '/post/', $decoded['scope'] );
		$this->assertSame( '/post/', $decoded['start_url'] );
		$this->assertSame( 'standalone', $decoded['display'] );
	}

	/** @test */
	public function render_manifest_keeps_json_default_escaping(): void {
		WP_Mock::userFunction( 'home_url' )
			->andReturnUsing( static fn( string $path = '' ): string => 'https://example.test' . $path );

		ob_start();
		Outpost_PWA_Shell::render_manifest();
		$out = (string) ob_get_clean();

		// No JSON_UNESCAPED_* flag: slashes leave the encoder escaped, so a
		// filtered value can never close a surrounding script context.
		$this->assertStringContainsString( '"scope":"\/post\/"', $out );
		$this->assertStringNotContainsString( '"/post/"', $out );
	}

	/** @test */
	public function render_manifest_ships_raster_icons_for_webapk_minting(): void {
		WP_Mock::userFunction( 'home_url' )
			->andReturnUsing( static fn( string $path = '' ): string => 'https://example.test' . $path );

		ob_start();
		Outpost_PWA_Shell::render_manifest();
		$out = ob_get_clean();

		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded );
		$icons = $decoded['icons'];

		// Android's WebAPK minting — the install path that puts a PWA into
		// the system share sheet — needs fixed-size raster icons. Assert
		// each raster entry independently (no OR-assertions): a 192 and a
		// 512 with purpose "any", plus a 512 maskable.
		$by_size_purpose = array();
		foreach ( $icons as $icon ) {
			$by_size_purpose[ $icon['sizes'] . '|' . $icon['purpose'] . '|' . $icon['type'] ] = $icon['src'];
		}
		$this->assertArrayHasKey( '192x192|any|image/png', $by_size_purpose, 'Manifest must ship a 192px raster icon.' );
		$this->assertArrayHasKey( '512x512|any|image/png', $by_size_purpose, 'Manifest must ship a 512px raster icon.' );
		$this->assertArrayHasKey( '512x512|maskable|image/png', $by_size_purpose, 'Manifest must ship a 512px maskable raster icon.' );

		// The share_target contract the Android share sheet registers. Level 2
		// (POST + multipart) is what lets the sheet offer Outpost for a photo;
		// the `photos` files param is the field the service worker reads.
		$this->assertSame( '/post/share-target', $decoded['share_target']['action'] );
		$this->assertSame( 'POST', $decoded['share_target']['method'] );
		$this->assertSame( 'multipart/form-data', $decoded['share_target']['enctype'] );
		$this->assertSame( 'title', $decoded['share_target']['params']['title'] );
		$this->assertSame( 'text', $decoded['share_target']['params']['text'] );
		$this->assertSame( 'url', $decoded['share_target']['params']['url'] );
		$this->assertSame( 'photos', $decoded['share_target']['params']['files'][0]['name'] );
		$this->assertSame( array( 'image/*' ), $decoded['share_target']['params']['files'][0]['accept'] );
	}

	/** @test */
	public function render_service_worker_parks_shared_photos_and_opens_the_photo_tab(): void {
		ob_start();
		Outpost_PWA_Shell::render_service_worker();
		$out = ob_get_clean();

		// The share-sheet POST is the one non-GET the worker owns: it must be
		// matched before the generic non-GET passthrough, park the files in
		// the inbox the composer reads, and redirect to the Photo tab.
		$post_branch = strpos( $out, "request.method === 'POST' && is_share_target_request" );
		$get_gate    = strpos( $out, "request.method !== 'GET'" );
		$this->assertNotFalse( $post_branch, 'Service worker must handle the share-target POST.' );
		$this->assertNotFalse( $get_gate );
		$this->assertLessThan( $get_gate, $post_branch, 'The share POST branch must run before the non-GET passthrough.' );
		$this->assertStringContainsString( "'outpost-share-inbox'", $out );
		$this->assertStringContainsString( "form.getAll('photos')", $out );
		$this->assertStringContainsString( "'?mode=photo&shared=photos' + refused, 303", $out );
		// T10-S3-05 v1.1: two inbox slots, never overwritten; nothing else is parked.
		$this->assertStringContainsString( "const SHARE_INBOX_CANDIDATE_KEY = 'candidate';", $out );
		$this->assertStringNotContainsString( 'image/heic', $out );
		$this->assertStringNotContainsString( '.put(payload', $out );
	}

	/** @test */
	public function render_service_worker_keeps_shell_scripts_from_outside_the_plugin_for_offline_use(): void {
		ob_start();
		Outpost_PWA_Shell::render_service_worker();
		$out = ob_get_clean();

		// A theme's appearance bridge rides outpost_shell_script_handles from the
		// theme directory, outside the plugin's cache-first asset paths. Without a
		// cached copy, a shell opened offline loses the site's light/dark preference.
		$this->assertStringContainsString( "request.destination === 'script' || request.destination === 'style'", $out );
		$this->assertStringContainsString( "url.pathname.startsWith('/wp-json/')", $out, 'REST responses must never match the shell-asset branch.' );
		$this->assertStringContainsString( 'event.respondWith(network_first_asset(request))', $out );

		$static_branch = strpos( $out, 'if (is_static_asset(url))' );
		$shell_branch  = strpos( $out, 'if (is_shell_subresource(request, url))' );
		$this->assertNotFalse( $static_branch );
		$this->assertNotFalse( $shell_branch );
		$this->assertLessThan( $shell_branch, $static_branch, 'Plugin assets must keep the cache-first branch.' );
	}

	/**
	 * Render the service worker against a manifest written to a temp dir.
	 *
	 * @param array<string, mixed>|null $manifest Vite manifest, or null for no build.
	 * @return string The rendered worker.
	 */
	private function render_worker_with_manifest( ?array $manifest ): string {
		$root = sys_get_temp_dir() . '/outpost-pwa-shell-' . uniqid( '', true );
		$path = $root . '/.vite/manifest.json';
		if ( null !== $manifest ) {
			mkdir( $root . '/.vite', 0700, true );
			file_put_contents( $path, (string) json_encode( $manifest ) );
		}
		\Outpost_PWA_Assets::override_paths_for_tests( $path, 'http://example.test/wp-content/plugins/outpost/build/pwa/' );
		try {
			ob_start();
			Outpost_PWA_Shell::render_service_worker();
			return (string) ob_get_clean();
		} finally {
			\Outpost_PWA_Assets::override_paths_for_tests( null, null );
			if ( null !== $manifest ) {
				unlink( $path );
				rmdir( $root . '/.vite' );
				rmdir( $root );
			}
		}
	}

	/** @test */
	public function render_service_worker_precaches_the_current_bundle_so_the_first_visit_works_offline(): void {
		$out = $this->render_worker_with_manifest(
			array(
				'pwa/src/index.tsx' => array(
					'file'    => 'assets/index-AbC123.js',
					'isEntry' => true,
					'css'     => array( 'assets/index-DeF456.css' ),
				),
			)
		);

		// The first page loads the bundle before the worker controls it, so
		// the fetch handler never sees that request; only the install-time
		// precache can store it (common-tasks "Post while offline").
		$this->assertStringContainsString(
			'const BUNDLE_URLS = ["http:\/\/example.test\/wp-content\/plugins\/outpost\/build\/pwa\/assets\/index-AbC123.js","http:\/\/example.test\/wp-content\/plugins\/outpost\/build\/pwa\/assets\/index-DeF456.css"];',
			$out,
			'The hashed JS bundle and stylesheet must be listed, JS first.'
		);
		$precache = substr( $out, (int) strpos( $out, 'const PRECACHE_URLS' ) );
		$precache = substr( $precache, 0, (int) strpos( $precache, '];' ) );
		$this->assertStringContainsString( '...BUNDLE_URLS,', $precache, 'The install-time precache must include the bundle.' );
	}

	/** @test */
	public function render_service_worker_stays_valid_without_a_build(): void {
		$out = $this->render_worker_with_manifest( null );

		$this->assertStringContainsString( 'const PRECACHE_URLS', $out );
		$this->assertStringContainsString( 'const BUNDLE_URLS = [];', $out, 'No build means no bundle URLs, never a null entry.' );
	}

	/** @test */
	public function render_service_worker_emits_javascript_with_post_scope_only(): void {
		ob_start();
		Outpost_PWA_Shell::render_service_worker();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'self.addEventListener', $out );
		// Service worker scope is /post/ only — never the whole site (CLAUDE.md Standards §128).
		$this->assertStringContainsString( '/post/', $out );
	}
}
