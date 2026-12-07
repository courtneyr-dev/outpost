<?php
/**
 * Composer-config REST endpoint.
 *
 * Phase C5. The "More" pull-out in the PWA composer needs to know which
 * companion plugins are active so it can show or hide optional fields
 * (Post Format selector, Yoast focus keyphrase, XFN, Accessibility
 * Checker integration). This endpoint is the single client-side query
 * the composer makes on first load to discover that surface area.
 *
 * Returns:
 *
 *   {
 *     "companions": {
 *       "post-kinds":            "active" | "inactive" | "absent",
 *       "post-formats":          "active" | "inactive" | "absent",
 *       "rss-chat-routing":      "active" | "inactive" | "absent",
 *       "xfn":                   "active" | "inactive" | "absent",
 *       "syndication-links":     "active" | "inactive" | "absent",
 *       "yoast":                 "active" | "inactive" | "absent",
 *       "activitypub":           "active" | "inactive" | "absent",
 *       "accessibility-checker": "active" | "inactive" | "absent"
 *     },
 *     "postFormats": ["aside", "gallery", "image", ...] | null,
 *     "xfnRels": ["friend", "met", "colleague", ...],
 *     "existingCategories": [{"slug": "tech", "name": "Tech"}, ...],
 *     "existingTags": [{"slug": "indieweb", "name": "IndieWeb"}, ...],
 *     "siteSettings": {
 *       "bridgyAutoSuggest": true,
 *       "defaultPostVariant": "article",
 *       "defaultCategories": ["Activity"],
 *       "defaultTags": ["indieweb"]
 *     }
 *   }
 *
 * `defaultCategories` / `defaultTags` are the names the composer
 * pre-selects in More options (Outpost > Settings > Composer defaults).
 *
 * `postFormats` is null when Post Formats for Block Themes is absent —
 * the client uses null to hide the format selector entirely. When the
 * plugin is active, the array reflects what `get_theme_support()`
 * reports (so a theme that opted into a subset only surfaces those).
 *
 * `xfnRels` is the canonical XFN value list per
 * https://gmpg.org/xfn/11 — it ships independent of the XFN plugin
 * because the values are spec, not plugin-defined. The XFN plugin's
 * presence only gates *whether* the picker UI shows.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Composer_Config_Endpoint {

	use Outpost_Bearer_Auth;

	private const ROUTE_NAMESPACE = 'outpost/v1';
	private const ROUTE_PATH      = '/composer-config';

	/** Per-user rate limit (requests per minute). 600/min (10/sec
	 * sustained) covers normal composer use + heavy debug-refresh
	 * cycles + share-target intake reloads while still blocking
	 * pathological abuse. The earlier limits (60, 300) were too
	 * tight for active development. */
	private const RATE_LIMIT_PER_MINUTE = 600;

	/** Default Post Format list when get_theme_support gives us no specifics. */
	private const ALL_POST_FORMATS = array(
		'aside',
		'gallery',
		'link',
		'image',
		'quote',
		'status',
		'video',
		'audio',
		'chat',
	);

	/**
	 * Default Bridgy host map. Maps a Reply / Like / Repost / Bookmark
	 * target URL's host to the matching Bridgy publish endpoint, so the
	 * composer can auto-suggest the right syndication chip when the
	 * user pastes a silo URL.
	 *
	 * Extensible via the `outpost_bridgy_host_map` filter. Filter
	 * callers add hosts (e.g. their own Mastodon instance) by appending
	 * to the returned array.
	 *
	 * @var array<string, array{name: string, uid: string}>
	 */
	private const DEFAULT_BRIDGY_HOST_MAP = array(
		'twitter.com'     => array(
			'name' => 'Twitter (via Bridgy)',
			'uid'  => 'https://brid.gy/publish/twitter',
		),
		'x.com'           => array(
			'name' => 'X (via Bridgy)',
			'uid'  => 'https://brid.gy/publish/twitter',
		),
		'mastodon.social' => array(
			'name' => 'Mastodon (via Bridgy Fed)',
			'uid'  => 'https://fed.brid.gy/',
		),
		'mas.to'          => array(
			'name' => 'Mastodon (via Bridgy Fed)',
			'uid'  => 'https://fed.brid.gy/',
		),
		'fosstodon.org'   => array(
			'name' => 'Mastodon (via Bridgy Fed)',
			'uid'  => 'https://fed.brid.gy/',
		),
		'mastodon.online' => array(
			'name' => 'Mastodon (via Bridgy Fed)',
			'uid'  => 'https://fed.brid.gy/',
		),
		'indieweb.social' => array(
			'name' => 'Mastodon (via Bridgy Fed)',
			'uid'  => 'https://fed.brid.gy/',
		),
		'github.com'      => array(
			'name' => 'GitHub (via Bridgy)',
			'uid'  => 'https://brid.gy/publish/github',
		),
		'bsky.app'        => array(
			'name' => 'Bluesky (via Bridgy)',
			'uid'  => 'https://bsky.brid.gy/',
		),
	);

	/** XFN spec relationships. Source: https://gmpg.org/xfn/11. */
	private const XFN_RELS = array(
		// Friendship (mutually exclusive within the family).
		'contact',
		'acquaintance',
		'friend',
		// Physical (mutually exclusive).
		'met',
		// Professional.
		'co-worker',
		'colleague',
		// Geographical (mutually exclusive).
		'co-resident',
		'neighbor',
		// Family.
		'child',
		'parent',
		'sibling',
		'spouse',
		'kin',
		// Romantic.
		'muse',
		'crush',
		'date',
		'sweetheart',
		// Identity.
		'me',
	);

	/**
	 * Hook the route registration onto rest_api_init.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Register the REST route.
	 *
	 * `show_in_index => false` keeps the endpoint out of the public
	 * /wp-json/ index per the AI Engine CVE-2025-11749 vulnerability
	 * class — we don't want unauthenticated visitors learning which
	 * companion plugins this site has installed.
	 */
	public static function register_route(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE_PATH,
			array(
				'methods'             => 'GET, POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'permission_check' ),
				'show_in_index'       => false,
			)
		);
	}

	/**
	 * Permission check for the composer-config endpoint.
	 *
	 * Requires the `edit_posts` capability — the same gate every other
	 * composer-serving Outpost route uses. The payload aggregates
	 * companion-plugin enumeration + taxonomy terms + Bridgy host map
	 * + composer settings; individually each maps to information a
	 * logged-in user could dig up, but the aggregate makes
	 * plugin-version reconnaissance trivial, so neither anonymous
	 * visitors nor logged-in users below `edit_posts` (Subscribers)
	 * may read it. An earlier build fell back to `is_user_logged_in()`
	 * here; the wp.org plugin review (2026-08) flagged that fallback
	 * and it is deliberately gone — do not reintroduce it.
	 *
	 * The IndieAuth plugin's REST middleware translates
	 * `Authorization: Bearer` headers into a current user before this
	 * runs, so the capability check covers cookie and bearer auth
	 * alike; a bare unvalidated bearer header never resolves a user
	 * and never passes.
	 *
	 * The `outpost_composer_config_permission` filter can only restrict
	 * access: it runs after the credential and `edit_posts` checks pass,
	 * so it can't open the route to anonymous requests.
	 *
	 * @return bool
	 */
	public static function permission_check( WP_REST_Request $request ): bool {
		// WordPress has already resolved the user: IndieAuth's
		// determine_current_user callback validates a bearer token from the
		// Authorization header or a form-encoded `access_token` field. A
		// token-authenticated request needs no wp-admin cookie, so it never
		// meets the cookie/nonce CSRF check the 1.0.4 fix closed.
		// Read-only: aggregates companion-plugin status + taxonomy terms +
		// settings, writes nothing but a rate-limit transient. It serves
		// the composer, so a token needs `create` or `update` (F-56).
		// Credential first, and it fails early: a cookie session without a
		// valid REST nonce, or a token without an accepted scope, is refused
		// here, before the capability check. No filter can change this.
		if ( ! self::bearer_has_scope( $request, self::COMPOSER_SCOPES ) ) {
			return false;
		}
		// Capability second, unfiltered: a request without `edit_posts`,
		// anonymous ones included, is refused before the site filter runs.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		/**
		 * Filters whether a request may read or write the composer config.
		 *
		 * This filter can only restrict access. It runs after the credential
		 * check and the `edit_posts` check have both passed, and its value
		 * starts at true, so returning false denies the request while no
		 * return value admits a request those checks refused. Before 1.0.28 a
		 * site could return true here to open the route to anonymous
		 * requests; that no longer works.
		 *
		 * @param bool            $allow   True: the request passed both checks.
		 * @param WP_REST_Request $request Current REST request.
		 */
		return (bool) apply_filters( 'outpost_composer_config_permission', true, $request );
	}

	/**
	 * Per-user rate limit check. Returns true if the user is over
	 * quota; the handler responds 429 in that case.
	 *
	 * Transient-keyed by user ID — same pattern as the preview
	 * endpoint. Uses a fixed-1-minute window (no sliding window) which
	 * is good enough for this use case and cheap.
	 */
	private static function is_rate_limited(): bool {
		// Prefer user-id keying when available (logged-in user); fall
		// back to IP-keying for anonymous requests. IP-keying isn't
		// perfect (NAT, shared proxies) but it bounds the abuse window.
		$user_id = get_current_user_id();
		if ( $user_id ) {
			$key = 'outpost_config_rl_u_' . (string) $user_id;
		} else {
			$ip  = self::client_ip();
			$key = 'outpost_config_rl_a_' . md5( $ip );
		}
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT_PER_MINUTE ) {
			return true;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return false;
	}

	/**
	 * Best-effort client IP for rate-limiting anonymous requests.
	 *
	 * REMOTE_ADDR is the canonical truth at the PHP layer because the web
	 * server sets it from the actual TCP connection. CDN-injected headers
	 * (CF-Connecting-IP, X-Forwarded-For) are user-controllable on any host
	 * not actually behind the CDN — accepting them by default would let an
	 * attacker spoof a different source IP per request and sidestep the
	 * rate limiter.
	 *
	 * Sites legitimately behind Cloudflare or a trusted proxy can opt in by
	 * defining `OUTPOST_TRUST_FORWARDED_HEADERS` in wp-config.php.
	 */
	private static function client_ip(): string {
		$default = isset( $_SERVER['REMOTE_ADDR'] )
			? Outpost_Request_Headers::server_string( 'REMOTE_ADDR' )
			: 'unknown';

		$trust_proxy = defined( 'OUTPOST_TRUST_FORWARDED_HEADERS' )
			&& OUTPOST_TRUST_FORWARDED_HEADERS;
		if ( ! $trust_proxy ) {
			return $default;
		}

		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			return Outpost_Request_Headers::server_string( 'HTTP_CF_CONNECTING_IP' );
		}
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$forwarded = Outpost_Request_Headers::server_string( 'HTTP_X_FORWARDED_FOR' );
			$first     = trim( explode( ',', $forwarded )[0] );
			if ( '' !== $first ) {
				return $first;
			}
		}
		return $default;
	}

	/**
	 * Build the config response.
	 */
	public static function handle(): WP_REST_Response {
		if ( self::is_rate_limited() ) {
			$response = new WP_REST_Response(
				array(
					'code'       => 'rate_limited',
					'message'    => 'Too many requests. Try again in a moment.',
					'retryAfter' => MINUTE_IN_SECONDS,
				),
				429
			);
			$response->header( 'Retry-After', (string) MINUTE_IN_SECONDS );
			return $response;
		}

		$response = new WP_REST_Response( self::build_payload(), 200 );
		// Composer-config is per-user (term lists, companion status). Forbid
		// edge caches (GoDaddy / Varnish / nginx FastCGI) from serving one
		// user's response to another. Bearer auth already makes the response
		// per-request, but explicit headers cost nothing.
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		return $response;
	}

	/**
	 * Build the composer configuration payload without touching rate limits.
	 *
	 * @return array{
	 *     companions: array<string, string>,
	 *     draftEndpoint: string|null,
	 *     recentDrafts: bool,
	 *     mediaLibraryUrl: string|null,
	 *     postKinds: array{comics: bool},
	 *     postFormats: array<int, string>|null,
	 *     xfnRels: array<int, string>,
	 *     existingCategories: array<int, array{slug: string, name: string}>,
	 *     existingTags: array<int, array{slug: string, name: string}>,
	 *     bridgyHostMap: array<string, array{name: string, uid: string}>,
	 *     siteSettings: array{
	 *         bridgyAutoSuggest: bool,
	 *         defaultPostVariant: string,
	 *         defaultCategories: array<int, string>,
	 *         defaultTags: array<int, string>
	 *     }
	 * }
	 */
	public static function build_payload(): array {
		$companions = array(
			'post-kinds'            => Outpost_Companion_Detector::is_post_kinds_active(),
			'post-formats'          => Outpost_Companion_Detector::is_post_formats_active(),
			'xfn'                   => Outpost_Companion_Detector::is_xfn_active(),
			'syndication-links'     => Outpost_Companion_Detector::is_syndication_links_active(),
			'yoast'                 => Outpost_Companion_Detector::is_yoast_active(),
			'activitypub'           => Outpost_Companion_Detector::is_activitypub_active(),
			'accessibility-checker' => Outpost_Companion_Detector::is_accessibility_checker_active(),
			'rss-chat-routing'      => Outpost_Companion_Detector::is_rss_chat_routing_active(),
		);

		$post_formats = self::resolve_post_formats( $companions['post-formats'] );
		$play_session = 'active' === $companions['post-kinds'] && Outpost_Post_Kinds_Adapter::supports_play_session();

		/**
		 * Filter the Bridgy host → publish-endpoint map.
		 *
		 * Allows themes / site-config plugins to add hosts (e.g. a
		 * specific Mastodon instance) without forking Outpost.
		 *
		 * @param array<string, array{name: string, uid: string}> $map Default host map.
		 */
		$bridgy_map = apply_filters( 'outpost_bridgy_host_map', self::DEFAULT_BRIDGY_HOST_MAP );

		$settings_payload = class_exists( 'Outpost_Settings' )
			? Outpost_Settings::get()
			: array();

		return array(
			'companions'         => $companions,
			'recentDrafts'       => true,
			'draftEndpoint'      => defined( 'MICROPUB_PLUGIN_VERSION' ) ? Outpost_Micropub_Bridges::draft_endpoint() : null,
			'mediaLibraryUrl'    => current_user_can( 'upload_files' ) ? admin_url( 'upload.php?mode=grid' ) : null,
			'postKinds'          => array(
				'comics'      => 'active' === $companions['post-kinds'] && Outpost_Post_Kinds_Adapter::supports_comics(),
				'playSession' => $play_session,
				'gameLibrary' => $play_session && Outpost_Media_Lookup_Endpoint::catalog_source_available(),
			),
			'postFormats'        => $post_formats,
			'xfnRels'            => self::XFN_RELS,
			'existingCategories' => self::list_terms( 'category' ),
			'existingTags'       => self::list_terms( 'post_tag' ),
			'bridgyHostMap'      => is_array( $bridgy_map ) ? $bridgy_map : self::DEFAULT_BRIDGY_HOST_MAP,
			'siteSettings'       => array(
				'bridgyAutoSuggest'  => ! empty( $settings_payload['bridgy_auto_suggest'] ),
				'defaultPostVariant' => isset( $settings_payload['default_post_variant'] )
					? (string) $settings_payload['default_post_variant']
					: 'article',
				'defaultCategories'  => class_exists( 'Outpost_Settings' ) ? Outpost_Settings::default_category_names() : array(),
				'defaultTags'        => class_exists( 'Outpost_Settings' ) ? Outpost_Settings::default_tag_names() : array(),
			),
		);
	}

	/**
	 * Read existing terms for a taxonomy as a flat list of {slug, name}.
	 *
	 * Capped at 200 entries. `hide_empty => false` so terms that exist
	 * but haven't been used yet still surface as suggestions — on a
	 * fresh site or one with reorganized content, the user shouldn't
	 * have to retype categories/tags that already exist.
	 *
	 * Returns the empty array when the taxonomy isn't registered or the
	 * lookup errors — callers treat that as "no suggestions" rather than
	 * a failure mode.
	 *
	 * @param string $taxonomy 'category' or 'post_tag'.
	 * @return array<int, array{slug: string, name: string}>
	 */
	private static function list_terms( string $taxonomy ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 200,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[] = array(
					'slug' => (string) $term->slug,
					'name' => (string) $term->name,
				);
			}
		}
		return $out;
	}

	/**
	 * Resolve which post formats are available.
	 *
	 * Returns null when Post Formats for Block Themes is absent —
	 * client uses that to hide the format selector entirely. When
	 * present, returns whatever the active theme declared via
	 * `add_theme_support( 'post-formats', [...] )`, falling back to
	 * the spec's full list when the theme didn't restrict.
	 *
	 * @param string $status One of 'active', 'inactive', 'absent'.
	 * @return string[]|null Format slugs, or null when format selector
	 *                       should be hidden.
	 */
	private static function resolve_post_formats( string $status ): ?array {
		if ( 'active' !== $status ) {
			return null;
		}

		$support = get_theme_support( 'post-formats' );
		if ( is_array( $support ) && isset( $support[0] ) && is_array( $support[0] ) ) {
			$declared = array_values( array_filter( $support[0], 'is_string' ) );
			if ( ! empty( $declared ) ) {
				return $declared;
			}
		}

		return self::ALL_POST_FORMATS;
	}
}
