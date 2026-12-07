<?php
/**
 * Media metadata lookup proxy.
 *
 * The Doing composer modes (Watch, Read, Listen, Jam, Play, Game, Checkin)
 * can pre-fill title / cover / creator / year from Post Kinds for IndieWeb's
 * lookup APIs — the same data source behind Post Kinds' "Fetch from TMDB"
 * button, surfaced inside Outpost's PWA for every media kind.
 *
 * Post Kinds exposes `/post-kinds-indieweb/v1/lookup/{video,book,music,game,
 * venue}` (permission: `current_user_can('edit_posts')`). Outpost does NOT
 * call those routes directly from the browser: managed-WP hosts (GoDaddy's
 * Apache) strip the `Authorization` header, so a bearer-in-header request from
 * the PWA authenticates as anonymous and the lookup 403s. Instead this
 * endpoint is a same-site proxy — the PWA sends the bearer in the request
 * body (Micropub-spec compliant, the same pattern `Outpost_Preview_Endpoint`
 * uses), and Outpost dispatches to Post Kinds internally via `rest_do_request`
 * so the call is server-side and same-site.
 *
 * Contract:
 *   POST /wp-json/outpost/v1/lookup   { kind, q, type?, source?, id?, access_token? }
 *   → 200 { results: [ {title,cover,creator,year,external_id,url}, … ],
 *           kind, notConfigured: bool }
 *   → 501 post_kinds_inactive   when Post Kinds isn't active
 *   → 400 invalid_kind / invalid_query
 *   → 400 invalid_source / invalid_type / invalid_id (game lookups, below)
 *
 * Game lookups (kind `play` or `game`) forward `source`, `type` and `id` to
 * Post Kinds' `/lookup/game` only while that route accepts `source=local`,
 * which Post Kinds adds when Games Collector is active. Otherwise those
 * parameters are ignored and the request runs as before. With a valid `id`,
 * `q` may be empty. Rows from `source=local` are catalog records: each keeps
 * the six fields above with `cover`, `external_id` and `url` empty, plus
 * `source: "local"`, `catalog: {plugin, post_id}`, `provider` and
 * `provider_id`, as Post Kinds returned them. Outpost never reads catalog
 * posts itself; a record Post Kinds doesn't return never appears here.
 *   → 429 rate_limited
 *   → 401 unauthorized          (incl. inner-dispatch 401/403 — the GoDaddy
 *                                bearer-in-body case that never reached WP)
 *
 * The `notConfigured` flag is the graceful "this provider needs an API key in
 * Post Kinds → API Connections" signal (music / book / game / venue only
 * return results once their keys are set). It is NOT an error — the client
 * surfaces it as a friendly hint.
 *
 * Permission callback requires `edit_posts` after the shared bearer-auth
 * trait resolves the (header or body) token, with `show_in_index => false`.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Media_Lookup_Endpoint {

	use Outpost_Bearer_Auth;

	private const ROUTE_NAMESPACE = 'outpost/v1';
	private const ROUTE_PATH      = '/lookup';

	/** Post Kinds for IndieWeb REST namespace we proxy to. */
	private const PKIW_NAMESPACE = 'post-kinds-indieweb/v1';

	/** Per-caller rate limit (requests per minute). Matches the preview
	 * endpoint — the inner Post Kinds calls hit third-party APIs (TMDB, etc.)
	 * with their own quotas, so a modest cap protects both. */
	private const RATE_LIMIT_PER_MINUTE = 30;

	/** Min/max query length. Post Kinds providers reject empty or pathological
	 * queries; filtering at the edge gives cleaner errors. */
	private const QUERY_MIN_LENGTH = 2;
	private const QUERY_MAX_LENGTH = 200;

	/** Cap on normalized rows returned to the client. */
	private const MAX_RESULTS = 10;

	/** Content types Post Kinds' video lookup accepts for the `type` param. */
	private const VIDEO_TYPES = array( 'movie', 'tv', 'multi' );

	/** Post Kinds' catalog lookup source, present while Games Collector is active. */
	private const CATALOG_SOURCE = 'local';

	/** The catalog plugin a local row's reference must name. */
	private const CATALOG_PLUGIN = 'games-collector';

	/**
	 * Hook the route registration onto rest_api_init.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Register the REST route.
	 *
	 * `show_in_index => false` keeps the endpoint out of `/wp-json/`'s public
	 * route index (the AI Engine CVE-2025-11749 reconnaissance class).
	 */
	public static function register_route(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE_PATH,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_request' ),
				'permission_callback' => array( self::class, 'check_permission' ),
				'show_in_index'       => false,
				'args'                => array(
					'kind' => array(
						'required' => true,
						'type'     => 'string',
					),
					'q'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'type' => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Permission callback. Requires the edit_posts capability, with a filter
	 * override for site admins who want to lock it down.
	 *
	 * WordPress resolves the user before this runs: IndieAuth validates a
	 * token from the Authorization header or a form-encoded `access_token`
	 * field (the PWA sends both, for hosts that strip the header). This
	 * callback checks that user and the token's scope; it never resolves or
	 * switches users. An earlier build hooked a global
	 * `determine_current_user` filter scoped by `strpos()` on REQUEST_URI,
	 * which reinjected the token on any route whose URI merely contained the
	 * lookup path (pre-1.0.4 audit, route-resolution class).
	 *
	 * @return bool|WP_Error
	 */
	public static function check_permission( WP_REST_Request $request ) {
		// Read-only: proxies a metadata lookup, writes nothing. It serves
		// the composer, so a token needs `create` or `update` (F-56).
		$message = __( 'Outpost media lookup requires an authenticated user.', 'outpost-mobile-publishing' );
		// Credential first, and it fails early: a cookie session without a
		// valid REST nonce, or a token without an accepted scope, is refused
		// here, before the capability check. No filter can change this.
		if ( ! self::bearer_has_scope( $request, self::COMPOSER_SCOPES ) ) {
			// See Outpost_Preview_Endpoint::check_permission() for the
			// 401-vs-403 rationale.
			return new WP_Error(
				'rest_forbidden',
				$message,
				array( 'status' => current_user_can( 'edit_posts' ) ? 403 : 401 )
			);
		}
		// Capability second, unfiltered: a request without `edit_posts`,
		// anonymous ones included, is refused before the site filter runs.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				$message,
				array( 'status' => 401 )
			);
		}
		/**
		 * Filters whether a request may use the media-lookup endpoint.
		 *
		 * This filter can only restrict access. It runs after the credential
		 * check and the `edit_posts` check have both passed, and its value
		 * starts at true, so returning false denies the request while no
		 * return value admits a request those checks refused.
		 *
		 * @param bool            $allow   True: the request passed both checks.
		 * @param WP_REST_Request $request Current REST request.
		 */
		$allow = (bool) apply_filters( 'outpost_media_lookup_permission', true, $request );
		if ( ! $allow ) {
			return new WP_Error(
				'rest_forbidden',
				$message,
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * Handle the lookup request: validate, gate on Post Kinds, rate-limit,
	 * dispatch internally to Post Kinds, normalize, return.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_request( WP_REST_Request $request ) {
		$kind  = sanitize_key( (string) $request->get_param( 'kind' ) );
		$query = sanitize_text_field( (string) $request->get_param( 'q' ) );
		$query = trim( $query );

		$catalog = self::catalog_params( $request, $kind );
		if ( is_wp_error( $catalog ) ) {
			return $catalog;
		}

		$length = strlen( $query );
		if ( ! isset( $catalog['id'] ) && ( $length < self::QUERY_MIN_LENGTH || $length > self::QUERY_MAX_LENGTH ) ) {
			return new WP_Error(
				'invalid_query',
				sprintf(
					/* translators: 1: minimum length, 2: maximum length */
					__( 'Search query must be between %1$d and %2$d characters.', 'outpost-mobile-publishing' ),
					self::QUERY_MIN_LENGTH,
					self::QUERY_MAX_LENGTH
				),
				array( 'status' => 400 )
			);
		}

		$category = self::category_for_kind( $kind );
		if ( null === $category ) {
			return new WP_Error(
				'invalid_kind',
				__( 'Unknown lookup kind.', 'outpost-mobile-publishing' ),
				array( 'status' => 400 )
			);
		}

		// Gate on Post Kinds. Returns a clean 501 BEFORE any inner dispatch
		// so the client can render an "install Post Kinds" hint.
		if ( 'active' !== Outpost_Companion_Detector::is_post_kinds_active() ) {
			return new WP_Error(
				'post_kinds_inactive',
				__( 'Post Kinds for IndieWeb must be active to look up media.', 'outpost-mobile-publishing' ),
				array( 'status' => 501 )
			);
		}

		$rate_limit = self::check_rate_limit();
		if ( is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		$inner = new WP_REST_Request( 'GET', '/' . self::PKIW_NAMESPACE . '/lookup/' . $category );
		$inner->set_param( 'q', $query );
		if ( 'video' === $category ) {
			$type_raw = sanitize_key( (string) $request->get_param( 'type' ) );
			$inner->set_param( 'type', in_array( $type_raw, self::VIDEO_TYPES, true ) ? $type_raw : 'movie' );
		}
		foreach ( $catalog as $key => $value ) {
			$inner->set_param( $key, $value );
		}
		$local = self::CATALOG_SOURCE === ( $catalog['source'] ?? '' );

		$response = rest_do_request( $inner );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'lookup_failed',
				__( 'The metadata lookup service could not be reached.', 'outpost-mobile-publishing' ),
				array( 'status' => 502 )
			);
		}

		$status = (int) $response->get_status();
		$data   = $response->get_data();

		// Inner 401/403 is the GoDaddy bearer-in-body case: the token rode in
		// the body, IndieAuth never saw it, the internal dispatch authenticated
		// as anonymous and Post Kinds' edit_posts gate rejected it. Surface as
		// 401 so the client prompts a re-auth.
		if ( 401 === $status || 403 === $status ) {
			return new WP_Error(
				'unauthorized',
				__( 'The lookup was not authorized. Sign out and back in to refresh your token.', 'outpost-mobile-publishing' ),
				array( 'status' => 401 )
			);
		}

		if ( $status >= 400 ) {
			$code = ( is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ) ? $data['code'] : '';
			// Provider not configured (missing API key) — graceful, not an error.
			if ( str_ends_with( $code, '_not_configured' ) ) {
				return self::success_response( $kind, array(), true );
			}
			// No match — return empty results rather than an error.
			if ( 404 === $status ) {
				return self::success_response( $kind, array(), false );
			}
			return new WP_Error(
				'lookup_failed',
				__( 'The metadata lookup service returned an error.', 'outpost-mobile-publishing' ),
				array( 'status' => 502 )
			);
		}

		$results = array();
		foreach ( self::extract_rows( $data ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$normalized = $local ? self::catalog_row( $row ) : self::normalize_row( $row );
			if ( null === $normalized ) {
				continue;
			}
			$results[] = $normalized;
			if ( count( $results ) >= self::MAX_RESULTS ) {
				break;
			}
		}

		return self::success_response( $kind, $results, false );
	}

	/**
	 * Build the success response envelope.
	 *
	 * @param string                              $kind          Requested kind.
	 * @param array<int, array<string, mixed>>    $results       Normalized rows.
	 * @param bool                                $not_configured Provider needs an API key.
	 * @return WP_REST_Response
	 */
	private static function success_response( string $kind, array $results, bool $not_configured ) {
		return rest_ensure_response(
			array(
				'results'       => $results,
				'kind'          => $kind,
				'notConfigured' => $not_configured,
			)
		);
	}

	/**
	 * Validate the catalog parameters a game lookup forwards to Post Kinds.
	 *
	 * Returns an empty array, so nothing new is forwarded, unless the request
	 * carries `source`, `type` or `id`, its kind maps to the `game` category,
	 * Post Kinds is active and its `/lookup/game` route accepts
	 * `source=local`. Values are checked against that route's own enums, so
	 * Outpost never forwards a value Post Kinds would refuse.
	 *
	 * @param WP_REST_Request $request Outer lookup request.
	 * @param string          $kind    Sanitized composer kind.
	 * @return array<string, string>|WP_Error Parameters to forward, or a 400.
	 */
	private static function catalog_params( WP_REST_Request $request, string $kind ) {
		$source_raw = $request->get_param( 'source' );
		$type_raw   = $request->get_param( 'type' );
		$id_raw     = $request->get_param( 'id' );
		if ( null === $source_raw && null === $type_raw && null === $id_raw ) {
			return array();
		}
		if ( 'game' !== self::category_for_kind( $kind ) || 'active' !== Outpost_Companion_Detector::is_post_kinds_active() ) {
			return array();
		}

		$args    = self::pkiw_game_args();
		$sources = $args['source']['enum'] ?? null;
		if ( ! is_array( $sources ) || ! in_array( self::CATALOG_SOURCE, $sources, true ) ) {
			return array();
		}

		$params = array();

		if ( null !== $source_raw && '' !== $source_raw ) {
			$source = is_string( $source_raw ) ? sanitize_key( $source_raw ) : '';
			if ( ! in_array( $source, $sources, true ) ) {
				return self::invalid_param( 'invalid_source', __( 'Unknown game lookup source.', 'outpost-mobile-publishing' ) );
			}
			$params['source'] = $source;
		}

		if ( null !== $type_raw && '' !== $type_raw ) {
			$types = $args['type']['enum'] ?? null;
			$type  = is_string( $type_raw ) ? sanitize_key( $type_raw ) : '';
			if ( ! is_array( $types ) || ! in_array( $type, $types, true ) ) {
				return self::invalid_param( 'invalid_type', __( 'Unknown game type.', 'outpost-mobile-publishing' ) );
			}
			$params['type'] = $type;
		}

		if ( null !== $id_raw && '' !== $id_raw && isset( $args['id'] ) ) {
			$id = ( is_string( $id_raw ) || is_int( $id_raw ) ) ? sanitize_text_field( (string) $id_raw ) : '';
			// A catalog record is a post ID; a provider ID is a short token.
			$pattern = self::CATALOG_SOURCE === ( $params['source'] ?? '' )
				? '/^[1-9][0-9]{0,18}$/'
				: '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';
			if ( 1 !== preg_match( $pattern, $id ) ) {
				return self::invalid_param( 'invalid_id', __( 'Invalid game ID.', 'outpost-mobile-publishing' ) );
			}
			$params['id'] = $id;
		}

		return $params;
	}

	/**
	 * Build a 400 error for a refused lookup parameter.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated message.
	 * @return WP_Error
	 */
	private static function invalid_param( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}

	/**
	 * Whether Post Kinds' game lookup searches the site's own library.
	 *
	 * True when Post Kinds is active and its `/lookup/game` route accepts
	 * `source=local` (the Games Collector integration, post-kinds-for-indieweb
	 * `f7ac7f78`). The play composer shows "Search my library" only then.
	 *
	 * @return bool
	 */
	public static function catalog_source_available(): bool {
		if ( 'active' !== Outpost_Companion_Detector::is_post_kinds_active() ) {
			return false;
		}
		$sources = self::pkiw_game_args()['source']['enum'] ?? null;
		return is_array( $sources ) && in_array( self::CATALOG_SOURCE, $sources, true );
	}

	/**
	 * Arguments Post Kinds registered for `GET /lookup/game`, or an empty
	 * array when the route or the REST server isn't there.
	 *
	 * Reads the route table rather than Post Kinds' classes, so the check
	 * matches what Post Kinds validates the inner request against.
	 *
	 * @return array<string, mixed>
	 */
	private static function pkiw_game_args(): array {
		$server = function_exists( 'rest_get_server' ) ? rest_get_server() : null;
		if ( ! $server instanceof WP_REST_Server ) {
			return array();
		}
		$routes   = $server->get_routes( self::PKIW_NAMESPACE );
		$handlers = $routes[ '/' . self::PKIW_NAMESPACE . '/lookup/game' ] ?? null;
		if ( ! is_array( $handlers ) ) {
			return array();
		}
		foreach ( $handlers as $handler ) {
			if ( is_array( $handler ) && ! empty( $handler['methods']['GET'] ) && isset( $handler['args'] ) && is_array( $handler['args'] ) ) {
				return $handler['args'];
			}
		}
		return array();
	}

	/**
	 * Label a `source=local` row as a catalog record, or drop it.
	 *
	 * Keeps a row only when Post Kinds labeled it `source: local` with a
	 * Games Collector reference to a positive post ID. Clears `cover` and
	 * `url`, so no catalog image or catalog URL leaves through the proxy,
	 * and `external_id`, because a catalog post ID isn't a provider ID.
	 * `provider` and `provider_id` pass through as Post Kinds sent them.
	 *
	 * @param array<string, mixed> $row Post Kinds local row.
	 * @return array<string, mixed>|null
	 */
	private static function catalog_row( array $row ): ?array {
		$ref = $row['catalog'] ?? null;
		if ( self::CATALOG_SOURCE !== ( $row['source'] ?? null ) || ! is_array( $ref ) || self::CATALOG_PLUGIN !== ( $ref['plugin'] ?? null ) ) {
			return null;
		}
		$post_id = $ref['post_id'] ?? null;
		if ( is_string( $post_id ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $post_id ) ) {
			$post_id = (int) $post_id;
		}
		if ( ! is_int( $post_id ) || $post_id < 1 ) {
			return null;
		}

		$out                = self::normalize_row( $row );
		$out['cover']       = '';
		$out['external_id'] = '';
		$out['url']         = '';
		$out['source']      = self::CATALOG_SOURCE;
		$out['catalog']     = array(
			'plugin'  => self::CATALOG_PLUGIN,
			'post_id' => $post_id,
		);
		$out['provider']    = self::first_string( $row, array( 'provider' ) );
		$out['provider_id'] = self::first_string( $row, array( 'provider_id' ) );
		return $out;
	}

	/**
	 * Map a composer kind (or a Post Kinds category alias) to the Post Kinds
	 * lookup category. Filterable so sites can add kinds (e.g. a recipe
	 * companion) without editing core.
	 */
	private static function category_for_kind( string $kind ): ?string {
		$map = self::kind_map();
		return ( '' !== $kind && isset( $map[ $kind ] ) && is_string( $map[ $kind ] ) ) ? $map[ $kind ] : null;
	}

	/**
	 * The kind → Post Kinds category map. Keys include both the composer
	 * variant names (watch/read/listen/jam/play/game/checkin) and the Post
	 * Kinds category names (video/book/music/game/venue), so either vocabulary
	 * resolves. `game` is deliberately both a variant and a category — it maps
	 * to `game` either way.
	 *
	 * @return array<string, string>
	 */
	private static function kind_map(): array {
		$map = array(
			'watch'   => 'video',
			'video'   => 'video',
			'read'    => 'book',
			'book'    => 'book',
			'listen'  => 'music',
			'jam'     => 'music',
			'music'   => 'music',
			'play'    => 'game',
			'game'    => 'game',
			'checkin' => 'venue',
			'venue'   => 'venue',
		);
		/**
		 * Filter the kind → Post Kinds lookup category map.
		 *
		 * @param array<string, string> $map Kind slug → PKIW category.
		 */
		$filtered = apply_filters( 'outpost_media_lookup_kind_map', $map );
		return is_array( $filtered ) ? $filtered : $map;
	}

	/**
	 * Per-caller rate limit. Authenticated callers key on user id; bearer-only
	 * callers key on IP.
	 *
	 * @return true|WP_Error
	 */
	private static function check_rate_limit() {
		$is_authed = is_user_logged_in();
		$key       = $is_authed
			? 'outpost_lookup_rl_u_' . get_current_user_id()
			: 'outpost_lookup_rl_ip_' . md5( self::client_ip() );

		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT_PER_MINUTE ) {
			return new WP_Error(
				'rate_limited',
				__( 'Too many lookups. Try again in a minute.', 'outpost-mobile-publishing' ),
				array(
					'status'     => 429,
					'retryAfter' => 60,
				)
			);
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Resolve the client IP for rate-limit keying. Defaults to REMOTE_ADDR
	 * (the only value the web server sets and an attacker can't forge).
	 */
	private static function client_ip(): string {
		return Outpost_Request_Headers::server_string( 'REMOTE_ADDR', '0.0.0.0' );
	}

	/**
	 * Coerce a Post Kinds lookup response into a flat list of row arrays.
	 *
	 * Providers return a bare list of rows; a few wrap them under `results`;
	 * a direct-id lookup can return a single associative row. Handle all three.
	 *
	 * @param mixed $data
	 * @return array<int, array<string, mixed>>
	 */
	private static function extract_rows( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}
		if ( array_key_exists( 'results', $data ) && is_array( $data['results'] ) ) {
			$data = $data['results'];
		}
		if ( array_is_list( $data ) ) {
			return array_values( array_filter( $data, 'is_array' ) );
		}
		// A non-empty associative array here is a single row (e.g. a direct-id
		// lookup) — wrap it. Empty arrays are lists, so they never reach here.
		return array( $data );
	}

	/**
	 * Normalize one provider row to the stable client shape. Providers differ
	 * (TMDB `title/poster/year/tmdb_id`, OpenLibrary `title/author/cover/
	 * first_publish_year`, MusicBrainz `title/artist/id/date`, Foursquare
	 * `name/…`), so each field maps a union of candidate keys.
	 *
	 * The adapter is declarative — values pass through as-is (no HTML
	 * decoding or truncation); the composer inputs and `esc_*` at render
	 * handle sanitization.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, string>
	 */
	private static function normalize_row( array $row ): array {
		return array(
			'title'       => self::first_string( $row, array( 'title', 'name', 'track', 'album', 'display_name' ) ),
			'cover'       => self::first_string( $row, array( 'cover', 'poster', 'image', 'thumbnail', 'photo', 'cover_url', 'album_art' ) ),
			'creator'     => self::first_creator( $row, array( 'creator', 'author', 'authors', 'artist', 'artists', 'director', 'directors', 'byline' ) ),
			'year'        => self::first_year( $row, array( 'year', 'first_publish_year', 'release_date', 'first_air_date', 'date', 'first_publish_date', 'published' ) ),
			'external_id' => self::first_string( $row, array( 'external_id', 'tmdb_id', 'id', 'mbid', 'key', 'bgg_id', 'rawg_id', 'guid', 'fsq_id' ) ),
			'url'         => self::first_string( $row, array( 'url', 'link', 'permalink', 'external_url', 'uri' ) ),
		);
	}

	/**
	 * First candidate key whose scalar value is non-empty, as a string.
	 *
	 * @param array<string, mixed> $row
	 * @param array<int, string>   $keys
	 */
	private static function first_string( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( ! isset( $row[ $key ] ) ) {
				continue;
			}
			$value = $row[ $key ];
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
			if ( is_int( $value ) || is_float( $value ) ) {
				return (string) $value;
			}
		}
		return '';
	}

	/**
	 * First candidate key resolving to a non-empty creator string. Handles a
	 * plain string, a list of strings, and a list of `{name}` objects.
	 *
	 * @param array<string, mixed> $row
	 * @param array<int, string>   $keys
	 */
	private static function first_creator( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( ! isset( $row[ $key ] ) ) {
				continue;
			}
			$resolved = self::creator_to_string( $row[ $key ] );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}
		return '';
	}

	/**
	 * @param mixed $value
	 */
	private static function creator_to_string( $value ): string {
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		if ( is_array( $value ) ) {
			$names = array();
			foreach ( $value as $item ) {
				if ( is_string( $item ) && '' !== trim( $item ) ) {
					$names[] = trim( $item );
				} elseif ( is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) && '' !== trim( $item['name'] ) ) {
					$names[] = trim( $item['name'] );
				}
			}
			// A single associative `{name}` (not a list of them).
			if ( empty( $names ) && isset( $value['name'] ) && is_string( $value['name'] ) ) {
				return trim( $value['name'] );
			}
			return implode( ', ', $names );
		}
		return '';
	}

	/**
	 * First candidate key resolving to a 4-digit year.
	 *
	 * @param array<string, mixed> $row
	 * @param array<int, string>   $keys
	 */
	private static function first_year( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( ! isset( $row[ $key ] ) ) {
				continue;
			}
			$value = $row[ $key ];
			if ( is_int( $value ) ) {
				$value = (string) $value;
			}
			if ( is_string( $value ) && 1 === preg_match( '/\b(\d{4})\b/', $value, $matches ) ) {
				return $matches[1];
			}
		}
		return '';
	}
}
