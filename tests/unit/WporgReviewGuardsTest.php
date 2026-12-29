<?php
/**
 * Regression guards for the WordPress.org plugin review of 2026-09-14.
 *
 * Each test scans the shipped PHP source with PHP's own tokenizer, so a
 * mention in a comment or docblock never trips it; only code does.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class WporgReviewGuardsTest extends TestCase {

	/**
	 * Every shipped PHP file: the main file, uninstall.php, and includes/.
	 *
	 * @return array<string, array<int, mixed>> Path relative to the plugin root => tokens.
	 */
	private static function shipped_tokens(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/outpost.php', $root . '/uninstall.php' );
		$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		$out = array();
		foreach ( $files as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$tokens = array_values(
				array_filter(
					token_get_all( (string) file_get_contents( $path ) ),
					static fn( $t ) => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
				)
			);
			$out[ substr( $path, strlen( $root ) + 1 ) ] = $tokens;
		}
		return $out;
	}

	private static function text( $token ): string {
		return is_array( $token ) ? $token[1] : $token;
	}

	/**
	 * T10-S3-06: the server's idea of the Outpost PWA client_id (origin plus
	 * Outpost_Client_Identity::COMPOSER_PATH) must match what the PWA sends
	 * (origin plus COMPOSER_URL in pwa/src/index.tsx). If they drift, the
	 * PWA silently loses connected-account enrichment.
	 */
	public function test_server_composer_path_matches_the_pwa_client_id_path(): void {
		$root = dirname( __DIR__, 2 );
		$php  = (string) file_get_contents( $root . '/includes/auth/class-outpost-client-identity.php' );
		$ts   = (string) file_get_contents( $root . '/pwa/src/index.tsx' );
		$this->assertSame( 1, preg_match( "/const COMPOSER_PATH = '([^']+)';/", $php, $server ) );
		$this->assertSame( 1, preg_match( "/const COMPOSER_URL = '([^']+)';/", $ts, $pwa ) );
		$this->assertSame( $pwa[1], $server[1] );
	}

	/**
	 * T10-S3-09: test fixtures and test-time HTTP interception never ship.
	 * The Test fetch-recent provider and the WireMock rewriter live only
	 * under tests/, and no shipped PHP mentions them or branches on the
	 * integration-test mock-server constant.
	 */
	/**
	 * T10-S3-10: shipped PHP logs only through Outpost_Debug_Log, which is
	 * gated on WP_DEBUG === true, and no log call is handed a response body,
	 * a raw error message, error data, headers, or a credential.
	 */
	/**
	 * T10-S3-13: share intake never uses wp_kses() as URL sanitization, and
	 * the affected handlers read query values through the narrow helpers
	 * instead of comparing or casting raw $_GET values.
	 */
	/** Check setup instructions against the platform and the distributed build inputs. */
	public function test_review_setup_instructions(): void {
		$root   = dirname( __DIR__, 2 );
		$admin  = (string) file_get_contents( $root . '/includes/class-admin-page.php' );
		$readme = (string) file_get_contents( $root . '/readme.txt' );
		$this->assertStringContainsString( 'On supported Android browsers', $admin );
		$this->assertStringContainsString( 'iPhone sharing requires a compatible Shortcut', $admin );
		$this->assertMatchesRegularExpression( '/git checkout [a-f0-9]{40}/', $readme );
		$this->assertStringNotContainsString( 'only the URL you pasted is sent', $readme );
		$this->assertStringContainsString( 'site-wide', $readme );
	}

	/**
	 * T10-S3-12 (F-16): the WordPress.org readme stays under 10,000 bytes and
	 * keeps the header, the external-service disclosures, the source and build
	 * instructions, and the third-party license note. Older changelog entries
	 * live in CHANGELOG.md, which the package excludes.
	 */
	public function test_readme_is_small_and_keeps_what_review_needs(): void {
		$root   = dirname( __DIR__, 2 );
		$readme = (string) file_get_contents( $root . '/readme.txt' );
		$this->assertLessThan( 10000, strlen( $readme ), 'readme.txt must stay under 10,000 bytes.' );

		foreach ( array(
			'=== Outpost Mobile Publishing ===',
			'Contributors:',
			'Tags:',
			'Tested up to:',
			'Stable tag:        1.1.4',
			'License:           GPLv2 or later',
			'Requires at least:',
			'Requires PHP:',
			'Requires Plugins:  indieauth, micropub',
			'== Installation ==',
			'== External services ==',
			'== Source Code ==',
			'== Changelog ==',
			'= 1.1.4 =',
			'= 1.1.3 =',
			'= 1.1.2 =',
			'`pwa/src/`',
			'`src/`',
			'npm run build:all',
			'npm run build:wp',
			'THIRD-PARTY-LICENSES.txt',
			'github.com/courtneyr-dev/outpost',
			// T10-S4-05 (F-23): the paths are root-relative, so say so.
			'= Does it work when WordPress is in a subdirectory? =',
		) as $needle ) {
			$this->assertStringContainsString( $needle, $readme, "readme.txt keeps: $needle" );
		}
		foreach ( array(
			'api.telegra.ph', 'api.beehiiv.com', 'api.buttondown.email', 'api.convertkit.com', 'write.as',
			'Vimeo', 'YouTube', 'Spotify', 'SoundCloud', 'TMDB', 'Open Library', 'MusicBrainz', 'RAWG', 'BoardGameGeek', 'Foursquare',
			'nominatim.openstreetmap.org', 'api.notion.com', 'api.ouraring.com', 'api.prod.whoop.com', 'www.polaraccesslink.com',
			'ridewithgps.com', 'api.ravelry.com', 'Facebook', 'Threads', 'Pinterest', 'Reddit', 'LinkedIn', 'Instagram', 'TikTok',
			'Flickr', 'www.icloud.com/shortcuts/',
		) as $service ) {
			$this->assertStringContainsString( $service, $readme, "External services discloses $service." );
		}
		// T10-S4-02 (F-24): Outpost has no webmention sender, so Bridgy is
		// not a service it contacts; the readme says so instead of listing it.
		$this->assertStringNotContainsString( '* Bridgy', $readme, 'Bridgy is not listed as a service Outpost contacts.' );
		$this->assertStringContainsString( 'Outpost sends nothing to Bridgy', $readme );
		$this->assertStringContainsString(
			'Threads ([Terms](https://help.instagram.com/769983657850450), [Privacy](https://help.instagram.com/515230437301944))',
			$readme,
			'Threads links its own terms and its supplemental privacy policy.'
		);
		$this->assertFileExists( $root . '/CHANGELOG.md' );
		$this->assertMatchesRegularExpression( '/^CHANGELOG\.md$/m', (string) file_get_contents( $root . '/.distignore' ), 'CHANGELOG.md is not packaged.' );
		$this->assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)\s*$/m', $readme, $tag ) );
		$this->assertSame( '1.1.4', $tag[1], 'No version other than 1.1.4.' );
	}

	/**
	 * T10-S4-03 (L6-10): the iOS Shortcut installer link ships, and the
	 * developer README beside it does not. Checked against both package paths: the .distignore rules
	 * (tracked files filtered through rsync --exclude-from, as the site deploy
	 * does) and package.json's `files` list (npm's packlist, as the
	 * WordPress.org zip does).
	 */
	public function test_the_shortcut_installer_ships_without_its_developer_readme(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.git' ) && ! is_file( $root . '/.git' ) ) {
			$this->markTestSkipped( 'Needs a git checkout to list tracked files.' );
		}
		$files = self::packaged_files( $root );

		$this->assertContains( 'assets/ios-shortcut-base-link.txt', $files, 'The installer link the settings page reads ships.' );
		$this->assertNotContains( 'assets/ios-shortcut-base-link.README.md', $files, 'The developer README does not ship.' );

		// The WordPress.org zip is built by bin/package-wporg.mjs from
		// package.json's `files` list (npm's packlist), not from .distignore.
		exec( 'cd ' . escapeshellarg( $root ) . ' && npm pack --dry-run --json --ignore-scripts 2>/dev/null', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		$pack = json_decode( implode( "\n", $out ), true );
		if ( 0 !== $code || ! is_array( $pack ) || ! isset( $pack[0]['files'] ) ) {
			$this->markTestIncomplete( 'npm unavailable; the release zip list was not checked.' );
		}
		$zip = array_column( $pack[0]['files'], 'path' );
		$this->assertContains( 'assets/ios-shortcut-base-link.txt', $zip, 'The release zip carries the installer link.' );
		$this->assertNotContains( 'assets/ios-shortcut-base-link.README.md', $zip, 'The release zip leaves out the developer README.' );
	}

	/**
	 * T10-S4-08: every build/ file the WordPress.org zip carries is tracked at
	 * the source revision, so the zip doesn't depend on whatever a local
	 * build left in an ignored path. The zip list is npm's packlist, the one
	 * bin/package-wporg.mjs packs.
	 */
	public function test_every_packaged_build_file_is_tracked(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.git' ) && ! is_file( $root . '/.git' ) ) {
			$this->markTestSkipped( 'Needs a git checkout to list tracked files.' );
		}
		exec( 'cd ' . escapeshellarg( $root ) . ' && npm pack --dry-run --json --ignore-scripts 2>/dev/null', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		$pack = json_decode( implode( "\n", $out ), true );
		if ( 0 !== $code || ! is_array( $pack ) || ! isset( $pack[0]['files'] ) ) {
			$this->markTestIncomplete( 'npm unavailable; the release zip list was not checked.' );
		}
		exec( 'cd ' . escapeshellarg( $root ) . ' && git ls-files build', $tracked ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec

		$packaged_build = array_values( array_filter( array_column( $pack[0]['files'], 'path' ), static fn( $p ) => 0 === strpos( (string) $p, 'build/' ) ) );
		$this->assertNotEmpty( $packaged_build, 'The zip carries build files.' );
		$this->assertContains( 'build/index-rtl.css', $packaged_build, 'The RTL sidebar stylesheet ships.' );
		$this->assertSame( array(), array_values( array_diff( $packaged_build, $tracked ) ), 'Every packaged build file is tracked.' );
	}

	/**
	 * T11 F-53: the site deploy (tracked files through rsync --exclude-from=.distignore)
	 * ships the same files as the WordPress.org zip (npm's packlist from
	 * package.json `files`, minus the package.json and README.md that npm
	 * always adds and bin/package-wporg.mjs removes).
	 */
	public function test_the_distignore_set_matches_the_release_zip_set(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.git' ) && ! is_file( $root . '/.git' ) ) {
			$this->markTestSkipped( 'Needs a git checkout to list tracked files.' );
		}
		exec( 'cd ' . escapeshellarg( $root ) . ' && npm pack --dry-run --json --ignore-scripts 2>/dev/null', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		$pack = json_decode( implode( "\n", $out ), true );
		if ( 0 !== $code || ! is_array( $pack ) || ! isset( $pack[0]['files'] ) ) {
			$this->markTestIncomplete( 'npm unavailable; the release zip list was not checked.' );
		}
		$zip = array_values( array_diff( array_column( $pack[0]['files'], 'path' ), array( 'package.json', 'README.md' ) ) );
		$rsync = self::packaged_files( $root );
		sort( $zip );
		sort( $rsync );

		$this->assertContains( 'outpost.php', $rsync, 'The rsync set is the plugin.' );
		$this->assertSame( array(), array_values( array_diff( $rsync, $zip ) ), 'The deploy ships nothing the zip leaves out.' );
		$this->assertSame( array(), array_values( array_diff( $zip, $rsync ) ), 'The deploy ships everything the zip carries.' );
	}

	/**
	 * Tracked files left after the .distignore rules, via rsync's own matcher.
	 *
	 * @return array<int, string>
	 */
	private static function packaged_files( string $root ): array {
		$tmp = sys_get_temp_dir() . '/outpost-pkg-' . uniqid();
		mkdir( $tmp );
		// Copy the tracked files first, then filter the copy: rsync's
		// --files-from ignores exclude rules on macOS (openrsync).
		$cmd = 'cd ' . escapeshellarg( $root ) . ' && mkdir ' . escapeshellarg( $tmp . '/src' ) . ' ' . escapeshellarg( $tmp . '/pkg' )
			. ' && git ls-files -z | tar --null -T - -cf - | tar -xf - -C ' . escapeshellarg( $tmp . '/src' )
			. ' && rsync -a --exclude-from=.distignore ' . escapeshellarg( $tmp . '/src/' ) . ' ' . escapeshellarg( $tmp . '/pkg/' ) . ' 2>&1';
		exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		if ( 0 !== $code ) {
			self::markTestSkipped( 'rsync or git unavailable: ' . implode( ' ', $out ) );
		}
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $tmp . '/pkg', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$files[] = substr( (string) $file, strlen( $tmp . '/pkg' ) + 1 );
		}
		exec( 'rm -r ' . escapeshellarg( $tmp ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		return $files;
	}

	/**
	 * T10-S4-12 (Phase 4 A-02): no superglobal value is cast with (string)
	 * before sanitizing. On PHP 8 an array-shaped field cast that way raises
	 * "Array to string conversion" and becomes the text 'Array'; core's
	 * sanitize_key() and sanitize_text_field() already return '' for arrays.
	 * None remain (T10-S4-28 removed the last three).
	 */
	public function test_no_superglobal_is_string_cast_before_sanitizing(): void {
		$root    = dirname( __DIR__, 2 );
		// T10-S4-28 removed the last three, in the encryption-key dismissal and
		// the OAuth status notice.
		$allowed = array();
		$found   = array();
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$rel   = substr( (string) $file, strlen( $root ) + 1 );
			$count = preg_match_all( '/\(string\)\s*\$_(POST|GET|REQUEST|COOKIE)\[/', (string) file_get_contents( (string) $file ) );
			if ( $count > 0 ) {
				$found[ $rel ] = $count;
			}
		}
		ksort( $found );
		ksort( $allowed );
		$this->assertSame( $allowed, $found, 'No superglobal is cast with (string) before sanitizing.' );
	}

	public function test_input_legibility_sources(): void {
		$root       = dirname( __DIR__, 2 );
		$controller = (string) file_get_contents( $root . '/includes/sources/class-share-target-controller.php' );
		$this->assertStringNotContainsString( 'wp_kses(', $controller, 'Share intake reads fields; it does not sanitize them with wp_kses().' );

		$detector = (string) file_get_contents( $root . '/includes/sources/class-source-detector.php' );
		$this->assertSame( 1, preg_match( '/function sanitize_shared_url\(.*?\n\t}\n/s', $detector, $m ) );
		$this->assertStringNotContainsString( 'wp_kses', $m[0], 'The URL path never goes through wp_kses().' );

		foreach ( array(
			'includes/settings/class-outpost-settings-page.php',
			'includes/class-pending-syndication-notice.php',
			'includes/admin/class-appearance-settings-page.php',
		) as $rel ) {
			$source = (string) file_get_contents( $root . '/' . $rel );
			$this->assertSame( 0, preg_match( '/\$_GET\[/', $source ), "$rel reads the query through Outpost_Request_Headers." );
		}
	}

	public function test_logging_goes_through_the_debug_gate_with_bounded_fields(): void {
		$root      = dirname( __DIR__, 2 );
		$files     = array_merge( array( $root . '/outpost.php', $root . '/uninstall.php' ), $this->php_files( $root . '/includes' ) );
		$offenders = array();
		$calls     = 0;
		foreach ( $files as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$rel    = substr( $path, strlen( $root ) + 1 );
			$source = (string) file_get_contents( $path );
			if ( 'includes/class-outpost-debug-log.php' !== $rel ) {
				foreach ( array( 'error_log(', 'print_r(', 'var_export(', 'var_dump(', 'debug_print_backtrace(' ) as $raw ) {
					if ( false !== strpos( $source, $raw ) ) {
						$offenders[] = "$rel: $raw outside Outpost_Debug_Log";
					}
				}
			}
			if ( preg_match_all( '/Outpost_Debug_Log::write\((.*?)\);/s', $source, $m ) ) {
				foreach ( $m[1] as $args ) {
					++$calls;
					// error_code() is the approved way to name a WP_Error; drop it,
					// then flag any accessor or variable that could carry a secret.
					$checked = (string) preg_replace( '/Outpost_Debug_Log::error_code\(\s*\$\w+(?:\[[^\]]*\])*\s*\)/', '', $args );
					if ( preg_match( '/get_error_message|get_error_data|get_headers|\$\w*(?:body|response|token|secret|password|header|cookie|nonce|creds|credential)\w*/i', $checked ) ) {
						$offenders[] = "$rel: unbounded log argument: " . preg_replace( '/\s+/', ' ', trim( $args ) );
					}
				}
			}
		}
		$this->assertSame( array(), $offenders );
		$this->assertGreaterThan( 0, $calls, 'The inventory must find the remaining diagnostics.' );
	}

	public function test_no_test_provider_or_mock_http_interception_ships(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertFileDoesNotExist( $root . '/includes/sources/class-outpost-fetch-recent-test-provider.php' );
		$this->assertFileDoesNotExist( $root . '/includes/class-outpost-mock-server-filter.php' );

		$offenders = array();
		$files     = array_merge( array( $root . '/outpost.php', $root . '/uninstall.php' ), $this->php_files( $root . '/includes' ) );
		foreach ( $files as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$source = (string) file_get_contents( $path );
			foreach ( array( 'Fetch_Recent_Test_Provider', 'Mock_Server_Filter', 'OUTPOST_TEST_MOCK_SERVER_URL', "'Test (sample data)'" ) as $needle ) {
				if ( false !== strpos( $source, $needle ) ) {
					$offenders[] = substr( $path, strlen( $root ) + 1 ) . ': ' . $needle;
				}
			}
		}
		$this->assertSame( array(), $offenders );
	}

	/**
	 * Shipped JavaScript names no source map (T10-S5-04).
	 *
	 * The package leaves `.map` files out, so a `sourceMappingURL` comment
	 * points browsers at a file that isn't there. Builds keep their maps
	 * for debugging as hidden maps.
	 */
	public function test_shipped_javascript_names_no_source_map(): void {
		$root      = dirname( __DIR__, 2 );
		$offenders = array();
		$seen      = 0;
		foreach ( array( $root . '/build', $root . '/assets' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( $file instanceof \SplFileInfo && 'js' === $file->getExtension() ) {
					++$seen;
					if ( false !== strpos( (string) file_get_contents( $file->getPathname() ), 'sourceMappingURL' ) ) {
						$offenders[] = substr( $file->getPathname(), strlen( $root ) + 1 );
					}
				}
			}
		}
		$this->assertGreaterThan( 0, $seen, 'Control: the scan found shipped JavaScript.' );
		$this->assertSame( array(), $offenders );
	}

	/**
	 * The translation catalog carries nothing from the removed Test provider (T10-S5-03).
	 *
	 * A stale POT kept the provider's source path and its "Test (sample data)"
	 * string after the class was removed.
	 */
	public function test_the_translation_catalog_has_no_removed_fixture_strings(): void {
		$root = dirname( __DIR__, 2 );
		$pots = glob( $root . '/languages/*.pot' );
		$this->assertNotEmpty( $pots, 'The plugin ships a POT file.' );
		$offenders = array();
		foreach ( (array) $pots as $pot ) {
			$catalog = (string) file_get_contents( $pot );
			foreach ( array( 'class-outpost-fetch-recent-test-provider.php', 'class-outpost-mock-server-filter.php', 'Test (sample data)', 'class-ios-shortcut-token' ) as $needle ) {
				if ( false !== strpos( $catalog, $needle ) ) {
					$offenders[] = basename( $pot ) . ': ' . $needle;
				}
			}
		}
		$this->assertSame( array(), $offenders );
	}

	/**
	 * The legacy Shortcut token sign-in and the old /post/shortcut controller never ship (T10-S5-01).
	 *
	 * The Shortcut signs in with a scoped core application password. The old
	 * classes authenticated a plugin-defined token; only the meta key strings
	 * stay, because upgrade and uninstall purge them.
	 */
	public function test_no_legacy_shortcut_token_auth_ships(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'includes/auth/class-ios-shortcut-token.php', 'includes/auth/class-ios-shortcut-token-authenticator.php', 'includes/sources/class-shortcut-controller.php' ) as $gone ) {
			$this->assertFileDoesNotExist( $root . '/' . $gone );
		}

		$offenders = array();
		$files     = array_merge( array( $root . '/outpost.php', $root . '/uninstall.php' ), $this->php_files( $root . '/includes' ) );
		foreach ( $files as $path ) {
			// Code only: a comment may record that a class was removed.
			$source = '';
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$source .= is_array( $token ) ? $token[1] : $token;
			}
			foreach ( array( 'Outpost_IOS_Shortcut_Token', 'Outpost_Shortcut_Controller', "'determine_current_user'" ) as $needle ) {
				if ( false !== strpos( $source, $needle ) ) {
					$offenders[] = substr( $path, strlen( $root ) + 1 ) . ': ' . $needle;
				}
			}
		}
		$this->assertSame( array(), $offenders );
	}

	/** @return string[] */
	private function php_files( string $dir ): array {
		$out = array();
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$out[] = $file->getPathname();
			}
		}
		return $out;
	}

	public function test_scan_covers_the_plugin_source(): void {
		$files = array_keys( self::shipped_tokens() );
		$this->assertContains( 'includes/trait-bearer-auth.php', $files );
		$this->assertContains( 'includes/class-preview-endpoint.php', $files );
		$this->assertGreaterThan( 50, count( $files ) );
	}

	public function test_plugin_never_switches_the_current_user(): void {
		$calls = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( is_array( $token ) && T_STRING === $token[0] && 'wp_set_current_user' === strtolower( $token[1] ) && '(' === self::text( $tokens[ $i + 1 ] ?? '' ) ) {
					$calls[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertSame( array(), $calls, 'wp_set_current_user() must not be called; WordPress resolves the user through determine_current_user.' );
	}

	/**
	 * 2026-09-14 review, "Creating / login users": the plugin must not run its
	 * own login. No hook on the user-resolution or authentication filters, and
	 * none of core's login/user-creation functions. (The iOS Shortcut uses a
	 * core application password; its route limit hooks
	 * wp_authenticate_application_password_errors, which only refuses.)
	 */
	public function test_plugin_never_resolves_or_logs_in_users_itself(): void {
		$forbidden_hooks = array( 'determine_current_user', 'authenticate', 'rest_authentication_errors', 'wp_authenticate_user' );
		$forbidden_calls = array( 'wp_set_auth_cookie', 'wp_signon', 'wp_create_user', 'wp_insert_user' );
		$found           = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) || T_STRING !== $token[0] || '(' !== self::text( $tokens[ $i + 1 ] ?? '' ) ) {
					continue;
				}
				$name = strtolower( $token[1] );
				if ( in_array( $name, $forbidden_calls, true ) ) {
					$found[] = $file . ':' . $token[2] . ' ' . $name . '()';
				}
				if ( in_array( $name, array( 'add_filter', 'add_action' ), true ) ) {
					$hook = trim( self::text( $tokens[ $i + 2 ] ?? '' ), "'\"" );
					if ( in_array( $hook, $forbidden_hooks, true ) ) {
						$found[] = $file . ':' . $token[2] . ' ' . $name . '( ' . $hook . ' )';
					}
				}
			}
		}
		$this->assertSame( array(), $found, 'Login belongs to WordPress core; the Plugins Team rejects plugin-defined login paths.' );
	}

	/**
	 * T1 and T9: json_decode() of a request body read raw from php://input.
	 * REST routes get their body from WP_REST_Request instead.
	 */
	public function test_no_raw_request_body_reads(): void {
		$found = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && str_contains( $token[1], 'php://input' ) ) {
					$found[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertSame( array(), $found );
	}

	/**
	 * Plugin Check runs its own ruleset and ignores phpcs.xml.dist exclusions,
	 * so every direct curl_*() call needs an inline phpcs:ignore that names
	 * the sniff and says why.
	 */
	public function test_every_curl_call_carries_an_inline_justification(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array_keys( self::shipped_tokens() ) as $file ) {
			foreach ( (array) file( $root . '/' . $file ) as $n => $line ) {
				if ( preg_match( '/\bcurl_[a-z_]+\s*\(/', (string) $line ) && ! preg_match( '/phpcs:ignore WordPress\.WP\.AlternativeFunctions\.curl_[a-z_]+ -- \S/', (string) $line ) ) {
					$found[] = $file . ':' . ( $n + 1 );
				}
			}
		}
		$this->assertSame( array(), $found );
	}

	public function test_no_json_unescaped_flags(): void {
		$uses = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $token ) {
				if ( is_array( $token ) && T_STRING === $token[0] && str_starts_with( $token[1], 'JSON_UNESCAPED_' ) ) {
					$uses[] = $file . ':' . $token[2] . ' ' . $token[1];
				}
			}
		}
		$this->assertSame( array(), $uses );
	}

	public function test_every_echoed_wp_json_encode_hex_escapes_markup(): void {
		$found  = 0;
		$failed = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) || T_ECHO !== $token[0] || 'wp_json_encode' !== self::text( $tokens[ $i + 1 ] ?? '' ) ) {
					continue;
				}
				++$found;
				$statement = '';
				for ( $j = $i + 1; isset( $tokens[ $j ] ) && ';' !== self::text( $tokens[ $j ] ); $j++ ) {
					$statement .= self::text( $tokens[ $j ] );
				}
				foreach ( array( 'JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT' ) as $flag ) {
					if ( ! str_contains( $statement, $flag ) ) {
						$failed[] = $file . ':' . $token[2] . ' lacks ' . $flag;
					}
				}
			}
		}
		$this->assertGreaterThan( 0, $found, 'Expected the manifest echo.' );
		$this->assertSame( array(), $failed );
	}

	public function test_superglobals_are_never_passed_whole_to_a_helper(): void {
		$passed = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) || T_VARIABLE !== $token[0] || ! in_array( $token[1], array( '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_COOKIE' ), true ) ) {
					continue;
				}
				$prev = self::text( $tokens[ $i - 1 ] ?? '' );
				$next = self::text( $tokens[ $i + 1 ] ?? '' );
				// `helper( $_POST, 'key' )` or `helper( $_GET )`: a whole
				// superglobal handed off unsanitized. `empty( $_FILES )`
				// style checks are not in the list above.
				if ( in_array( $prev, array( '(', ',' ), true ) && in_array( $next, array( ',', ')' ), true ) ) {
					$passed[] = $file . ':' . $token[2] . ' ' . $token[1];
				}
			}
		}
		$this->assertSame( array(), $passed, 'Read single keys inside wp_unslash() and a sanitizer instead.' );
	}

	/**
	 * T9 (2026-09-14): "Data that is input ... must be sanitized as soon as
	 * possible." Every `wp_unslash( $_GET|$_POST|$_REQUEST[...] )` is the
	 * argument of a sanitizer in the same expression, either called directly
	 * (`sanitize_key( wp_unslash( $_GET['tab'] ) )`) or mapped
	 * (`array_map( 'sanitize_text_field', wp_unslash( $_POST['x'] ) )`). No
	 * helper hands an unsanitized request value back to its caller.
	 */
	public function test_every_request_read_is_sanitized_where_it_is_read(): void {
		$sanitizer = static fn( string $name ): bool => 1 === preg_match( '/^(sanitize_\w+|esc_url_raw|absint|rest_sanitize_boolean|wp_kses\w*)$/', $name );
		$unwrapped = array();
		$reads     = 0;
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) || T_STRING !== $token[0] || 'wp_unslash' !== $token[1] ) {
					continue;
				}
				// The first variable inside the call, past an optional (array) cast.
				$j = $i + 2;
				if ( is_array( $tokens[ $j ] ?? null ) && T_ARRAY_CAST === $tokens[ $j ][0] ) {
					++$j;
				}
				if ( ! in_array( self::text( $tokens[ $j ] ?? '' ), array( '$_GET', '$_POST', '$_REQUEST' ), true ) ) {
					continue;
				}
				++$reads;
				$prev = self::text( $tokens[ $i - 1 ] ?? '' );
				$ok   = false;
				if ( '(' === $prev ) {
					$ok = $sanitizer( self::text( $tokens[ $i - 2 ] ?? '' ) );
				} elseif ( ',' === $prev ) {
					$ok = $sanitizer( trim( self::text( $tokens[ $i - 2 ] ?? '' ), '\'"' ) )
						&& 'array_map' === self::text( $tokens[ $i - 4 ] ?? '' );
				}
				if ( ! $ok ) {
					$unwrapped[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertGreaterThan( 10, $reads, 'The scan must see the plugin\'s request reads.' );
		$this->assertSame( array(), $unwrapped, 'Sanitize each request value in the expression that reads it.' );
	}

	/**
	 * P-2 (2026-11-14): Plugin Check 2.2.0 reports Outpost's own share-field
	 * sanitizers as InputNotSanitized warnings (evidence log 26). No block
	 * `phpcs:disable` may cover that sniff: it would also silence a read
	 * added inside the block later. Each suppression is a per-line
	 * `phpcs:ignore` that names the sanitize_shared_*() call on its own line.
	 */
	public function test_input_not_sanitized_is_never_block_disabled(): void {
		$disabled = array();
		$unnamed  = array();
		$ignores  = 0;
		$root = dirname( __DIR__, 2 );
		// shipped_tokens() drops comments, so read the same files with them.
		foreach ( array_keys( self::shipped_tokens() ) as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $root . '/' . $file ) );
			foreach ( $tokens as $token ) {
				if ( ! is_array( $token ) || T_COMMENT !== $token[0] || 1 !== preg_match( '/phpcs:\w+[^\n]*InputNotSanitized/', $token[1] ) ) {
					continue;
				}
				if ( false !== strpos( $token[1], 'phpcs:disable' ) ) {
					$disabled[] = $file . ':' . $token[2];
					continue;
				}
				++$ignores;
				// The code this ignore covers: every token on the comment's own line.
				$line = '';
				foreach ( $tokens as $other ) {
					if ( is_array( $other ) && $other[2] === $token[2] && T_COMMENT !== $other[0] ) {
						$line .= $other[1];
					}
				}
				$named = preg_match( '/(sanitize_shared_[a-z_]+)\(\)/', $token[1], $m ) ? $m[1] : '';
				if ( '' === $named || false === strpos( $line, '::' . $named ) ) {
					$unnamed[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertSame( array(), $disabled, 'Suppress InputNotSanitized per line, never for a block.' );
		$this->assertSame( array(), $unnamed, 'Each InputNotSanitized ignore sits on a sanitize_shared_*() read and names it.' );
		$this->assertSame( 6, $ignores, 'The six share-field reads (title, text, url; POST and GET) carry one ignore each.' );
	}

	/**
	 * T11 F-50: shipped PHP escapes at output, so no phpcs comment may
	 * suppress an EscapeOutput sniff (reviewers grep for these).
	 */
	public function test_no_escape_output_sniff_is_suppressed(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array_keys( self::shipped_tokens() );
		foreach ( glob( $root . '/admin/*.php' ) ?: array() as $path ) {
			$files[] = substr( $path, strlen( $root ) + 1 );
		}
		$found = array();
		// shipped_tokens() drops comments, so read the files with them.
		foreach ( $files as $file ) {
			foreach ( token_get_all( (string) file_get_contents( $root . '/' . $file ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) && 1 === preg_match( '/phpcs:\w+[^\n]*EscapeOutput/', $token[1] ) ) {
					$found[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertContains( 'includes/class-syndication-admin-column.php', $files, 'The scan covers the badge renderer.' );
		$this->assertSame( array(), $found, 'Escape at output instead of suppressing EscapeOutput.' );
	}

	/**
	 * T10 (2026-11-13): share intake (share-target route and iOS Shortcut)
	 * keeps no server-side state. The removed prefill transient had no
	 * reader, so nothing may write `outpost_prefill_*` or carry its helpers.
	 */
	public function test_share_intake_keeps_no_prefill_state(): void {
		$found = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $token ) {
				if ( ! is_array( $token ) ) {
					continue;
				}
				$literal = T_CONSTANT_ENCAPSED_STRING === $token[0] && preg_match( '/outpost_prefill_|cached_for/', $token[1] );
				$symbol  = T_STRING === $token[0] && in_array( $token[1], array( 'enqueue_preview_transient', 'prefill_token', 'PREFILL_TRANSIENT_TTL' ), true );
				if ( $literal || $symbol ) {
					$found[] = $file . ':' . $token[2] . ' ' . $token[1];
				}
			}
		}
		$this->assertSame( array(), $found );
	}

	/**
	 * T10 (2026-11-13): "make sure the nonce logic is correct ... fail early
	 * if the nonce is missing." No nonce check may share its statement with
	 * an `&&`: an AND-gated nonce check is skipped whenever the other operand
	 * short-circuits. Every check stands alone (or uses the reviewer's own
	 * `! isset() || ! wp_verify_nonce()` early-fail form) and fails before the
	 * protected work.
	 *
	 * F-42 (2026-11-14) widened this. Outpost's REST callbacks check the
	 * nonce inside helpers, so a call to one of those helpers counts the same
	 * as `wp_verify_nonce()`. And a check's result may not be stored in a
	 * variable: `$has_scope = self::bearer_has_scope(…)` followed by
	 * `$allow = $can_edit && $has_scope` and a permission filter let a site
	 * filter override a failed nonce. Each check returns its refusal where
	 * it runs. The behavioral side lives in BearerAuthCookieNonceTest and the
	 * CookieNonceFailClosedTest and PermissionFilterNonceTest integration tests.
	 */
	public function test_no_nonce_check_is_and_gated(): void {
		$checks   = array( 'wp_verify_nonce', 'bearer_has_scope', 'is_first_party_cookie_request', 'can_read_outpost' );
		$found    = array();
		$verified = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			$count = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! in_array( $tokens[ $i ][1], $checks, true ) ) {
					continue;
				}
				// Skip the helper definitions and callable references such as
				// `array( self::class, 'can_read_outpost' )`.
				$prev = $i - 1;
				while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_WHITESPACE === $tokens[ $prev ][0] ) {
					--$prev;
				}
				if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_FUNCTION === $tokens[ $prev ][0] ) {
					continue;
				}
				$verified[ $tokens[ $i ][1] ] = true;
				$where                        = $file . ':' . $tokens[ $i ][2] . ' ' . $tokens[ $i ][1];
				// Walk out to the statement boundaries on both sides.
				for ( $a = $i - 1; $a >= 0 && ! in_array( self::text( $tokens[ $a ] ), array( ';', '{', '}' ), true ); $a-- ) {
					if ( is_array( $tokens[ $a ] ) && T_BOOLEAN_AND === $tokens[ $a ][0] ) {
						$found[] = $where . ' (&&)';
					}
					if ( '=' === self::text( $tokens[ $a ] ) ) {
						$found[] = $where . ' (stored in a variable)';
					}
				}
				for ( $b = $i + 1; $b < $count && ! in_array( self::text( $tokens[ $b ] ), array( ';', '{', '}' ), true ); $b++ ) {
					if ( is_array( $tokens[ $b ] ) && T_BOOLEAN_AND === $tokens[ $b ][0] ) {
						$found[] = $where . ' (&&)';
					}
				}
			}
		}
		foreach ( $checks as $check ) {
			$this->assertArrayHasKey( $check, $verified, "The scan must see the plugin's {$check}() calls." );
		}
		$this->assertSame( array(), array_values( array_unique( $found ) ) );
	}

	/**
	 * T11 F-47: the eight `outpost_*_permission` filters can only refuse.
	 * Each apply_filters() call starts from `true` and comes after a
	 * current_user_can() check in the same function, so a filter can never
	 * admit a request the credential and capability checks refused.
	 */
	public function test_permission_filters_can_only_refuse(): void {
		$calls = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			$last_function = -1;
			$last_cap      = -1;
			foreach ( $tokens as $i => $token ) {
				if ( is_array( $token ) && T_FUNCTION === $token[0] ) {
					$last_function = $i;
				}
				if ( is_array( $token ) && T_STRING === $token[0] && 'current_user_can' === $token[1] ) {
					$last_cap = $i;
				}
				if ( ! is_array( $token ) || T_STRING !== $token[0] || 'apply_filters' !== $token[1] ) {
					continue;
				}
				$hook = self::text( $tokens[ $i + 2 ] ?? '' );
				if ( 1 !== preg_match( "/^'outpost_\\w+_permission'$/", $hook ) ) {
					continue;
				}
				$where   = $file . ':' . $token[2] . ' ' . $hook;
				$calls[] = $where;
				$this->assertSame( ',', self::text( $tokens[ $i + 3 ] ?? '' ), $where );
				$this->assertSame( 'true', strtolower( self::text( $tokens[ $i + 4 ] ?? '' ) ), $where . ' starts from true, so a filter can only refuse.' );
				$this->assertGreaterThan( $last_function, $last_cap, $where . ' runs after current_user_can() in the same function.' );
			}
		}
		$this->assertCount( 8, $calls, implode( "\n", $calls ) );
	}

	/**
	 * T11 F-51: the default Nominatim User-Agent names the plugin, never the
	 * site, so the geocode endpoint reads no site address.
	 */
	public function test_geocode_requests_never_name_the_site(): void {
		$file   = 'includes/class-geocode-endpoint.php';
		$tokens = self::shipped_tokens()[ $file ];
		$found  = array();
		foreach ( $tokens as $token ) {
			if ( is_array( $token ) && T_STRING === $token[0] && in_array( strtolower( $token[1] ), array( 'home_url', 'site_url', 'get_home_url', 'get_site_url', 'network_home_url', 'network_site_url', 'get_bloginfo', 'get_option' ), true ) ) {
				$found[] = $token[1] . ':' . $token[2];
			}
		}
		$this->assertSame( array(), $found, $file . ' must not read the site address.' );
		$this->assertStringContainsString( "'Outpost/%s WordPress plugin (+https://wordpress.org/plugins/outpost-mobile-publishing/)'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file ) );
	}

	/**
	 * T11 F-52: the POT covers the block-editor sidebar bundle. make-pot.sh
	 * leaves out only build/pwa, and every __() string in build/index.js is
	 * a msgid in the committed POT.
	 */
	public function test_the_pot_covers_the_sidebar_bundle(): void {
		$root   = dirname( __DIR__, 2 );
		$script = (string) file_get_contents( $root . '/bin/make-pot.sh' );
		$this->assertSame( 1, preg_match( '/--exclude=([^\s"]+)/', $script, $m ), 'make-pot.sh passes --exclude.' );
		$excluded = explode( ',', $m[1] );
		$this->assertContains( 'build/pwa', $excluded );
		$this->assertNotContains( 'build', $excluded, 'build/index.js must be scanned.' );

		$msgids  = array();
		$current = null;
		foreach ( file( $root . '/languages/outpost-mobile-publishing.pot', FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
			if ( 1 === preg_match( '/^msgid "(.*)"$/', $line, $mm ) ) {
				$current = $mm[1];
				continue;
			}
			if ( null !== $current && 1 === preg_match( '/^"(.*)"$/', $line, $mm ) ) {
				$current .= $mm[1];
				continue;
			}
			if ( null !== $current ) {
				$msgids[ stripcslashes( $current ) ] = true;
				$current                             = null;
			}
		}

		$bundle = (string) file_get_contents( $root . '/build/index.js' );
		preg_match_all( '/\.__\)\("((?:[^"\\\\]|\\\\.)*)","outpost-mobile-publishing"\)/', $bundle, $strings );
		$this->assertGreaterThanOrEqual( 15, count( $strings[1] ), 'The scan sees the sidebar strings.' );
		$missing = array();
		foreach ( $strings[1] as $raw ) {
			$string = (string) json_decode( '"' . $raw . '"' );
			if ( ! isset( $msgids[ $string ] ) ) {
				$missing[] = $string;
			}
		}
		$this->assertSame( array(), $missing, 'Regenerate the POT with bin/make-pot.sh.' );
	}

	/**
	 * T11 Phase 4 (P4A-04, P4B-04): a handler's nonce and capability checks
	 * sit in the handler, where a top-down read finds them, not in a helper
	 * behind a block-wide `phpcs:disable` of NonceVerification. Only the
	 * share-target controller keeps one: share sheets can't send a nonce and
	 * it does no protected work (T10 P-1).
	 */
	public function test_nonce_verification_is_never_block_disabled_outside_share_intake(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array_keys( self::shipped_tokens() ) as $file ) {
			foreach ( token_get_all( (string) file_get_contents( $root . '/' . $file ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) && 1 === preg_match( '/phpcs:disable[^\n]*NonceVerification/', $token[1] ) ) {
					$found[] = $file;
				}
			}
		}
		$this->assertSame( array( 'includes/sources/class-share-target-controller.php' ), array_values( array_unique( $found ) ) );
	}

	/**
	 * T11 Phase 5 (Plugin Check 2.2.0): every define() names its constant
	 * with a string literal. A variable name hides which constants the
	 * plugin defines and draws PrefixAllGlobals.VariableConstantNameFound.
	 */
	public function test_every_define_names_a_literal_constant(): void {
		$found = array();
		foreach ( self::shipped_tokens() as $file => $tokens ) {
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) || T_STRING !== $token[0] || 'define' !== strtolower( $token[1] ) ) {
					continue;
				}
				$prev = $tokens[ $i - 1 ] ?? null;
				if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
					continue;
				}
				if ( '(' !== self::text( $tokens[ $i + 1 ] ?? '' ) ) {
					continue;
				}
				$arg = $tokens[ $i + 2 ] ?? null;
				if ( ! is_array( $arg ) || T_CONSTANT_ENCAPSED_STRING !== $arg[0] ) {
					$found[] = $file . ':' . $token[2];
				}
			}
		}
		$this->assertSame( array(), $found );
	}
}
