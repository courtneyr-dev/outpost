<?php
/**
 * PWA shell renderer.
 *
 * Two main rendering branches plus two artefact endpoints.
 *
 *  - render(): when {@see outpost_is_ready()} is true, emits the composer
 *    shell HTML; when false, emits the install-prompt page that names
 *    {@see Outpost_Companion_Detector::first_unsatisfied()} as the blocker
 *    and links to install/activate it.
 *
 *  - render_manifest(): emits a PWA manifest JSON with scope `/post/`.
 *
 *  - render_service_worker(): emits a JS service-worker stub. Scope is
 *    `/post/` only (CLAUDE.md Standards §128) — it never tries to control
 *    the whole site.
 *
 * The composer body itself (modes, syndication chips, voice slot) lands in
 * Phase C. This class only owns the HTML envelope and the install-prompt.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_PWA_Shell {

	/**
	 * Render either the composer shell or the install-prompt page.
	 */
	public static function render(): void {
		if ( outpost_is_ready() ) {
			self::render_shell();
			return;
		}

		self::render_install_prompt();
	}

	/**
	 * Composer shell HTML.
	 *
	 * Body is intentionally empty in A2 — Phase C lands the modes and tabs.
	 * The structural envelope, viewport meta, manifest link, and service-worker
	 * registration script ship now so staging can verify the wiring before
	 * the composer code lands.
	 */
	public static function render_shell(): void {
		self::send_html_header();
		$entry_url = Outpost_PWA_Assets::entry_url();
		$css_urls  = Outpost_PWA_Assets::entry_css_urls();
		// The shell IS the whole HTML document, not an enrichment of WP's page
		// template — template_redirect priority 1 + self::halt() means wp_head
		// and wp_footer never run. Assets still go through the enqueue API;
		// they're printed below with WP_Styles/WP_Scripts::do_items() against
		// an explicit handle list. do_items() with handles prints only those
		// items, unlike wp_print_styles(), which would drag the theme's and
		// every other plugin's queue into a document whose entire contract is
		// that nothing else paints it.
		list( $style_handles, $script_handles ) = self::register_shell_assets( $entry_url, $css_urls );
		?><!doctype html>
<!-- noptimize-page -->
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<title>Outpost</title>
		<?php if ( self::installable() ) : ?>
	<link rel="manifest" href="/post/manifest.json">
		<?php endif; ?>
	<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon.svg' ); ?>">
	<link rel="apple-touch-icon" href="<?php echo esc_url( OUTPOST_PLUGIN_URL . 'assets/icons/apple-touch-icon.png' ); ?>">
		<?php if ( null !== $entry_url ) : ?>
	<link rel="modulepreload" href="<?php echo esc_url( $entry_url ); ?>">
		<?php endif; ?>
	<meta name="theme-color" media="(prefers-color-scheme: light)" content="#fbfaf5">
	<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#1e1838">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-title" content="Outpost">
	<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
		<?php wp_styles()->do_items( $style_handles ); ?>
		<?php self::print_theme_font_faces(); ?>
</head>
<body class="outpost-composer-shell <?php echo esc_attr( self::mode_class() . ' ' . self::source_class() ); ?>">
		<?php wp_scripts()->do_items( array( 'outpost-appearance-boot' ) ); ?>
	<main id="outpost-root" data-outpost-route="composer" data-outpost-version="<?php echo esc_attr( OUTPOST_VERSION ); ?>"></main>
		<?php
		wp_scripts()->do_items( $script_handles );
		?>
		<?php
		// SW registration moved into the bundled JS (pwa/src/index.tsx). The
		// inline script approach used a per-request CSP nonce that breaks under
		// edge caching — Cloudflare caches the HTML body but CSP regenerates
		// per request, so the cached nonce diverges from the per-request CSP.
		?>
</body>
</html>
		<?php
		self::halt();
	}

	/**
	 * Register the shell's styles and the app bundle, and return the handles
	 * to print.
	 *
	 * Registration (not enqueueing) is deliberate: nothing here goes through
	 * wp_head, so the global queue is irrelevant. do_items() prints a
	 * registered item whether or not it's in the queue, which keeps the
	 * shell's asset list explicit while still giving other code the normal
	 * wp_styles()/wp_scripts() handles to filter or deregister.
	 *
	 * @param string|null           $entry_url Module entry URL, or null when unbuilt.
	 * @param array<int|string, string> $css_urls  Bundle stylesheet URLs.
	 * @return array{0: string[], 1: string[]} Style handles, script handles.
	 */
	private static function register_shell_assets( ?string $entry_url, array $css_urls ): array {
		$style_handles = array( 'outpost-shell-critical', 'outpost-tokens' );

		wp_register_style( 'outpost-shell-critical', false, array(), OUTPOST_VERSION );
		wp_add_inline_style( 'outpost-shell-critical', self::critical_css() );

		// Applies the last-known appearance (mode, style source, cached
		// token CSS) from this device before the composer paints. A
		// classic script, printed right after <body> opens, because the
		// CSP allows no inline script and a module script runs too late
		// to prevent a flash of the wrong scheme.
		wp_register_script(
			'outpost-appearance-boot',
			OUTPOST_PLUGIN_URL . 'assets/js/appearance-boot.js',
			array(),
			OUTPOST_VERSION,
			false
		);

		// Server-rendered with a stable filename, so it needs the version query
		// as a cache-bust. The bundle assets below don't — Vite content-hashes
		// their filenames, so `null` keeps ?ver= off URLs that are already
		// unique per build and can be cached forever.
		wp_register_style(
			'outpost-tokens',
			OUTPOST_PLUGIN_URL . 'styles/outpost-tokens.css',
			array(),
			OUTPOST_VERSION
		);

		$user_css = self::user_appearance_css();
		if ( '' !== $user_css ) {
			wp_register_style( 'outpost-appearance-user', false, array( 'outpost-tokens' ), OUTPOST_VERSION );
			wp_add_inline_style( 'outpost-appearance-user', $user_css );
			$style_handles[] = 'outpost-appearance-user';
		}

		foreach ( array_values( $css_urls ) as $index => $css_url ) {
			$handle          = 'outpost-app-' . (string) $index;
			$style_handles[] = $handle;
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Vite content-hashes the filename; a version query would be redundant and re-fetch identical bytes on every release.
			wp_register_style( $handle, $css_url, array(), null );
		}

		$script_handles = array();
		if ( null !== $entry_url ) {
			$script_handles[] = 'outpost-app';
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Vite content-hashes the filename; see the note above.
			wp_register_script( 'outpost-app', $entry_url, array(), null, true );
			add_filter( 'script_loader_tag', array( self::class, 'filter_app_script_tag' ), 10, 2 );
		}

		/**
		 * Filters the stylesheet handles printed in the composer shell.
		 *
		 * The shell prints only these handles (never the theme queue), so a
		 * site integration that wants to paint the composer — for example to
		 * follow the site's stored appearance preference — registers its own
		 * handle and appends it here.
		 *
		 * @since 1.0.15
		 *
		 * @param string[] $style_handles Registered style handles.
		 */
		$style_handles = (array) apply_filters( 'outpost_shell_style_handles', $style_handles );

		/**
		 * Filters the script handles printed at the end of the composer shell.
		 *
		 * @since 1.0.15
		 *
		 * @param string[] $script_handles Registered script handles.
		 */
		$script_handles = (array) apply_filters( 'outpost_shell_script_handles', $script_handles );

		return array( $style_handles, $script_handles );
	}

	/**
	 * Appearance mode class for the shell body.
	 *
	 * The stored per-user mode (day / night / system) becomes the
	 * `outpost-mode-*` class the tokens already key on; until now the class
	 * was computed but never printed. A site integration can map another
	 * preference source onto it.
	 *
	 * @since 1.0.15
	 *
	 * @return string One of outpost-mode-day, outpost-mode-night, outpost-mode-system.
	 */
	private static function mode_class(): string {
		$class = Outpost_Mode_Controller::root_class_for_user( 0 );

		/**
		 * Filters the appearance mode class printed on the composer shell body.
		 *
		 * @since 1.0.15
		 *
		 * @param string $class One of outpost-mode-day, outpost-mode-night, outpost-mode-system.
		 */
		$class = (string) apply_filters( 'outpost_shell_mode_class', $class );

		return in_array( $class, array( 'outpost-mode-day', 'outpost-mode-night', 'outpost-mode-system' ), true ) ? $class : 'outpost-mode-system';
	}

	/**
	 * Style-source class for the shell body: `outpost-source-outpost` or
	 * `outpost-source-site`. For a request WordPress can't tie to a user
	 * (the installed PWA authenticates with a bearer token, which a page
	 * load doesn't carry), this is the new-user default, and the boot
	 * script swaps in the device's last-known choice.
	 *
	 * @since 1.0.24
	 */
	private static function source_class(): string {
		$user_id = (int) get_current_user_id();
		$source  = $user_id > 0 ? Outpost_Style_Source::get_source( $user_id ) : Outpost_Style_Source::SOURCE_OUTPOST;
		return 'outpost-source-' . $source;
	}

	/**
	 * Resolved token CSS for a cookie-identified user whose paint differs
	 * from the token file: Site Theme, or Outpost Default with overrides.
	 * The shell is sent no-store, and this holds colors and font names
	 * only, never a credential.
	 *
	 * @since 1.0.24
	 */
	private static function user_appearance_css(): string {
		$user_id = (int) get_current_user_id();
		if ( $user_id <= 0 ) {
			return '';
		}
		$source    = Outpost_Style_Source::get_source( $user_id );
		$overrides = get_user_meta( $user_id, Outpost_Token_Resolver::OVERRIDE_META_KEY, true );
		if ( Outpost_Style_Source::SOURCE_SITE !== $source && empty( $overrides ) ) {
			return '';
		}
		return Outpost_Token_Resolver::to_scoped_css(
			$source,
			Outpost_Token_Resolver::resolve( $user_id, 'day', $source ),
			Outpost_Token_Resolver::resolve( $user_id, 'night', $source )
		);
	}

	/**
	 * The active theme's `@font-face` rules (theme.json fontFace entries),
	 * so Use Site Theme can render the theme's own fonts. Same-origin font
	 * files satisfy `font-src 'self'`, and a browser downloads a face only
	 * when a rule uses its family, so Outpost Default pays nothing. This
	 * prints font faces only, not the theme's stylesheet queue.
	 *
	 * @since 1.0.24
	 */
	private static function print_theme_font_faces(): void {
		if ( function_exists( 'wp_print_font_faces' ) ) {
			wp_print_font_faces();
		}
	}

	/**
	 * Critical layout CSS.
	 *
	 * Reserves space before the bundled CSS loads so mounting the .outpost-app
	 * class onto #outpost-root doesn't shift layout. Layout primitives only —
	 * no paint — per the Hard Contract. padding-top reserves the iOS status
	 * bar in standalone mode, where black-translucent puts content under it.
	 */
	private static function critical_css(): string {
		return 'body { margin: 0; min-height: 100dvh; min-height: 100vh; padding-top: env(safe-area-inset-top); }'
			. ' #outpost-root { display: block; min-height: 100dvh; min-height: 100vh; }';
	}

	/**
	 * Register the install-prompt page's stylesheet.
	 *
	 * Same standalone-document situation as the composer shell: no wp_head, so
	 * the styles are registered here and printed with do_items() against an
	 * explicit handle rather than echoed as a raw <style> block.
	 */
	private static function register_install_prompt_assets(): void {
		wp_register_style( 'outpost-install-prompt', false, array(), OUTPOST_VERSION );
		wp_add_inline_style( 'outpost-install-prompt', self::install_prompt_css() );
	}

	/** Standalone page styling for the dependency install prompt. */
	private static function install_prompt_css(): string {
		return '
			body.outpost-install-prompt {
				max-width: 36rem;
				margin: 2rem auto;
				padding: 1.5rem;
				font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
				line-height: 1.55;
				color: #023047;
			}
			.outpost-onboarding {
				background: #e6f1f7;
				border: 1px solid #126782;
				border-radius: 0.5rem;
				padding: 1.25rem;
				margin-block-end: 1.5rem;
			}
			.outpost-onboarding h1 {
				margin: 0 0 0.5rem;
				font-size: 1.4rem;
			}
			.outpost-onboarding p {
				margin: 0.5rem 0;
			}
			.outpost-install-prompt__action {
				display: inline-block;
				padding: 0.625rem 1.25rem;
				background: #2a4a39;
				color: #faf6ec;
				border-radius: 0.5rem;
				text-decoration: none;
				font-weight: 600;
			}
			.outpost-install-prompt__skip {
				color: #647baf;
				text-decoration: underline;
				margin-inline-start: 1rem;
			}
		';
	}

	/**
	 * Render the app bundle as an ES module.
	 *
	 * The bundle is Vite output using import syntax, so it has to load as
	 * type="module"; WP_Scripts emits a classic script tag by default.
	 *
	 * @param string $tag    Script tag markup.
	 * @param string $handle Script handle.
	 */
	public static function filter_app_script_tag( string $tag, string $handle ): string {
		if ( 'outpost-app' !== $handle ) {
			return $tag;
		}

		// Mutate the tag WP_Scripts already built rather than composing one, so
		// any attributes core adds survive. The type swap has to drop core's
		// text/javascript first; a tag carrying both types is invalid.
		$tag = str_replace( " type='text/javascript'", '', $tag );
		$tag = str_replace( ' type="text/javascript"', '', $tag );

		return str_replace( '<script ', '<script type="module" ', $tag );
	}

	/**
	 * Install-prompt page rendered when the dependency chain is unsatisfied.
	 *
	 * Consumes {@see Outpost_Companion_Detector::first_unsatisfied()} for the
	 * blocker file and {@see outpost_dependency_presentation()} for the
	 * label/wp.org-slug pair. Same single source of truth as admin notices —
	 * if a future filter renames a blocker on one surface, the other follows.
	 */
	public static function render_install_prompt(): void {
		self::register_install_prompt_assets();
		$blocker = Outpost_Companion_Detector::first_unsatisfied();

		// Possible reasons render_install_prompt() was called with a satisfied
		// chain: host requirements unmet (PHP/WP version too old). Render a
		// generic fallback so the user isn't stuck on a blank page.
		if ( null === $blocker ) {
			self::render_host_unmet_prompt();
			return;
		}

		$presentation = outpost_dependency_presentation( $blocker );
		if ( null === $presentation ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( 'Dependency chain entry has no presentation mapping: ' . $blocker ),
				'0.1.0'
			);
			self::render_host_unmet_prompt();
			return;
		}

		$status     = Outpost_Companion_Detector::status( $blocker );
		$is_install = ( 'absent' === $status );

		if ( $is_install ) {
			$action_url   = wp_nonce_url(
				self_admin_url( 'update.php?action=install-plugin&plugin=' . $presentation['slug'] ),
				'install-plugin_' . $presentation['slug']
			);
			$action_label = sprintf(
				/* translators: %s: plugin name. */
				__( 'Install %s', 'outpost-mobile-publishing' ),
				$presentation['label']
			);
			$message = sprintf(
				/* translators: %s: plugin name. */
				__( 'Outpost needs the %s plugin before it can run. Install it from WordPress.org to continue.', 'outpost-mobile-publishing' ),
				$presentation['label']
			);
		} else {
			$action_url   = wp_nonce_url(
				self_admin_url( 'plugins.php?action=activate&plugin=' . $blocker ),
				'activate-plugin_' . $blocker
			);
			$action_label = sprintf(
				/* translators: %s: plugin name. */
				__( 'Activate %s', 'outpost-mobile-publishing' ),
				$presentation['label']
			);
			$message = sprintf(
				/* translators: %s: plugin name. */
				__( 'Outpost needs the %s plugin to be activated before the composer can run.', 'outpost-mobile-publishing' ),
				$presentation['label']
			);
		}

		self::send_html_header();
		?>
		<!doctype html>
<!-- noptimize-page -->
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<title><?php echo esc_html( __( 'Outpost setup', 'outpost-mobile-publishing' ) ); ?></title>
		<?php wp_styles()->do_items( array( 'outpost-install-prompt' ) ); ?>
</head>
<body class="outpost-install-prompt" data-outpost-blocker="<?php echo esc_attr( $blocker ); ?>">
	<main>
		<section class="outpost-onboarding" aria-labelledby="outpost-onboarding-title">
			<h1 id="outpost-onboarding-title"><?php echo esc_html( __( 'Welcome to Outpost', 'outpost-mobile-publishing' ) ); ?></h1>
			<p>
				<?php
				echo esc_html__(
					'Outpost is a mobile-first composer for posting to your own WordPress site, built on the IndieWeb specs (Micropub, IndieAuth, microformats2). It only writes posts — not Pages or custom post types — and it leaves the visual paint to your active theme.',
					'outpost-mobile-publishing'
				);
				?>
			</p>
			<p>
				<strong><?php echo esc_html__( 'POSSE', 'outpost-mobile-publishing' ); ?></strong>
				<?php
				echo esc_html__(
					' — Publish (on your) Own Site, Syndicate Elsewhere. Your domain stays the canonical source; copies go to Mastodon, Twitter / X, Bluesky, or wherever your audience is.',
					'outpost-mobile-publishing'
				);
				?>
			</p>
		</section>

		<h2><?php echo esc_html( __( 'One more step', 'outpost-mobile-publishing' ) ); ?></h2>
		<p><?php echo esc_html( $message ); ?></p>
		<p>
			<a class="outpost-install-prompt__action" href="<?php echo esc_url( $action_url ); ?>"><?php echo esc_html( $action_label ); ?></a>
		</p>
	</main>
</body>
</html>
		<?php
		self::halt();
	}

	/**
	 * Generic fallback when host requirements (PHP/WP version) aren't met.
	 */
	private static function render_host_unmet_prompt(): void {
		self::send_html_header();
		$message = sprintf(
			/* translators: 1: minimum WP version, 2: minimum PHP version. */
			__( 'Outpost requires WordPress %1$s or newer and PHP %2$s or newer.', 'outpost-mobile-publishing' ),
			OUTPOST_MIN_WP,
			OUTPOST_MIN_PHP
		);
		?>
		<!doctype html>
<!-- noptimize-page -->
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<title><?php echo esc_html( __( 'Outpost setup', 'outpost-mobile-publishing' ) ); ?></title>
		<?php
		// Registered by render_install_prompt(), the only caller. The body
		// carries outpost-install-prompt, so it needs those rules; before this
		// the fallback rendered unstyled.
		wp_styles()->do_items( array( 'outpost-install-prompt' ) );
		?>
</head>
<body class="outpost-install-prompt outpost-install-prompt--host-unmet">
	<main>
		<h1><?php echo esc_html( __( 'Server requirements', 'outpost-mobile-publishing' ) ); ?></h1>
		<p><?php echo esc_html( $message ); ?></p>
	</main>
</body>
</html>
		<?php
		self::halt();
	}

	/**
	 * Whether the shell links its manifest, which is what lets a browser
	 * offer Outpost as an installable app. The manifest URL answers either
	 * way, so an installed copy keeps working.
	 */
	public static function installable(): bool {
		return (bool) apply_filters( 'outpost_pwa_installable', true );
	}

	/**
	 * Emit the PWA manifest JSON.
	 *
	 * Real icons land with assets/icons in Phase D; the entries below point at
	 * the canonical paths and ship as 404s in A2. The manifest still validates
	 * because `icons` is an array of entries, not file existence checks.
	 */
	public static function render_manifest(): void {
		$manifest = array(
			'name'             => 'Outpost',
			'short_name'       => 'Outpost',
			'description'      => 'Mobile-first IndieWeb composer.',
			'scope'            => '/post/',
			'start_url'        => '/post/',
			'display'          => 'standalone',
			// 'any' (not 'portrait') — locking installed PWAs to portrait
			// violates WCAG 1.3.4 (Orientation) by preventing landscape use
			// on mounted phones / tablets / accessibility-rotated devices.
			'orientation'      => 'any',
			'background_color' => '#f5efe4',
			'theme_color'      => '#2a4a39',
			// Raster PNGs first: Android's WebAPK minting (the install path
			// that registers a PWA into the system share sheet) needs fixed-
			// size raster icons — an SVG-only manifest can fall back to a
			// plain homescreen shortcut, which never gets share_target.
			'icons'            => array(
				array(
					'src'     => OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon-192.png',
					'sizes'   => '192x192',
					'type'    => 'image/png',
					'purpose' => 'any',
				),
				array(
					'src'     => OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon-512.png',
					'sizes'   => '512x512',
					'type'    => 'image/png',
					'purpose' => 'any',
				),
				array(
					'src'     => OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon-maskable-512.png',
					'sizes'   => '512x512',
					'type'    => 'image/png',
					'purpose' => 'maskable',
				),
				array(
					'src'     => OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon.svg',
					'sizes'   => 'any',
					'type'    => 'image/svg+xml',
					'purpose' => 'any',
				),
				array(
					'src'     => OUTPOST_PLUGIN_URL . 'assets/icons/outpost-icon-maskable.svg',
					'sizes'   => 'any',
					'type'    => 'image/svg+xml',
					'purpose' => 'maskable',
				),
			),
			// Web Share Target API (Phase E0; Level 2 since 1.0.10). When the
			// user shares from another app, the browser POSTs the fields —
			// and, for a photo, the image file — to /post/share-target. The
			// service worker keeps shared photos on the device and lands the
			// composer on the Photo tab; text-only shares reach the PHP
			// dispatcher, which routes them by content. A GET-only target
			// can't accept files, so the share sheet never offered Outpost
			// for a picture.
			'share_target'     => array(
				'action'  => '/post/share-target',
				'method'  => 'POST',
				'enctype' => 'multipart/form-data',
				'params'  => array(
					'title' => 'title',
					'text'  => 'text',
					'url'   => 'url',
					'files' => array(
						array(
							'name'   => 'photos',
							'accept' => array( 'image/*' ),
						),
					),
				),
			),
		);

		/**
		 * Filters the PWA manifest before it is sent. The Daymark
		 * integration drops `share_target` when the site gives the share
		 * sheet to Daymark.
		 *
		 * @param array<string, mixed> $manifest Manifest fields.
		 */
		$filtered = apply_filters( 'outpost_pwa_manifest', $manifest );
		if ( is_array( $filtered ) ) {
			$manifest = $filtered;
		}

		self::send_json_header();
		// Default escaping plus hex-encoded <, >, &, ' and ", so no manifest
		// value (the plugin URL comes from a filterable core function) can
		// form markup if a client ever renders the response as HTML.
		echo wp_json_encode( $manifest, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		self::halt();
	}

	/**
	 * Emit the service-worker JavaScript.
	 *
	 * Phase D0. Caches the PWA shell + bundled assets so the composer loads
	 * on a cold device with no connection. Cache name includes
	 * OUTPOST_VERSION so plugin updates land cleanly — the activate handler
	 * deletes any cache that doesn't match the current version.
	 *
	 * Strategies:
	 *
	 *   - Shell HTML (/post/, /post/, /post/auth/callback, /post/share-target)
	 *     → network-first, cache fallback. Updates ride in fast; offline
	 *     loads from cache.
	 *   - Bundled JS / CSS / map (under build/pwa/assets/)
	 *     → cache-first. Filenames are content-hashed by Vite, so any new
	 *     bundle is a new URL — old cached entries get cleaned by the
	 *     version-bump activation pass.
	 *   - Token CSS (styles/outpost-tokens.css) and SVG icons
	 *     (assets/icons/...) → cache-first.
	 *   - Manifest (/post/manifest.json) → network-first, cache fallback.
	 *   - REST endpoints (/wp-json/outpost/v1/...) → bypass (never cache;
	 *     composer-config is per-user, preview is per-request).
	 *   - All other same-origin fetches → bypass (let the browser's HTTP
	 *     cache handle).
	 *
	 * The SW controls /post/* clients (scope locked to /post/ per A0 #6),
	 * but a controlled client's same-origin fetches go through the SW
	 * regardless of URL — so plugin assets at /wp-content/.../build/pwa/...
	 * are interceptable even though they live outside /post/.
	 *
	 * The composer's offline post-queue (D1) registers separately on the
	 * `message` channel from the page; the SW exposes a small JSON
	 * protocol for the page to drive cache management (e.g. force a
	 * shell refresh after sign-in).
	 */
	public static function render_service_worker(): void {
		self::send_js_header();
		$version    = OUTPOST_VERSION;
		$plugin_url = OUTPOST_PLUGIN_URL;
		// The hashed JS and CSS the shell loads, read from the build manifest.
		$bundle_urls = array_values(
			array_filter(
				array_merge( array( Outpost_PWA_Assets::entry_url() ), Outpost_PWA_Assets::entry_css_urls() )
			)
		);
		?>
// Outpost service worker — Phase D0. Plugin version: <?php echo esc_js( $version ); ?>.

const CACHE_VERSION = '<?php echo esc_js( $version ); ?>';
const CACHE_NAME = 'outpost-' + CACHE_VERSION;
const PLUGIN_URL = '<?php echo esc_js( $plugin_url ); ?>';
const SHELL_URL = '/post/';

// The hashed JS and CSS bundle from the build manifest. The first page loads
// them before this worker controls it, so the fetch handler never sees those
// requests; without precaching them here, the composer couldn't open offline
// until a second online visit. A new build changes these names, and with
// them this script's bytes, so the browser installs a fresh worker that
// precaches the new bundle.
const BUNDLE_URLS = <?php echo wp_json_encode( $bundle_urls, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;

// Resources to seed the cache with on install.
const PRECACHE_URLS = [
	SHELL_URL,
	'/post/manifest.json',
	PLUGIN_URL + 'styles/outpost-tokens.css?ver=' + CACHE_VERSION,
	PLUGIN_URL + 'assets/js/appearance-boot.js?ver=' + CACHE_VERSION,
	PLUGIN_URL + 'assets/icons/outpost-icon.svg',
	PLUGIN_URL + 'assets/icons/outpost-icon-maskable.svg',
	...BUNDLE_URLS,
];

// Precache without cookies. The shell is sent no-store because a
// cookie-identified response carries that person's appearance choice, and
// the Cache API stores whatever it gets; the credential-less shell keeps the
// composer opening offline without keeping one person's shell (T10-S4-04).
const PRECACHE_REQUESTS = PRECACHE_URLS.map((url) => new Request(url, { credentials: 'omit' }));

self.addEventListener('install', (event) => {
	event.waitUntil(
		caches.open(CACHE_NAME)
			.then((cache) => cache.addAll(PRECACHE_REQUESTS).catch(() => {
				// Best-effort precache. If a single URL 404s on first install
				// (e.g. token CSS not yet deployed) we don't want the whole
				// install to fail — the fetch handler will fill the cache
				// lazily anyway.
			}))
			.then(() => self.skipWaiting())
	);
});

self.addEventListener('activate', (event) => {
	event.waitUntil(
		caches.keys()
			.then((keys) => Promise.all(
				keys
					.filter((key) => key.startsWith('outpost-') && key !== CACHE_NAME)
					.map((key) => caches.delete(key))
			))
			.then(() => self.clients.claim())
	);
});

// URL classifiers — split here so the fetch handler stays readable.
function is_shell_request(url) {
	if (url.origin !== self.location.origin) return false;
	const p = url.pathname;
	return p === '/post' || p === '/post/' ||
		p === '/post/auth/callback' || p === '/post/auth/callback/' ||
		p === '/post/share-target' || p === '/post/share-target/';
}

function is_manifest_request(url) {
	return url.origin === self.location.origin && url.pathname === '/post/manifest.json';
}

function is_static_asset(url) {
	if (url.origin !== self.location.origin) return false;
	if (!url.pathname.startsWith(new URL(PLUGIN_URL).pathname)) return false;
	const p = url.pathname;
	return p.includes('/build/pwa/assets/') ||
		p.includes('/styles/') ||
		p.includes('/assets/icons/');
}

// Scripts and stylesheets the shell prints from outside the plugin's asset
// paths, such as a theme's appearance bridge added through the
// outpost_shell_script_handles filter. Fetch-initiated requests (endpoint
// discovery, Micropub) have an empty destination and never match.
function is_shell_subresource(request, url) {
	if (url.origin !== self.location.origin) return false;
	if (url.pathname.startsWith('/wp-json/')) return false;
	return request.destination === 'script' || request.destination === 'style';
}

function is_outpost_rest(url) {
	return url.origin === self.location.origin &&
		url.pathname.startsWith('/wp-json/outpost/v1/');
}

function is_share_target_request(url) {
	if (url.origin !== self.location.origin) return false;
	return url.pathname === '/post/share-target' || url.pathname === '/post/share-target/';
}

// Shared photos (Web Share Target Level 2). The share sheet POSTs the
// image files to /post/share-target; they stay on the device, parked in
// IndexedDB, and the composer opens on the Photo tab to collect them.
// Nothing is uploaded until the user posts. Text-only shares pass through
// to the PHP dispatcher, which routes them by content. The database and
// store names must match pwa/src/lib/share-inbox.ts.
//
// The share may come from any app or page, so every field and file is
// untrusted: only image types the composer can upload (pwa/src/lib/photo.ts),
// within the limits below, are parked. The body is read as a stream and
// never past SHARE_MAX_BODY_BYTES: a larger share passes through unparsed.
// The per-file, count, and total limits then apply to the parsed parts, and
// shared title and text are cut to SHARE_MAX_TEXT_CHARS. Parked photos wait for the person: the composer shows them
// for review and nothing is used until they choose. The inbox holds the
// waiting share (`pending`) and at most one newer share (`candidate`) while
// the person decides between them; neither is ever overwritten, and a third
// share is not kept. Everything else passes through to the server, which
// keeps nothing.
const SHARE_INBOX_DB = 'outpost-share-inbox';
const SHARE_INBOX_STORE = 'inbox';
const SHARE_INBOX_KEY = 'pending';
const SHARE_INBOX_CANDIDATE_KEY = 'candidate';
const SHARE_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];
// Same per-file cap the composer applies before upload (pwa/src/lib/photo.ts).
const SHARE_MAX_FILE_BYTES = 50 * 1024 * 1024;
const SHARE_MAX_FILES = 10;
const SHARE_MAX_TOTAL_BYTES = 50 * 1024 * 1024;
// Room for the title, text, and multipart framing on top of the photos.
const SHARE_MAX_BODY_BYTES = SHARE_MAX_TOTAL_BYTES + 1024 * 1024;
// Same bound the PHP dispatcher applies (Outpost_Source_Detector::TEXT_MAX_LENGTH).
const SHARE_MAX_TEXT_CHARS = 4000;

function open_share_inbox() {
	return new Promise((resolve, reject) => {
		const req = indexedDB.open(SHARE_INBOX_DB, 1);
		req.onupgradeneeded = () => {
			const db = req.result;
			if (!db.objectStoreNames.contains(SHARE_INBOX_STORE)) {
				db.createObjectStore(SHARE_INBOX_STORE);
			}
		};
		req.onsuccess = () => resolve(req.result);
		req.onerror = () => reject(req.error);
	});
}

// Park a share in the first free slot: `pending`, else `candidate`.
// Resolves with the slot used, or 'refused' when both are taken. Rejects
// when IndexedDB fails.
async function park_shared_photos(payload) {
	const db = await open_share_inbox();
	try {
		return await new Promise((resolve, reject) => {
			const tx = db.transaction(SHARE_INBOX_STORE, 'readwrite');
			const store = tx.objectStore(SHARE_INBOX_STORE);
			let slot = 'refused';
			const keys = store.getAllKeys();
			keys.onsuccess = () => {
				const taken = keys.result.map(String);
				if (!taken.includes(SHARE_INBOX_KEY)) {
					slot = SHARE_INBOX_KEY;
				} else if (!taken.includes(SHARE_INBOX_CANDIDATE_KEY)) {
					slot = SHARE_INBOX_CANDIDATE_KEY;
				}
				if (slot !== 'refused') {
					store.add(payload, slot);
				}
			};
			tx.oncomplete = () => resolve(slot);
			tx.onerror = () => reject(tx.error);
			tx.onabort = () => reject(tx.error);
		});
	} finally {
		db.close();
	}
}

// The share's form fields, read without ever holding more than
// SHARE_MAX_BODY_BYTES (T10-S4-19). Resolves null when the body declares or
// streams past that limit; rejects when it can't be read or parsed.
async function read_bounded_form(request) {
	const declared = request.headers.get('content-length');
	if (declared !== null && (!/^[0-9]+$/.test(declared) || Number(declared) > SHARE_MAX_BODY_BYTES)) {
		return null;
	}
	if (!request.body) {
		throw new Error('no body');
	}
	const reader = request.body.getReader();
	const chunks = [];
	let total = 0;
	for (;;) {
		const { done, value } = await reader.read();
		if (done) break;
		total += value.byteLength;
		if (total > SHARE_MAX_BODY_BYTES) {
			// Don't wait for the cancel: this body is one branch of the
			// clone's tee, and cancelling it can wait on the other branch,
			// which only the pass-through fetch reads (T10-S4-23).
			reader.cancel().catch(() => {});
			return null;
		}
		chunks.push(value);
	}
	const type = request.headers.get('content-type') || '';
	return new Response(new Blob(chunks), { headers: { 'content-type': type } }).formData();
}

async function handle_share_post(event) {
	// Clone before reading: reading consumes the body, and a share with
	// no photo still has to reach the server as the original POST.
	const passthrough = event.request.clone();
	let form;
	try {
		form = await read_bounded_form(event.request);
	} catch (_err) {
		return fetch(passthrough);
	}
	if (form === null) {
		return fetch(passthrough);
	}
	const photos = form.getAll('photos').filter((entry) =>
		entry && typeof entry === 'object' &&
		typeof entry.size === 'number' && entry.size > 0 &&
		entry.size <= SHARE_MAX_FILE_BYTES &&
		SHARE_IMAGE_TYPES.includes(String(entry.type || '').toLowerCase())
	);
	const total = photos.reduce((sum, photo) => sum + photo.size, 0);
	if (photos.length === 0 || photos.length > SHARE_MAX_FILES || total > SHARE_MAX_TOTAL_BYTES) {
		return fetch(passthrough);
	}
	try {
		// Plain records (name, type, bytes) rather than File objects: a File
		// survives a structured clone in theory, but Blob storage in
		// IndexedDB has a patchy history across engines, and bytes are cheap
		// to rebuild into a File on the composer side.
		const records = await Promise.all(photos.map(async (photo) => ({
			name: photo.name || 'shared-photo',
			type: photo.type,
			lastModified: typeof photo.lastModified === 'number' ? photo.lastModified : Date.now(),
			buffer: await photo.arrayBuffer(),
		})));
		const slot = await park_shared_photos({
			files: records,
			title: String(form.get('title') || '').slice(0, SHARE_MAX_TEXT_CHARS),
			text: String(form.get('text') || '').slice(0, SHARE_MAX_TEXT_CHARS),
			received: Date.now(),
			// A random identity, so a decision about this share can tell it
			// from a later one that arrived in the same millisecond (P4I-01).
			id: (self.crypto && typeof self.crypto.randomUUID === 'function')
				? self.crypto.randomUUID()
				: String(Date.now()) + '-' + Math.random().toString(36).slice(2),
		});
		// The composer shows what is waiting for review; `refused` tells it
		// this share wasn't kept because two were already waiting.
		const refused = 'refused' === slot ? '&refused=1' : '';
		return Response.redirect(SHELL_URL + '?mode=photo&shared=photos' + refused, 303);
	} catch (_err) {
		// IndexedDB unavailable (storage pressure, private mode): nothing
		// was kept. The composer opens on the Photo tab with nothing to
		// review; the person picks the photo again from the library.
		return Response.redirect(SHELL_URL + '?mode=photo', 303);
	}
}

self.addEventListener('fetch', (event) => {
	const request = event.request;

	// A share-sheet POST carrying photos is the one non-GET we own.
	if (request.method === 'POST' && is_share_target_request(new URL(request.url))) {
		event.respondWith(handle_share_post(event));
		return;
	}

	// Every other non-GET (POSTs to Micropub, our preview endpoint) is passthrough.
	if (request.method !== 'GET') {
		return;
	}

	const url = new URL(request.url);

	// Outpost REST endpoints — never cache. composer-config is per-user
	// (responses already carry Cache-Control: no-store); preview is per
	// request. Let the browser's HTTP cache decide.
	if (is_outpost_rest(url)) {
		return;
	}

	if (is_shell_request(url)) {
		event.respondWith(network_first(request, SHELL_URL));
		return;
	}

	if (is_manifest_request(url)) {
		event.respondWith(network_first(request, request.url));
		return;
	}

	if (is_static_asset(url)) {
		event.respondWith(cache_first(request));
		return;
	}

	// Network-first with a cached copy, so an offline composer still runs a
	// theme's shell script and keeps the site's light or dark preference.
	if (is_shell_subresource(request, url)) {
		event.respondWith(network_first_asset(request));
		return;
	}

	// Everything else (Micropub endpoint discovery on the user's "me" URL,
	// images, etc.) — passthrough.
});

async function network_first(request, cache_key) {
	try {
		const response = await fetch(request);
		if (response && response.ok) {
			// Honor Cache-Control: no-store. The shell HTML and
			// auth-callback page set no-store specifically so install-
			// prompt-for-user-A doesn't leak to user-B on shared
			// devices, and so an auth-callback URL with a consumed
			// `code` doesn't replay on back-button navigation.
			const cache_control = response.headers.get('cache-control') || '';
			if (!/no-store/i.test(cache_control)) {
				const copy = response.clone();
				const cache = await caches.open(CACHE_NAME);
				await cache.put(cache_key, copy);
			}
		}
		return response;
	} catch (_err) {
		const cached = await caches.match(cache_key);
		if (cached) return cached;
		// Last-ditch: serve the shell so the SPA at least renders the
		// "you're offline" fallback (D1 surfaces the offline queue UI).
		const shell = await caches.match(SHELL_URL);
		if (shell) return shell;
		return new Response('Outpost is offline.', {
			status: 503,
			headers: { 'Content-Type': 'text/plain' },
		});
	}
}

async function network_first_asset(request) {
	try {
		const response = await fetch(request);
		const cache_control = (response && response.headers.get('cache-control')) || '';
		if (response && response.ok && !/no-store/i.test(cache_control)) {
			const cache = await caches.open(CACHE_NAME);
			await cache.put(request, response.clone());
		}
		return response;
	} catch (_err) {
		const cached = await caches.match(request);
		return cached || Response.error();
	}
}

async function cache_first(request) {
	const cached = await caches.match(request);
	if (cached) return cached;
	try {
		const response = await fetch(request);
		if (response && response.ok) {
			const copy = response.clone();
			const cache = await caches.open(CACHE_NAME);
			await cache.put(request, copy);
		}
		return response;
	} catch (_err) {
		return new Response('Asset unavailable offline.', {
			status: 503,
			headers: { 'Content-Type': 'text/plain' },
		});
	}
}
		<?php
		self::halt();
	}

	/**
	 * Tell page optimizers and page caches to leave this document alone.
	 *
	 * The shell's CSP allows no inline script, and optimizers rewrite pages
	 * with inline handlers: Perfmatters' Remove Unused CSS and Autoptimize's
	 * deferred CSS swap stylesheets in with `onload`, and delay-JS modes add
	 * an inline loader. Blocked, they leave the composer unstyled or unbooted
	 * (issue #320). The CSP stays as it is; the optimizers step aside, on
	 * Outpost's HTML routes only.
	 *
	 * Each opt-out is one the optimizer reads at that point in the request,
	 * checked in its source:
	 * - Perfmatters 2.6.9 opens its buffer at after_setup_theme and asks
	 *   `perfmatters_allow_buffer` when it flushes.
	 * - WP Rocket 3.24 and Autoptimize 3.1.17 open their buffers at
	 *   template_redirect priority 2, after the shell exits. WP Rocket's
	 *   page-cache buffer still reads DONOTCACHEPAGE, and its optimizers read
	 *   DONOTROCKETOPTIMIZE, at flush. Autoptimize reads DONOTMINIFY and
	 *   `autoptimize_filter_noptimize` before buffering and the
	 *   `<!-- noptimize-page -->` marker the documents print at flush.
	 * - LiteSpeed Cache 7.9.3 opens its buffer at after_setup_theme and reads
	 *   LITESPEED_NO_OPTM and LITESPEED_NO_PAGEOPTM at flush.
	 */
	private static function opt_out_of_page_optimizers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- A name other plugins read; defined only on Outpost's HTML routes.
		}
		if ( ! defined( 'DONOTROCKETOPTIMIZE' ) ) {
			define( 'DONOTROCKETOPTIMIZE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- A name other plugins read; defined only on Outpost's HTML routes.
		}
		if ( ! defined( 'DONOTMINIFY' ) ) {
			define( 'DONOTMINIFY', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- A name other plugins read; defined only on Outpost's HTML routes.
		}
		if ( ! defined( 'LITESPEED_NO_OPTM' ) ) {
			define( 'LITESPEED_NO_OPTM', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- A name other plugins read; defined only on Outpost's HTML routes.
		}
		if ( ! defined( 'LITESPEED_NO_PAGEOPTM' ) ) {
			define( 'LITESPEED_NO_PAGEOPTM', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- A name other plugins read; defined only on Outpost's HTML routes.
		}

		add_filter( 'perfmatters_allow_buffer', '__return_false', PHP_INT_MAX );
		add_filter( 'perfmatters_remove_unused_css', '__return_false', PHP_INT_MAX );
		add_filter( 'perfmatters_delay_js', '__return_false', PHP_INT_MAX );
		add_filter( 'autoptimize_filter_noptimize', '__return_true', PHP_INT_MAX );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own action.
		do_action( 'litespeed_control_set_nocache', 'Outpost composer shell' );
	}

	/**
	 * Send headers for an HTML response. Skipped when headers have already been
	 * sent (e.g. WP startup printed something) so test output can still capture
	 * the body via ob_start.
	 *
	 * Cache-Control: managed-WP page caches (Varnish on GoDaddy, nginx FastCGI
	 * on others) cache anonymous responses by default. Without nocache_headers()
	 * the install-prompt page rendered to one user could be served to another.
	 * The composer shell itself is anonymous-safe (state lives in IndexedDB,
	 * not in the HTML), but no-cache here keeps the caching policy explicit
	 * and makes B0b's auth-callback handling correct without a follow-up.
	 *
	 * Manifest and SW responses keep their own cache semantics (browsers want
	 * to re-fetch them on a defined cadence) — we don't apply nocache_headers()
	 * to those.
	 */
	private static function send_html_header(): void {
		self::opt_out_of_page_optimizers();
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Content-Security-Policy: ' . self::content_security_policy() );
			header( 'X-Frame-Options: DENY' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Referrer-Policy: strict-origin-when-cross-origin' );
			header( 'Permissions-Policy: ' . self::permissions_policy() );
		}
	}

	/**
	 * Content-Security-Policy for the composer shell (Phase G).
	 *
	 * The composer is a Preact SPA that fetches the user's "me" URL,
	 * the user's Micropub endpoint, and the configured media endpoint —
	 * any of which can be cross-origin. So `connect-src` must allow
	 * https: broadly. Image src likewise needs https: + data: + blob:
	 * for photo previews. All other directives stay tight.
	 *
	 * No 'unsafe-eval' — Vite's esbuild output is plain ES modules.
	 * No 'unsafe-inline' on script-src — the shell has no inline script;
	 * the SW registration lives in the bundle.
	 *
	 * Filterable via `outpost_csp` for sites that need to extend
	 * (e.g. allow a specific analytics origin, embed a CDN).
	 */
	private static function content_security_policy(): string {
		$csp = array(
			"default-src 'self'",
			// No inline scripts — SW registration lives in the bundled JS
			// (pwa/src/index.tsx). 'self' covers the bundled script tag.
			"script-src 'self'",
			"style-src 'self' 'unsafe-inline'",
			"img-src 'self' data: blob: https:",
			"connect-src 'self' https:",
			"font-src 'self' data:",
			"frame-src 'none'",
			"frame-ancestors 'none'",
			"form-action 'self'",
			"base-uri 'self'",
			"object-src 'none'",
			'upgrade-insecure-requests',
		);
		/**
		 * Filter the Content-Security-Policy directive list for the
		 * Outpost composer shell. Filter callers can append (or replace)
		 * directives. **The baseline directives below are enforced even
		 * if a filter omits them** — losing `default-src 'self'`,
		 * `frame-ancestors 'none'`, `object-src 'none'`, or
		 * `base-uri 'self'` would open clickjacking + plugin-injection
		 * vectors that no Outpost feature legitimately needs.
		 *
		 * @param string[] $csp Default directive list.
		 */
		$csp = apply_filters( 'outpost_csp', $csp );
		if ( ! is_array( $csp ) ) {
			$csp = array();
		}

		return implode( '; ', self::enforce_csp_baseline( $csp ) );
	}

	/**
	 * Rebuilds a filtered CSP directive list so it can't drop or loosen the
	 * baseline (F-58).
	 *
	 * Entries are split on `;`, so one entry can't smuggle in a second
	 * directive, and directive names compare case-insensitively, as browsers
	 * read them. The first copy of a directive wins, as in a browser.
	 * `default-src`, `frame-ancestors`, `object-src` and `base-uri` always
	 * get their safe values. `script-src` keeps any origins a filter adds,
	 * so a site can still allow an analytics or CDN host, but always starts
	 * with `'self'` and loses every token that loosens it. `script-src-elem`
	 * and `script-src-attr` are removed, since either would override
	 * `script-src`.
	 *
	 * @param array<mixed> $entries Directive strings from the filter.
	 * @return list<string> Directives, one per entry.
	 */
	private static function enforce_csp_baseline( array $entries ): array {
		$directives = array();
		foreach ( $entries as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			// Control characters can't reach the header.
			$entry = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $entry );
			foreach ( explode( ';', $entry ) as $part ) {
				$tokens = preg_split( '/\s+/', trim( $part ), -1, PREG_SPLIT_NO_EMPTY );
				if ( ! is_array( $tokens ) || array() === $tokens ) {
					continue;
				}
				$name = strtolower( (string) array_shift( $tokens ) );
				if ( 1 !== preg_match( '/^[a-z][a-z-]*$/', $name ) || isset( $directives[ $name ] ) ) {
					continue;
				}
				$directives[ $name ] = $tokens;
			}
		}

		$directives['default-src']     = array( "'self'" );
		$directives['frame-ancestors'] = array( "'none'" );
		$directives['object-src']      = array( "'none'" );
		$directives['base-uri']        = array( "'self'" );

		$loosening = array( "'self'", "'none'", "'unsafe-inline'", "'unsafe-eval'", "'unsafe-hashes'", "'wasm-unsafe-eval'", "'strict-dynamic'", '*', 'http:', 'https:', 'data:', 'blob:', 'filesystem:', 'ws:', 'wss:' );
		$script    = array( "'self'" );
		foreach ( $directives['script-src'] ?? array() as $token ) {
			if ( ! in_array( strtolower( $token ), $loosening, true ) ) {
				$script[] = $token;
			}
		}
		$directives['script-src'] = array_values( array_unique( $script ) );
		unset( $directives['script-src-elem'], $directives['script-src-attr'] );

		$csp = array();
		foreach ( $directives as $name => $tokens ) {
			$csp[] = trim( $name . ' ' . implode( ' ', $tokens ) );
		}
		return $csp;
	}

	/**
	 * Permissions-Policy for the composer (Phase G).
	 *
	 * Allow microphone (D4 voice input — same-origin only). Disable
	 * features the composer never uses so a compromised script
	 * dependency can't quietly turn them on.
	 */
	private static function permissions_policy(): string {
		return implode(
			', ',
			array(
				'microphone=(self)',
				'camera=(self)',
				'geolocation=()',
				'payment=()',
				'usb=()',
				'midi=()',
				'magnetometer=()',
				'gyroscope=()',
				'accelerometer=()',
			)
		);
	}

	private static function send_json_header(): void {
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			header( 'Cache-Control: no-cache, must-revalidate' );
			header( 'X-Content-Type-Options: nosniff' );
		}
	}

	private static function send_js_header(): void {
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/javascript; charset=utf-8' );
			// A service worker must be revalidated so an update ships promptly;
			// an explicit header also stops a managed-host page cache or CDN
			// from pinning a stale worker.
			header( 'Cache-Control: no-cache, must-revalidate' );
			header( 'X-Content-Type-Options: nosniff' );
		}
	}

	/**
	 * Halt PHP execution after a response has been sent.
	 *
	 * Without this, WordPress continues past `template_redirect` and renders
	 * the theme template, concatenating it onto our shell/manifest/sw output.
	 *
	 * The unit-test bootstrap defines `OUTPOST_TESTING_PWA_SHELL` so test runs
	 * skip the `exit` and the assertions on captured output still work.
	 *
	 * Public so F6's share-target / Shortcut controllers can also halt
	 * the request cleanly after issuing a 303 redirect — same testing
	 * seam, same exit semantics.
	 *
	 * @codeCoverageIgnore
	 */
	public static function halt(): void {
		if ( defined( 'OUTPOST_TESTING_PWA_SHELL' ) && OUTPOST_TESTING_PWA_SHELL ) {
			return;
		}
		exit;
	}
}
