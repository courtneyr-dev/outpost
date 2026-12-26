<?php
/**
 * Plugin Name:       Outpost Mobile Publishing
 * Plugin URI:        https://github.com/courtneyr-dev/outpost
 * Description:       Mobile-first Progressive Web App composer for IndieWeb POSSE workflows. Post notes, replies, likes, photos, and life-tracking entries from your phone, with one-tap syndication. Requires the Micropub plugin.
 * Version:           1.1.3
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Requires Plugins:  indieauth, micropub
 * Author:            Courtney Robertson
 * Author URI:        https://courtneyr.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       outpost-mobile-publishing
 * Domain Path:       /languages
 *
 * @package Outpost
 */

// Block direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin metadata constants.
define( 'OUTPOST_VERSION', '1.1.3' );
define( 'OUTPOST_PLUGIN_FILE', __FILE__ );
define( 'OUTPOST_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'OUTPOST_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'OUTPOST_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Requirements.
define( 'OUTPOST_MIN_WP', '6.5' );
define( 'OUTPOST_MIN_PHP', '8.2' );

// Companion plugin file paths (for is_plugin_active checks).
// Required chain (upstream-first; see Outpost_Companion_Detector::dependency_chain).
define( 'OUTPOST_INDIEAUTH_PLUGIN_FILE', 'indieauth/indieauth.php' );
define( 'OUTPOST_MICROPUB_PLUGIN_FILE', 'micropub/micropub.php' );

// Optional companions (enable feature surfaces; never block the gate).
// Post Kinds: the repo is `post-kinds-for-indieweb` but its main file is
// `post-kinds-for-indieweb-in-block-themes.php`, matching the plugin's own name.
// Directory naming varies for plugins installed from GitHub rather than the
// directory, so Outpost_Companion_Detector::status() also falls back to matching
// on the main filename alone.
define( 'OUTPOST_POST_KINDS_PLUGIN_FILE', 'post-kinds-for-indieweb/post-kinds-for-indieweb-in-block-themes.php' );
define( 'OUTPOST_POST_FORMATS_PLUGIN_FILE', 'post-formats-for-block-themes/post-formats-for-block-themes.php' );
define( 'OUTPOST_LINK_EXTENSION_XFN_PLUGIN_FILE', 'link-extension-for-xfn/link-extension-for-xfn.php' );
define( 'OUTPOST_SYNDICATION_LINKS_PLUGIN_FILE', 'syndication-links/syndication-links.php' );
// Yoast: slug is `wordpress-seo` but the main file is `wp-seo.php`.
define( 'OUTPOST_YOAST_PLUGIN_FILE', 'wordpress-seo/wp-seo.php' );
define( 'OUTPOST_ACTIVITYPUB_PLUGIN_FILE', 'activitypub/activitypub.php' );
define( 'OUTPOST_ACCESSIBILITY_CHECKER_PLUGIN_FILE', 'accessibility-checker/accessibility-checker.php' );
define( 'OUTPOST_RSS_CHAT_ROUTING_PLUGIN_FILE', 'rss-chat-routing/rss-chat-routing.php' );

// Load the detector class and the companion-adapter base class up front so the
// rest of this bootstrap file can stay procedural shims that delegate to them.
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-debug-log.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-request-headers.php';
// Before every class that uses it: Outpost_OAuth_Controller (below) and the
// REST endpoints further down.
require_once OUTPOST_PLUGIN_DIR . 'includes/auth/class-outpost-client-identity.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/trait-bearer-auth.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-url-guard.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-companion-detector.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-companion-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-post-kinds-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-post-formats-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-xfn-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-syndication-links-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-yoast-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-activitypub-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-accessibility-checker-adapter.php';
// Phase F9 manual-share umbrella + supporting value objects;
// F10 adds the audit log + intent payload builder; F12 adds the
// phase-2 capture detector + syndication writeback.
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-invalid-config-exception.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-platform-config.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-platform-registry.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-audit-log.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-image-block-uses.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-intent-payload-builder.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-pending-capture-detector.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-syndication-writeback.php';
// Phase F13 audit-log surfacing helpers.
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-status-computer.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/manual-share/class-reminder-manager.php';
// Phase F14 Bridgy Publish companion + supporting classes.
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-invalid-config-exception.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-silo-config.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-silo-registry.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-silo-detector.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-bridgy-settings.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-publish-log.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/bridgy-publish/class-webmention-response-handler.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-manual-share-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-bridgy-publish-adapter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-companion-registry.php';
// Inbound source-adapter contract (Phase F5). Mirrors Companion_* with
// the inbound direction; concrete sources land in F7+.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/exceptions/class-extractor-not-implemented-exception.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-oembed.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-og-tags.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-mf2.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-rss.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-api-json.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-api-xml.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/extractors/class-extractor-composite.php';
// G4a — Adapter primitives. Higher-level than F-phase per-source extractors:
// Og_Inbound wraps fetch + OG + JSON-LD parse + category dispatch;
// Composite_Inbound wraps multi-source merging with primary/fallback/enrich roles.
// Concrete schema extractors (Recipe / Event / Article / Book / Restaurant)
// land in G4b — register via Outpost_Og_Inbound::register_extractor.
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/interface-schema-extractor.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/class-og-inbound.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/class-composite-inbound.php';
// G4b concrete schema extractors. Auto-register on plugins_loaded below.
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/trait-schema-helpers.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/class-article-extractor.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/class-recipe-extractor.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/class-event-extractor.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/class-book-extractor.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/primitives/extractors/class-restaurant-extractor.php';
// G4b composite-primitive demo: Apple Music + iTunes Lookup enrichment.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-unknown.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-registry.php';
// Phase F6 dispatcher + share-target / Shortcut bridge controllers.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-detector.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-share-target-controller.php';
// Phase F7 first concrete inbound source.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-spotify.php';
// Phase F15 second concrete inbound source.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-youtube.php';
// Phase F16 og_tags-based bulk-coverage sources.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-snipd.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-twitch.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-goodreads.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-lastfm.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-readwise.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-amazon.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-pinterest.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-tiktok.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-vimeo.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-soundcloud.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-applemusic.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-applepodcasts.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-bandcamp.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-substack.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-medium.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-reddit.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-mastodon.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-bluesky.php';
// G3.5a — Encryption + credentials store + OAuth foundation + Notion (proof-of-concept consumer).
require_once OUTPOST_PLUGIN_DIR . 'includes/encryption/class-outpost-encryption-exception.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/encryption/class-outpost-encryption-key-resolver.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/encryption/class-outpost-encryption.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/credentials/class-outpost-credentials-store.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/class-outpost-oauth-state.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/class-outpost-oauth-provider-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-notion.php';
// G11c — Polar Flow wellness OAuth provider (AccessLink register-user dance).
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-polar.php';
// G11a — Oura OAuth provider (membership-gated wellness data).
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-oura.php';
// G12a — Ride With GPS OAuth provider (cycling activity capture).
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-ridewithgps.php';
// G14b — Ravelry OAuth provider (knit/crochet patterns + projects).
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-ravelry.php';
// G11b — WHOOP wellness OAuth provider.
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/providers/class-outpost-oauth-provider-whoop.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/oauth/class-outpost-oauth-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/notion/class-outpost-notion-blocks-converter.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-outpost-source-notion.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/admin/class-outpost-encryption-key-notice.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/admin/class-outpost-oauth-settings-page.php';
// G3.5d — Multi-tab settings UI foundation.
require_once OUTPOST_PLUGIN_DIR . 'includes/settings/class-outpost-settings-registry.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/settings/class-outpost-settings-fields.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/settings/class-outpost-settings-handler.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/settings/class-outpost-settings-page.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/settings/tabs/class-outpost-settings-tab-api-keys.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/companions/class-perfmatters-defang.php';
// G3.5b — POSSE-outbound foundation (base class + dispatcher + meta + registry).
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/class-outpost-posse-destination-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/class-outpost-posse-meta.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/class-outpost-posse-registry.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/class-outpost-posse-dispatcher.php';
// G5a — Newsletter POSSE-outbound destinations (Beehiiv, Buttondown) +
// shared content transformer. G5b extends with Kit + write.as.
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/class-outpost-posse-content-transformer.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/destinations/class-outpost-posse-destination-beehiiv.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/destinations/class-outpost-posse-destination-buttondown.php';
// G5b — Kit (v3 API secret path; OAuth v4 in G5-kit-oauth follow-up) + write.as.
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/destinations/class-outpost-posse-destination-kit.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/posse/destinations/class-outpost-posse-destination-write-as.php';
// G3.5c — Gutenberg sidebar bundle (registers PluginSidebar + asset enqueue).
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-sidebar-assets.php';
// G-fetch-recent-picker — composer primitive for "no shareable URL"
// platforms (Oura, WHOOP, Polar). Real provider classes register
// against the picker's filter in follow-up PRs.
require_once OUTPOST_PLUGIN_DIR . 'includes/rest/class-outpost-fetch-recent-rest.php';
// G11a-consumer — Oura fetch-recent provider.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-outpost-fetch-recent-oura.php';
// G11b-consumer — WHOOP fetch-recent provider.
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-outpost-fetch-recent-whoop.php';
// G11c-consumer — Polar Flow fetch-recent provider (transaction model).
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-outpost-fetch-recent-polar.php';
// G14a — iFixit repair-guide inbound (og_tags-only; full api_json integration in G14b).
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-ifixit.php';
// G13a — Pretalx hosted SaaS conference inbound (og_tags-only;
// self-hosted Pretalx and Sessionize wait on settings-UI foundation).
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-pretalx.php';
// G9 outbound adapter: Telegraph (telegra.ph) — anonymous publishing.
require_once OUTPOST_PLUGIN_DIR . 'includes/adapters/outbound/class-telegraph-adapter.php';
// G6 minimalist-blog inbound (og_tags-only; RSS-as-primary deferred to RSS extractor session).
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-bear-blog.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-mataroa.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-game-base.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-bgg.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/sources/class-source-rpggeek.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-route-handler.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-pwa-assets.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-pwa-shell.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-preview-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-composer-config-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-geocode-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-media-lookup-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-play-session-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-collection-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-syndicate-targets-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-manual-share-controller.php';
// Phase F12 phase-2 capture surfaces.
require_once OUTPOST_PLUGIN_DIR . 'includes/class-syndication-capture-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-syndication-links-renderer.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-receipt-renderer-choice.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-pending-syndication-notice.php';
// Phase F13 audit-log surfacing.
require_once OUTPOST_PLUGIN_DIR . 'includes/class-syndication-admin-column.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-manual-share-status-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/abilities/class-outpost-abilities.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-micropub-bridges.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-game-share-prefill.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-recent-drafts-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-library-photos-endpoint.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-image-caption-renderer.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-admin-page.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-settings.php';
// FX iOS Shortcut bridge.
require_once OUTPOST_PLUGIN_DIR . 'includes/auth/class-ios-shortcut-app-password.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-ios-shortcut-rest-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/admin/class-ios-shortcut-settings-page.php';
// FY Theming — token resolver, theme.json reader, contrast, mode controller.
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-contrast.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-theme-json-reader.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-mode-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-style-source.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-start-screen.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/theming/class-token-resolver.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/class-appearance-rest-controller.php';
require_once OUTPOST_PLUGIN_DIR . 'includes/admin/class-appearance-settings-page.php';

// Hook before init so an earlier consumer cannot initialize the lazy ability
// registries before Outpost attaches its category and ability callbacks.
Outpost_Abilities::register();

/**
 * Wire up Outpost's component registrations at `init` priority 0.
 *
 * Each `::register()` method below only calls `add_action`/`add_filter` —
 * it doesn't translate or otherwise touch i18n. So calling them at file
 * scope works today. But WordPress 6.7 added `_load_textdomain_just_in_time`
 * which emits a `_doing_it_wrong` notice for any `__()` call before `init`.
 * The notice flushes the output buffer, which breaks login (cookies can't
 * set if headers were already sent). Post Kinds for IndieWeb hit exactly
 * this trap during PR #31's CI green-up (2026-05-04) — translation-touching
 * component constructors fired at `plugins_loaded`, login broke on staging.
 *
 * Deferring to `init` priority 0 is purely defensive: if a future
 * `register()` ever starts touching translated strings (a settings field
 * label, a CPT register call, etc.), it lands AT `init` instead of before
 * it, and the JIT trap never fires.
 *
 * Priority 0 keeps these registrations ahead of any priority-10
 * `init` callbacks they might be a prerequisite for.
 */
add_action(
	'init',
	static function () {
		// Register the /wp-json/outpost/v1/preview REST route (Phase B2).
		Outpost_Preview_Endpoint::register();
		// Register the /wp-json/outpost/v1/composer-config REST route (Phase C5).
		Outpost_Composer_Config_Endpoint::register();

		Outpost_Recent_Drafts_Endpoint::register();
		// Register the /wp-json/outpost/v1/library-photos REST route (Media Library reuse).
		Outpost_Library_Photos_Endpoint::register();
		// Register the /wp-json/outpost/v1/geocode REST route (Checkin coordinates).
		Outpost_Geocode_Endpoint::register();
		// Register the /wp-json/outpost/v1/lookup REST route (Post Kinds metadata proxy).
		Outpost_Media_Lookup_Endpoint::register();
		Outpost_Play_Session_Endpoint::register();
		// Register the /wp-json/outpost/v1/collection REST routes (add a game through Post Kinds).
		Outpost_Collection_Endpoint::register();
		// Register the /wp-json/outpost/v1/syndicate-targets REST route (Phase F2).
		Outpost_Syndicate_Targets_Endpoint::register();
		// Register the /wp-json/outpost/v1/manual-share-* REST routes (Phase F9).
		Outpost_Manual_Share_Controller::register();
		// Phase F12 phase-2 capture flow + syndication-link rendering.
		Outpost_Syndication_Capture_Controller::register();
		Outpost_Syndication_Links_Renderer::register();
		// Who prints syndication links when Daymark is active too.
		Outpost_Receipt_Renderer_Choice::register();
		Outpost_Pending_Syndication_Notice::register();
		// Phase F13 audit-log surfacing — status controller + admin column.
		Outpost_Manual_Share_Status_Controller::register();
		Outpost_Syndication_Admin_Column::register();
		// Expose outpost_syndication_links via WP REST so other tools
		// can read syndication state programmatically. Uses
		// register_post_meta with show_in_rest = full schema.
		register_post_meta(
			'',
			'outpost_syndication_links',
			array(
				'type'          => 'array',
				'description'   => 'Outpost manual-share syndication links (Phase F12).',
				'single'        => true,
				'show_in_rest'  => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'platform_id' => array( 'type' => 'string' ),
								'url'         => array( 'type' => 'string' ),
								'added_at'    => array( 'type' => 'string' ),
								'source'      => array( 'type' => 'string' ),
							),
						),
					),
				),
				'auth_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
		// Hook the Micropub bridges (Yoast focus keyphrase, post format, XFN) (Phase C5).
		Outpost_Micropub_Bridges::register();
		Outpost_Game_Share_Prefill::register();
		// Register the wp-admin Outpost menu + bookmarklet generator page (Phase E1).
		Outpost_Admin_Page::register();
		// Register Settings API options (Phase H).
		Outpost_Settings::register();
		// FX iOS Shortcut bridge — application-password scope + REST endpoint + admin page.
		Outpost_IOS_Shortcut_App_Password::register();
		Outpost_IOS_Shortcut_REST_Controller::register();
		Outpost_IOS_Shortcut_Settings_Page::register();
		// FY Theming — REST endpoint + appearance settings sub-menu.
		Outpost_Appearance_REST_Controller::register();
		Outpost_Appearance_Settings_Page::register();
		// G3.5d — Multi-tab settings save handler. Registers here (not at
		// `plugins_loaded` with Outpost_Settings_Page) because register()
		// enumerates tabs via Outpost_Settings_Registry::get_tabs(), which
		// translates tab labels. See the JIT-trap comment above this block.
		// admin_post_* actions fire long after `init`, so this is safe.
		Outpost_Settings_Handler::register();
	},
	0
);

/**
 * Register concrete inbound source adapters at the F5
 * `outpost_sources_init` action. Concrete sources MUST register
 * before `Outpost_Source_Registry::ensure_bootstrapped` appends
 * `Outpost_Source_Unknown` as the trailing fallback — the registry
 * fires this action from within `ensure_bootstrapped` precisely so
 * concrete sources land first and exact-host matches win over the
 * universal `*` fallback.
 *
 * F7 ships Source_Spotify. Future Phase F sessions add YouTube
 * (F15), the og_tags-driven Source_Unknown end-to-end (F16), then
 * the rest of the inbound shipping queue (concepts/capture-inbound-may-2026.md
 * §7 / posse-outbound-may-2026.md §7's parallel inbound list).
 */
add_action(
	'outpost_sources_init',
	static function () {
		Outpost_Source_Registry::register( new Outpost_Source_Spotify() );
		Outpost_Source_Registry::register( new Outpost_Source_YouTube() );
		// F16 OG-tags-based bulk-coverage sources.
		Outpost_Source_Registry::register( new Outpost_Source_Snipd() );
		Outpost_Source_Registry::register( new Outpost_Source_Twitch() );
		Outpost_Source_Registry::register( new Outpost_Source_Goodreads() );
		Outpost_Source_Registry::register( new Outpost_Source_LastFm() );
		Outpost_Source_Registry::register( new Outpost_Source_Readwise() );
		Outpost_Source_Registry::register( new Outpost_Source_Amazon() );
		Outpost_Source_Registry::register( new Outpost_Source_Pinterest() );
		Outpost_Source_Registry::register( new Outpost_Source_TikTok() );
		// F17 Tier 1 (oEmbed) + Tier 2 (og_tags) bulk-coverage adapters.
		Outpost_Source_Registry::register( new Outpost_Source_Vimeo() );
		Outpost_Source_Registry::register( new Outpost_Source_SoundCloud() );
		Outpost_Source_Registry::register( new Outpost_Source_AppleMusic() );
		Outpost_Source_Registry::register( new Outpost_Source_ApplePodcasts() );
		Outpost_Source_Registry::register( new Outpost_Source_Bandcamp() );
		Outpost_Source_Registry::register( new Outpost_Source_Substack() );
		Outpost_Source_Registry::register( new Outpost_Source_Medium() );
		Outpost_Source_Registry::register( new Outpost_Source_Reddit() );
		Outpost_Source_Registry::register( new Outpost_Source_Mastodon() );
		Outpost_Source_Registry::register( new Outpost_Source_Bluesky() );
		// G3.5a Notion source (auth-required; uses OAuth credentials store).
		Outpost_Source_Registry::register( new Outpost_Source_Notion() );
		// G14a iFixit repair-guide inbound (og_tags-only).
		Outpost_Source_Registry::register( new Outpost_Source_Ifixit() );
		// G13a Pretalx hosted SaaS conference inbound.
		Outpost_Source_Registry::register( new Outpost_Source_Pretalx() );
		// G6 — minimalist-blog inbound capture sources.
		Outpost_Source_Registry::register( new Outpost_Source_Bear_Blog() );
		Outpost_Source_Registry::register( new Outpost_Source_Mataroa() );
		Outpost_Source_Registry::register( new Outpost_Source_Bgg() );
		Outpost_Source_Registry::register( new Outpost_Source_Rpggeek() );
	}
);

// G3.5a — Wire OAuth foundation + admin pieces into WordPress.
add_action(
	'plugins_loaded',
	static function () {
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Notion() );
		// G11c — Polar Flow wellness OAuth provider.
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Polar() );
		// G11a — Oura wellness OAuth provider.
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Oura() );
		// G12a — Ride With GPS cycling OAuth provider.
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Ridewithgps() );
		// G14b — Ravelry knit/crochet OAuth provider.
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Ravelry() );
		// G11b — WHOOP wellness OAuth provider.
		Outpost_OAuth_Controller::add_provider( new Outpost_OAuth_Provider_Whoop() );
		Outpost_OAuth_Controller::register();
		Outpost_OAuth_Settings_Page::register();
		// G3.5d — Multi-tab settings UI. The save handler registers in the
		// `init` block above instead: its register() enumerates tabs, and
		// Outpost_Settings_Registry::get_tabs() translates tab labels —
		// pre-init translation trips the WP 6.7+ JIT textdomain notice,
		// which breaks REST responses when debug output is displayed.
		Outpost_Settings_Page::register();
		// G3.5b — POSSE foundation: register meta keys + cron handler.
		Outpost_POSSE_Meta::register();
		Outpost_POSSE_Dispatcher::register();
		// G5a — Register Beehiiv + Buttondown destinations. Each register()
		// hooks `init` for the registry binding and adds settings fields
		// to the G3.5d `api_keys` tab via `outpost_settings_fields_api_keys`.
		Outpost_POSSE_Destination_Beehiiv::register();
		Outpost_POSSE_Destination_Buttondown::register();
		// G5b — Register Kit (v3 API secret) + write.as destinations.
		Outpost_POSSE_Destination_Kit::register();
		Outpost_POSSE_Destination_WriteAs::register();
		Outpost_Encryption_Key_Notice::register();
		// Defang Perfmatters' Delay JS / Lazy CSS / Remove Unused CSS on
		// Outpost PWA routes — those features postpone JS/CSS until first
		// interaction and break the composer's first-paint mounting.
		Outpost_Perfmatters_Defang::register();
		// G3.5c — Register the Gutenberg block-editor sidebar bundle.
		Outpost_Sidebar_Assets::register();
		// G-fetch-recent-picker.
		Outpost_Fetch_Recent_REST::register();
		// G11a-consumer — Oura fetch-recent provider.
		Outpost_Fetch_Recent_Oura::register();
		// G11b-consumer — WHOOP fetch-recent provider.
		Outpost_Fetch_Recent_Whoop::register();
		// G11c-consumer — Polar Flow fetch-recent provider.
		Outpost_Fetch_Recent_Polar::register();
		// G4b — Auto-register the five built-in JSON-LD schema extractors
		// so Og_Inbound dispatches to them when matching @type values
		// surface in fetched HTML. Site owners can extend or override
		// via the `outpost_og_extractors` filter.
		Outpost_Og_Inbound::register_extractor( new Outpost_Article_Extractor() );
		Outpost_Og_Inbound::register_extractor( new Outpost_Recipe_Extractor() );
		Outpost_Og_Inbound::register_extractor( new Outpost_Event_Extractor() );
		Outpost_Og_Inbound::register_extractor( new Outpost_Book_Extractor() );
		Outpost_Og_Inbound::register_extractor( new Outpost_Restaurant_Extractor() );
	},
	5
);

/**
 * Check whether the host environment meets the plugin's minimum requirements.
 *
 * @since 0.1.0
 *
 * @return bool True when both WP and PHP versions meet the floor.
 */
function outpost_meets_requirements(): bool {
	return version_compare( get_bloginfo( 'version' ), OUTPOST_MIN_WP, '>=' )
		&& version_compare( PHP_VERSION, OUTPOST_MIN_PHP, '>=' );
}

/**
 * The Outpost fingerpost mark as an admin-menu icon.
 *
 * A signpost — upright, base, and two arms pointing opposite ways — drawn
 * to match the plugin's own icon (assets/icons/outpost-icon.svg) and the
 * documentation site's mark, reduced to one flat colour so it reads at the
 * 20px the admin menu paints it at. Geometry is mirrored in the block
 * editor's copy at src/icons/fingerpost.js; keep the two in step.
 *
 * WordPress renders a base64 SVG menu icon as an `<img>` and only varies
 * its opacity between states, so the fill is the admin menu's own icon
 * colour rather than `currentColor`, which an `<img>` cannot inherit.
 *
 * @since 1.0.0
 *
 * @param bool $inline Whether to return SVG markup for the Core icon registry.
 * @return string SVG markup or a `data:image/svg+xml;base64,` URI.
 */
function outpost_menu_icon( bool $inline = false ): string {
	$fill = $inline ? 'currentColor' : '#a7aaad';
	$svg  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="' . $fill . '">'
		. '<path d="M11 3h2v17h-2z"/>'
		. '<path d="M8 20h8v2H8z"/>'
		. '<path d="M4 5h12.5L20 7.25 16.5 9.5H4z"/>'
		. '<path d="M20 12H7.5L4 14.25 7.5 16.5H20z"/>'
		. '</svg>';

	if ( $inline ) {
		return $svg;
	}

	return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Inline SVG for an admin menu icon; base64 is the format add_menu_page() requires.
}

/**
 * Detect the registration state of any companion plugin by its main file path.
 *
 * Thin shim around {@see Outpost_Companion_Detector::status()}. Kept as a
 * procedural wrapper because earlier sessions and external callers reference
 * it; new code should call the detector class directly.
 *
 * @since 0.1.0
 *
 * @param string $plugin_file Plugin main file path relative to wp-content/plugins/.
 * @return string One of 'active', 'inactive', or 'absent'.
 */
function outpost_companion_plugin_status( string $plugin_file ): string {
	return Outpost_Companion_Detector::status( $plugin_file );
}

/**
 * Detect the state of the IndieAuth companion plugin.
 *
 * @since 0.1.0
 *
 * @return string One of 'active', 'inactive', or 'absent'.
 */
function outpost_indieauth_status(): string {
	return Outpost_Companion_Detector::is_indieauth_active();
}

/**
 * Detect the state of the Micropub companion plugin.
 *
 * @since 0.1.0
 *
 * @return string One of 'active', 'inactive', or 'absent'.
 */
function outpost_micropub_status(): string {
	return Outpost_Companion_Detector::is_micropub_active();
}

/**
 * Whether the plugin's full feature surface (PWA composer, REST endpoints) is available.
 *
 * Both required companions must be active. The Micropub plugin hard-requires
 * IndieAuth at its own preflight, so a Micropub-active-but-IndieAuth-missing
 * environment is functionally broken from Outpost's perspective. The dependency
 * order lives in {@see Outpost_Companion_Detector::dependency_chain()}.
 *
 * @since 0.1.0
 *
 * @return bool True only when host requirements are met and the dependency chain is fully satisfied.
 */
function outpost_is_ready(): bool {
	return outpost_meets_requirements()
		&& null === Outpost_Companion_Detector::first_unsatisfied();
}

/**
 * Resolve a dependency-chain plugin file to its presentation pair (label + wp.org slug).
 *
 * Returns `array( 'label' => string, 'slug' => string )` for known dependency
 * files and `null` for unknown ones. The map is filterable through
 * `outpost_dependency_presentation` so future chain extensions and third-party
 * plugins can register their own labels/slugs without editing this file.
 *
 * Two consumers share this helper today: the admin notice path
 * (`outpost_render_admin_notices()`) and the PWA install-prompt page rendered
 * by `Outpost_PWA_Shell`. Keeping the source-of-truth in one place stops the
 * two surfaces from drifting.
 *
 * @since 0.1.0
 *
 * @param string $plugin_file Plugin main file path relative to wp-content/plugins/.
 * @return array{label:string,slug:string}|null Presentation pair or null when the
 *                                              file isn't a known dependency.
 */
function outpost_dependency_presentation( string $plugin_file ): ?array {
	$map = array(
		OUTPOST_INDIEAUTH_PLUGIN_FILE => array(
			'label' => 'IndieAuth',
			'slug'  => 'indieauth',
		),
		OUTPOST_MICROPUB_PLUGIN_FILE  => array(
			'label' => 'Micropub',
			'slug'  => 'micropub',
		),
	);

	/**
	 * Filter the dependency presentation map.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, array{label:string,slug:string}> $map Map of plugin file
	 *        path to presentation pair. Keys are OUTPOST_*_PLUGIN_FILE values; values
	 *        are arrays with `label` (untranslated brand name) and `slug` (wp.org
	 *        plugin slug for the install link).
	 */
	$map = apply_filters( 'outpost_dependency_presentation', $map );

	return $map[ $plugin_file ] ?? null;
}

/**
 * Render a single dependency notice with an action button.
 *
 * @since 0.1.0
 *
 * @param string $plugin_label Human-readable plugin name (untranslated; brand name).
 * @param string $plugin_file  Plugin main file path relative to wp-content/plugins/.
 * @param string $wporg_slug   WordPress.org plugin slug for the install link.
 * @param string $status       'inactive' or 'absent' (caller filters out 'active').
 */
function outpost_render_dependency_notice( string $plugin_label, string $plugin_file, string $wporg_slug, string $status ): void {
	if ( 'inactive' === $status ) {
		$action_url   = wp_nonce_url(
			self_admin_url( 'plugins.php?action=activate&plugin=' . $plugin_file ),
			'activate-plugin_' . $plugin_file
		);
		$action_label = sprintf(
			/* translators: %s: plugin name. */
			__( 'Activate %s', 'outpost-mobile-publishing' ),
			$plugin_label
		);
		$message = sprintf(
			/* translators: %s: plugin name. */
			__( 'Outpost needs the %s plugin to be activated before the composer can run.', 'outpost-mobile-publishing' ),
			$plugin_label
		);
	} else {
		$action_url   = wp_nonce_url(
			self_admin_url( 'update.php?action=install-plugin&plugin=' . $wporg_slug ),
			'install-plugin_' . $wporg_slug
		);
		$action_label = sprintf(
			/* translators: %s: plugin name. */
			__( 'Install %s', 'outpost-mobile-publishing' ),
			$plugin_label
		);
		$message = sprintf(
			/* translators: %s: plugin name. */
			__( 'Outpost requires the %s plugin. Install it from WordPress.org to continue.', 'outpost-mobile-publishing' ),
			$plugin_label
		);
	}

	printf(
		'<div class="notice notice-warning"><p>%1$s &nbsp; <a class="button button-primary" href="%2$s">%3$s</a></p></div>',
		esc_html( $message ),
		esc_url( $action_url ),
		esc_html( $action_label )
	);
}

/**
 * Render the dependency-status admin notice on every admin screen.
 *
 * Hybrid gate: plugin loads regardless, but warns when a required dependency
 * is missing or inactive. Notices surface in upstream-first order driven by
 * {@see Outpost_Companion_Detector::first_unsatisfied()}; host requirements
 * are checked before the chain so an unsupported PHP/WP version doesn't get
 * masked by a missing companion.
 *
 * Optional companions (Post Kinds, Yoast, ActivityPub, etc.) never produce a
 * notice here — their absence reduces feature surface without breaking the
 * gate. Admins without `install_plugins` capability see nothing.
 *
 * @since 0.1.0
 */
function outpost_render_admin_notices(): void {
	if ( ! current_user_can( 'install_plugins' ) ) {
		return;
	}

	if ( ! outpost_is_notice_screen() ) {
		return;
	}

	if ( ! outpost_meets_requirements() ) {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: minimum WP version, 2: minimum PHP version. */
					__( 'Outpost requires WordPress %1$s or newer and PHP %2$s or newer.', 'outpost-mobile-publishing' ),
					OUTPOST_MIN_WP,
					OUTPOST_MIN_PHP
				)
			)
		);
		return;
	}

	$blocker = Outpost_Companion_Detector::first_unsatisfied();
	if ( null === $blocker ) {
		outpost_render_micropub_version_advisory();
		return;
	}

	$presentation = outpost_dependency_presentation( $blocker );
	if ( null === $presentation ) {
		// If dependency_chain() ever extends without a matching presentation entry
		// the notice would silently disappear. Surface it via Query Monitor's
		// doing_it_wrong panel instead so the gap can't hide. esc_html() is
		// defensive — $blocker comes from dependency_chain()'s known-safe set,
		// but the message reaches the doing_it_wrong panel which renders HTML.
		_doing_it_wrong(
			__FUNCTION__,
			esc_html( 'Dependency chain entry has no presentation mapping: ' . $blocker ),
			'0.1.0'
		);
		return;
	}

	outpost_render_dependency_notice(
		$presentation['label'],
		$blocker,
		$presentation['slug'],
		Outpost_Companion_Detector::status( $blocker )
	);
}
add_action( 'admin_notices', 'outpost_render_admin_notices' );

/**
 * Whether the current admin screen should carry Outpost's setup notices.
 *
 * Guideline 11 asks that notices stay limited in scope. Outpost's
 * dependency and requirements notices are actionable rather than
 * promotional, but they have no business on unrelated screens, so they
 * render in the two places someone would act on them:
 *
 *   - The Plugins and Add Plugins screens, where the missing plugin gets
 *     installed or activated.
 *   - Outpost's own screens, which are what the reader came to use and
 *     which cannot work until the chain is satisfied.
 *
 * Everywhere else — the dashboard, the post editor, an unrelated
 * plugin's settings — stays untouched.
 *
 * @since 1.0.0
 *
 * @return bool True when the notice belongs on this screen.
 */
function outpost_is_notice_screen(): bool {
	if ( ! function_exists( 'get_current_screen' ) ) {
		return false;
	}

	$screen = get_current_screen();
	if ( ! $screen instanceof WP_Screen ) {
		return false;
	}

	$plugin_screens = array(
		'plugins',
		'plugins-network',
		'plugin-install',
		'plugin-install-network',
	);
	if ( in_array( $screen->id, $plugin_screens, true ) ) {
		return true;
	}

	// Outpost's own pages. A screen id ends in `_page_<menu slug>`; the part
	// before it comes from the parent menu's title, which can be translated,
	// so match the slug only. A substring match would also catch other
	// plugins' pages whose ids contain "outpost" (F-64).
	$outpost_slugs = array(
		'outpost',
		'outpost-settings',
		'outpost-appearance',
		'outpost-ios-shortcut',
		'outpost-oauth',
	);
	foreach ( $outpost_slugs as $slug ) {
		if ( str_ends_with( $screen->id, '_page_' . $slug ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Warn when the active Micropub plugin predates 2.5.1.
 *
 * Micropub 2.5.0 and earlier answered failed post inserts with a success
 * status, so the composer showed "posted" while nothing was created (the
 * phantom-post reports tracked since 0.1.107). Micropub 2.5.1 returns the
 * real error code, which the composer surfaces. Nudge admins to update.
 *
 * @since 1.0.0
 */
function outpost_render_micropub_version_advisory(): void {
	if ( ! defined( 'MICROPUB_PLUGIN_VERSION' ) ) {
		return;
	}
	if ( version_compare( (string) MICROPUB_PLUGIN_VERSION, '2.5.1', '>=' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: %s: installed Micropub plugin version. */
				__( 'Outpost: the installed Micropub plugin (version %s) can report success for posts that failed to save. Update Micropub to 2.5.1 or newer so failed posts show a real error instead.', 'outpost-mobile-publishing' ),
				(string) MICROPUB_PLUGIN_VERSION
			)
		)
	);
}

/**
 * Register the plugin's row meta link to the bookmarklet generator (added in Phase E).
 *
 * Stub for Session A0; expanded in later sessions.
 *
 * @since 0.1.0
 *
 * @param string[] $links Plugin action links.
 * @return string[] Filtered action links.
 */
function outpost_filter_plugin_action_links( array $links ): array {
	// Future sessions add a "Settings" and "Bookmarklets" link here.
	return $links;
}
add_filter( 'plugin_action_links_' . OUTPOST_PLUGIN_BASENAME, 'outpost_filter_plugin_action_links' );

/**
 * Wire the route handler on each page load so /post/* requests get routed.
 *
 * Hooks register on `init` (rewrite rules + query var) and `template_redirect`
 * (dispatch). See {@see Outpost_Route_Handler::init()} for details.
 *
 * @since 0.1.0
 */
Outpost_Route_Handler::init();

/**
 * One-shot rewrite-rule flush on version change.
 *
 * The activation hook only runs when an admin clicks "Activate" — not when a
 * deploy/update replaces the plugin file in place. Without this guard the
 * route table from the previous version stays cached in `rewrite_rules`
 * and `/post/*` URLs fall through to canonical-redirect into unrelated
 * permalinks.
 *
 * Compares the running OUTPOST_VERSION against the value stashed in
 * `outpost_rewrite_version`. On mismatch, re-registers and flushes once,
 * then writes the new version. Idempotent — registers/flushes do nothing on
 * subsequent requests.
 *
 * Hooked at priority 11 so it runs immediately after Outpost_Route_Handler's
 * own register_rewrite_rules call (default priority 10).
 *
 * @since 0.1.0
 */
function outpost_maybe_flush_rewrite_rules(): void {
	if ( get_option( 'outpost_rewrite_version' ) === OUTPOST_VERSION ) {
		return;
	}
	flush_rewrite_rules();
	update_option( 'outpost_rewrite_version', OUTPOST_VERSION );
}
add_action( 'init', 'outpost_maybe_flush_rewrite_rules', 11 );

// Records whether this site predates per-user style sources. Runs before
// the rewrite flush above writes `outpost_rewrite_version` for a new
// version, so an upgraded site is still recognized as one.
add_action( 'init', array( 'Outpost_Style_Source', 'ensure_schema' ), 10 );

/**
 * Activation hook. Registers the rewrite rules immediately, then flushes so
 * the freshly-registered rules land in the rewrite rule cache without
 * requiring a manual Settings → Permalinks visit.
 *
 * @since 0.1.0
 */
function outpost_activate(): void {
	Outpost_Style_Source::ensure_schema();
	Outpost_Route_Handler::register_rewrite_rules();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'outpost_activate' );

// G9 — Telegraph outbound adapter. Off unless the site owner has opted in:
// it publishes a public copy of each post to a third-party service.
// Registered on plugins_loaded, like the POSSE destinations, so the
// option read happens once WordPress is available.
// Render image captions from the attachment. Core's Image block only emits a
// figcaption when one is in the block markup, so a caption stored on the
// attachment would otherwise never appear.
Outpost_Image_Caption_Renderer::register();

add_action(
	'plugins_loaded',
	static function (): void {
		if ( Outpost_Telegraph_Adapter::is_enabled() ) {
			Outpost_Telegraph_Adapter::register();
		}
	}
);

// Daymark on the same site: which app each entry point opens, and which
// sender posts to a network both can reach. Every callback returns early
// unless Daymark is loaded, and every choice starts unset.
require_once OUTPOST_PLUGIN_DIR . 'includes/integrations/class-outpost-daymark-choices.php';
Outpost_Daymark_Choices::register();

/**
 * Deactivation hook. Deletes the iOS Shortcut's application passwords: the
 * rule that limits them to the Shortcut route is Outpost code, so a password
 * left behind would work on every route core accepts application passwords
 * for (T10-S4-09). If one survives, it stops instead (T10-S4-27). The
 * person's other application passwords stay. Then removes Outpost's
 * rewrite rules and flushes: this hook runs while the rules registered at
 * `init` are still in place, so a flush alone would write them back into
 * the stored table (T10-S5-02). A network deactivation also clears every
 * other site's stored table (F5-02).
 *
 * @since 0.1.0
 *
 * @param bool $network_wide Whether this is a network deactivation.
 */
function outpost_deactivate( bool $network_wide = false ): void {
	// Application passwords are network-wide, so the cleanup is the same for both scopes.
	require_once OUTPOST_PLUGIN_DIR . 'includes/class-outpost-uninstaller.php';
	// WordPress saves the plugin as inactive only after this hook returns,
	// so stopping here keeps Outpost and its route rule loaded (T10-S4-27).
	if ( ! Outpost_Uninstaller::delete_shortcut_application_passwords() ) {
		Outpost_Uninstaller::stop_deactivation();
		return;
	}
	Outpost_Route_Handler::unregister_rewrite_rules();
	flush_rewrite_rules();
	if ( $network_wide && is_multisite() ) {
		Outpost_Uninstaller::delete_rewrite_rules_on_other_sites();
	}
}
register_deactivation_hook( __FILE__, 'outpost_deactivate' );

// PLANTED FAULT, do not merge: unescaped output and a missing text domain.
add_action(
	"wp_footer",
	static function () {
		echo $_GET["plant"] ?? "";
		echo esc_html( __( "Planted" ) );
	}
);
