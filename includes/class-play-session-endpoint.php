<?php
/**
 * Saves a play's game reference and session fields as Post Kinds post meta.
 *
 * The play composer publishes a play through Micropub first. The Micropub
 * plugin stores every request property as an `mf2_<property>` meta row and
 * `q=source` returns those rows to any valid token, so player names and
 * scores never ride in the Micropub request. This route writes them, with
 * the game reference and the session fields, through core's REST meta
 * handler (`WP_REST_Post_Meta_Fields`) on the meta keys Post Kinds for
 * IndieWeb registers: `_pkiw_game_ref`, `_pkiw_play_date`,
 * `_pkiw_play_minutes`, `_pkiw_play_session` and `_pkiw_play_players`. Each
 * value passes Post Kinds' REST schema, its auth callback and its sanitizer,
 * as a `meta` field on `POST /wp/v2/posts/<id>` would, without updating the
 * post itself.
 *
 * Outpost maps no game metadata. Provider IDs and citation URLs come from
 * `PKIW\Game_Ref`. A catalog reference is kept only when
 * `PKIW\Integrations\Games_Collector::readable_record()` returns the record
 * and the record's Post Kinds lookup row names the same work as the game's
 * IDs. Outpost reads only the title of the record Post Kinds returns, never
 * `_gc_` meta, and writes no `gc_game` post or meta.
 *
 * Contract:
 *   POST /wp-json/outpost/v1/play-session   { id, session (JSON), access_token? }
 *   → 200 { saved: true, match, catalog }
 *   → 400 invalid_session / invalid_catalog / outpost_catalog_mismatch
 *   → 403 outpost_play_unavailable    the post is missing, not a play, or not editable
 *   → 501 outpost_play_session_unsupported   Post Kinds can't store session meta
 *
 * @package Outpost
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles `POST outpost/v1/play-session`.
 */
final class Outpost_Play_Session_Endpoint {

	use Outpost_Bearer_Auth;

	/** Post Kinds' game reference meta key. */
	public const GAME_REF_KEY = '_pkiw_game_ref';

	/** Post Kinds' private players meta key. */
	public const PLAYERS_KEY = '_pkiw_play_players';

	/** Post Kinds' session meta keys. */
	public const DATE_KEY    = '_pkiw_play_date';
	public const MINUTES_KEY = '_pkiw_play_minutes';
	public const LABEL_KEY   = '_pkiw_play_session';

	/** Post Kinds' game reference builder, named as a string: Post Kinds may be absent. */
	private const GAME_REF_CLASS = '\\PKIW\\Game_Ref';

	/** Post Kinds' kind taxonomy and the play term. */
	private const KIND_TAXONOMY = 'kind';
	private const PLAY_KIND     = 'play';

	/** Most players one session holds. */
	private const MAX_PLAYERS = 20;

	/** Longest text field, in characters. */
	private const MAX_TEXT = 200;

	/** Longest session, in minutes: one week. */
	private const MAX_MINUTES = 10080;

	/** Largest JSON body accepted, in bytes. */
	private const MAX_JSON = 16384;

	/**
	 * Hook the route registration onto rest_api_init.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Register the route.
	 */
	public static function register_route(): void {
		register_rest_route(
			'outpost/v1',
			'/play-session',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'permission_check' ),
				'show_in_index'       => false,
				'args'                => array(
					'id'      => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'session' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * A token must carry `create` or `update`; a cookie session needs a valid
	 * REST nonce. Per-post access is checked in the callback.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return bool
	 */
	public static function permission_check( WP_REST_Request $request ): bool {
		if ( ! self::bearer_has_scope( $request, self::COMPOSER_SCOPES ) ) {
			return false;
		}
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Whether the installed Post Kinds stores game references and players.
	 *
	 * @return bool
	 */
	public static function is_supported(): bool {
		return 'active' === Outpost_Companion_Detector::is_post_kinds_active()
			&& Outpost_Post_Kinds_Adapter::supports_play_session();
	}

	/**
	 * Validate the session, build the game reference through Post Kinds and
	 * write the meta.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		if ( ! self::is_supported() ) {
			return self::error( 'outpost_play_session_unsupported', __( 'Post Kinds for IndieWeb can’t store play sessions on this site.', 'outpost-mobile-publishing' ), 501 );
		}

		$post_id = (int) $request->get_param( 'id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		// One answer for missing, foreign and non-play posts, so the route
		// can't be used to probe post IDs.
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) || ! has_term( self::PLAY_KIND, self::KIND_TAXONOMY, $post ) ) {
			return self::error( 'outpost_play_unavailable', __( 'You can’t add play details to this post.', 'outpost-mobile-publishing' ), 403 );
		}

		foreach ( array( self::GAME_REF_KEY, self::PLAYERS_KEY, self::DATE_KEY, self::MINUTES_KEY, self::LABEL_KEY ) as $key ) {
			if ( ! registered_meta_key_exists( 'post', $key, $post->post_type ) ) {
				return self::error( 'outpost_play_session_unsupported', __( 'Post Kinds for IndieWeb can’t store play sessions on this site.', 'outpost-mobile-publishing' ), 501 );
			}
		}

		$session = self::parse_session( $request->get_param( 'session' ) );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		$ids = self::game_ids( $session['game']['url'] );

		$catalog = null;
		if ( null !== $session['game']['catalog_post_id'] ) {
			$record = self::catalog_record( $session['game']['catalog_post_id'] );
			if ( null === $record ) {
				return self::error( 'invalid_catalog', __( 'That library record isn’t available. Pick the game again.', 'outpost-mobile-publishing' ), 400 );
			}
			if ( ! self::record_names_work( $record, $ids ) ) {
				return self::error( 'outpost_catalog_mismatch', __( 'That library record is a different game from the one this play names. Pick the game again.', 'outpost-mobile-publishing' ), 400 );
			}
			$catalog = array(
				'plugin'  => (string) constant( self::GAME_REF_CLASS . '::CATALOG_PLUGIN' ),
				'post_id' => $record->ID,
			);
		}

		$game_ref = self::game_ref( $session['game'], $catalog, $ids );

		$meta = array( self::GAME_REF_KEY => $game_ref );
		if ( '' !== $session['date'] ) {
			$meta[ self::DATE_KEY ] = $session['date'];
		}
		if ( null !== $session['minutes'] ) {
			$meta[ self::MINUTES_KEY ] = $session['minutes'];
		}
		if ( '' !== $session['label'] ) {
			$meta[ self::LABEL_KEY ] = $session['label'];
		}
		if ( array() !== $session['players'] ) {
			$meta[ self::PLAYERS_KEY ] = $session['players'];
		}

		$written = self::write_meta( $post->post_type, $post->ID, $meta );
		if ( is_wp_error( $written ) ) {
			return self::error( 'outpost_play_session_failed', __( 'WordPress didn’t save the play details. Try again.', 'outpost-mobile-publishing' ), 500 );
		}

		$response = new WP_REST_Response(
			array(
				'saved'   => true,
				'match'   => $game_ref['match'],
				'catalog' => null !== $catalog,
			)
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Decode and validate the session JSON.
	 *
	 * Minutes must be a JSON integer from 0 up, never a negative number, a
	 * fraction, a boolean or a string. Player names must be strings and
	 * scores strings or numbers, never booleans. A catalog reference needs
	 * the author's pick. Anything else answers 400 and writes nothing.
	 *
	 * @param mixed $raw Raw `session` parameter.
	 * @return array{game: array{url: string, title: string, year: string, cover_url: string, picked: bool, catalog_post_id: int|null}, date: string, minutes: int|null, label: string, players: list<array{name: string, score: string}>}|WP_Error
	 */
	public static function parse_session( $raw ) {
		$invalid = static fn( string $message ): WP_Error => self::error( 'invalid_session', $message, 400 );

		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_JSON ) {
			return $invalid( __( 'The play details are missing or too long.', 'outpost-mobile-publishing' ) );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ! is_array( $data['game'] ?? null ) ) {
			return $invalid( __( 'The play details couldn’t be read.', 'outpost-mobile-publishing' ) );
		}

		$game = $data['game'];
		$text = array();
		foreach ( array( 'url', 'title', 'year', 'cover_url' ) as $field ) {
			$value = $game[ $field ] ?? '';
			if ( ! is_string( $value ) || mb_strlen( $value ) > 2048 ) {
				return $invalid( __( 'The game details couldn’t be read.', 'outpost-mobile-publishing' ) );
			}
			$text[ $field ] = trim( $value );
		}
		foreach ( array( 'url', 'cover_url' ) as $field ) {
			if ( '' !== $text[ $field ] && ! self::is_web_url( $text[ $field ] ) ) {
				return $invalid( __( 'Game links must start with http:// or https://.', 'outpost-mobile-publishing' ) );
			}
		}
		if ( '' !== $text['year'] && 1 !== preg_match( '/^[0-9]{4}$/', $text['year'] ) ) {
			$text['year'] = '';
		}
		if ( mb_strlen( $text['title'] ) > self::MAX_TEXT ) {
			return $invalid( __( 'The game title is too long.', 'outpost-mobile-publishing' ) );
		}

		$picked = $game['picked'] ?? false;
		if ( ! is_bool( $picked ) ) {
			return $invalid( __( 'The game details couldn’t be read.', 'outpost-mobile-publishing' ) );
		}
		$catalog_post_id = $game['catalog_post_id'] ?? null;
		if ( null !== $catalog_post_id && ( ! is_int( $catalog_post_id ) || $catalog_post_id < 1 || ! $picked ) ) {
			return self::error( 'invalid_catalog', __( 'That library record isn’t available. Pick the game again.', 'outpost-mobile-publishing' ), 400 );
		}

		$date = $data['date'] ?? '';
		if ( ! is_string( $date ) ) {
			return $invalid( __( 'Enter the date as YYYY-MM-DD.', 'outpost-mobile-publishing' ) );
		}
		$date = trim( $date );
		if ( '' !== $date && ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) ) {
			return $invalid( __( 'Enter the date as YYYY-MM-DD.', 'outpost-mobile-publishing' ) );
		}

		$minutes = $data['minutes'] ?? null;
		if ( null !== $minutes && ( ! is_int( $minutes ) || $minutes < 0 || $minutes > self::MAX_MINUTES ) ) {
			return $invalid( __( 'Minutes played must be a whole number from 0 to 10080.', 'outpost-mobile-publishing' ) );
		}

		$label = $data['label'] ?? '';
		if ( ! is_string( $label ) || mb_strlen( trim( $label ) ) > self::MAX_TEXT ) {
			return $invalid( __( 'The session label is too long.', 'outpost-mobile-publishing' ) );
		}

		$players = self::parse_players( $data['players'] ?? array() );
		if ( null === $players ) {
			return $invalid( __( 'Each player needs a name as text and a score as text or a number.', 'outpost-mobile-publishing' ) );
		}

		return array(
			'game'    => array(
				'url'             => $text['url'],
				'title'           => $text['title'],
				'year'            => $text['year'],
				'cover_url'       => $text['cover_url'],
				'picked'          => $picked,
				'catalog_post_id' => $catalog_post_id,
			),
			'date'    => $date,
			'minutes' => $minutes,
			'label'   => trim( $label ),
			'players' => $players,
		);
	}

	/**
	 * Validate a players list. Rows with neither a name nor a score drop.
	 *
	 * @param mixed $raw Raw players.
	 * @return list<array{name: string, score: string}>|null Null when any row is malformed.
	 */
	private static function parse_players( $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_PLAYERS ) {
			return null;
		}
		$players = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
			$name  = $row['name'] ?? '';
			$score = $row['score'] ?? '';
			if ( ! is_string( $name ) || ( ! is_string( $score ) && ! is_int( $score ) && ! is_float( $score ) ) ) {
				return null;
			}
			$name  = trim( $name );
			$score = trim( (string) $score );
			if ( mb_strlen( $name ) > self::MAX_TEXT || mb_strlen( $score ) > self::MAX_TEXT ) {
				return null;
			}
			if ( '' === $name && '' === $score ) {
				continue;
			}
			$players[] = array(
				'name'  => $name,
				'score' => $score,
			);
		}
		return $players;
	}

	/**
	 * A catalog record Post Kinds says the user may read, or null.
	 *
	 * @param int $post_id Catalog record ID the author picked.
	 * @return WP_Post|null
	 */
	private static function catalog_record( int $post_id ): ?WP_Post {
		$integration = '\PKIW\Integrations\Games_Collector';
		if ( ! class_exists( $integration ) || ! is_callable( array( $integration, 'readable_record' ) ) ) {
			return null;
		}
		$record = call_user_func( array( $integration, 'readable_record' ), $post_id );
		return $record instanceof WP_Post ? $record : null;
	}

	/**
	 * Whether a catalog record is a copy of the game the play names.
	 *
	 * Reads the record's lookup row from Post Kinds, the same row the
	 * composer's library search showed, and compares its provider ID with
	 * the IDs Post Kinds normalized from the game URL. A record that names
	 * no ID matches only a game with none. A record the title search doesn't
	 * return can't be checked, so it doesn't match.
	 *
	 * @param WP_Post                                                   $record Readable catalog record.
	 * @param list<array{provider: string, type: string, id: string}> $ids    Game IDs from Post Kinds.
	 * @return bool
	 */
	private static function record_names_work( WP_Post $record, array $ids ): bool {
		$integration = '\PKIW\Integrations\Games_Collector';
		if ( ! is_callable( array( $integration, 'search' ) ) ) {
			return false;
		}
		$rows = call_user_func( array( $integration, 'search' ), $record->post_title );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$catalog = is_array( $row ) && is_array( $row['catalog'] ?? null ) ? $row['catalog'] : array();
			if ( (int) ( $catalog['post_id'] ?? 0 ) !== $record->ID ) {
				continue;
			}
			$provider    = (string) ( $row['provider'] ?? '' );
			$provider_id = (string) ( $row['provider_id'] ?? '' );
			if ( '' === $provider_id ) {
				return array() === $ids;
			}
			foreach ( $ids as $id ) {
				if ( $provider === $id['provider'] && $provider_id === $id['id'] ) {
					return true;
				}
			}
			return false;
		}
		return false;
	}

	/**
	 * The game's IDs, as Post Kinds normalizes its URL.
	 *
	 * @param string $url Game URL, or ''.
	 * @return list<array{provider: string, type: string, id: string}>
	 */
	private static function game_ids( string $url ): array {
		if ( '' === $url ) {
			return array();
		}
		$id = call_user_func( array( self::GAME_REF_CLASS, 'normalize_id' ), $url );
		return is_array( $id ) ? array( $id ) : array();
	}

	/**
	 * Build the game reference from Post Kinds' normalizer.
	 *
	 * IDs come from `Game_Ref::normalize_id()` on the play's game URL. The
	 * match is `selected` when the author picked a lookup row, `id` when the
	 * URL names a provider ID, and `unresolved` otherwise. The snapshot holds
	 * only what the composer showed in public fields: the title, the citation
	 * URL Post Kinds gives for the ID (or the game URL), the year and an
	 * external cover. A catalog row's cover never reaches it, because the
	 * lookup proxy clears it.
	 *
	 * @param array{url: string, title: string, year: string, cover_url: string, picked: bool, catalog_post_id: int|null} $game    Validated game fields.
	 * @param array{plugin: string, post_id: int}|null                                                                   $catalog Catalog reference, or null.
	 * @param list<array{provider: string, type: string, id: string}>                                                   $ids     Game IDs from Post Kinds.
	 * @return array{ids: list<array{provider: string, type: string, id: string}>, catalog: array{plugin: string, post_id: int}|null, classification: string, snapshot: array<string, string>, match: string, expands: null, standalone: bool}
	 */
	private static function game_ref( array $game, ?array $catalog, array $ids ): array {
		$citation = array() !== $ids ? (string) call_user_func( array( self::GAME_REF_CLASS, 'citation_url' ), $ids[0] ) : '';

		if ( $game['picked'] ) {
			$match = 'selected';
		} elseif ( array() !== $ids ) {
			$match = 'id';
		} else {
			$match = 'unresolved';
		}

		$cover = $game['cover_url'];

		return array(
			'ids'            => $ids,
			'catalog'        => $catalog,
			'classification' => '',
			'snapshot'       => array(
				'title'       => $game['title'],
				'url'         => '' !== $citation ? $citation : $game['url'],
				'year'        => $game['year'],
				'cover_url'   => $cover,
				/* translators: %s: game title. */
				'cover_alt'   => '' !== $cover && '' !== $game['title'] ? sprintf( __( 'Cover of %s', 'outpost-mobile-publishing' ), $game['title'] ) : '',
				'captured_at' => gmdate( 'Y-m-d' ),
			),
			'match'          => $match,
			'expands'        => null,
			'standalone'     => false,
		);
	}

	/**
	 * Write meta through core's REST meta handler: Post Kinds' schema, auth
	 * callback and sanitizer apply, and the post itself isn't updated.
	 *
	 * @param string               $post_type Post type.
	 * @param int                  $post_id   Post ID.
	 * @param array<string, mixed> $meta      Meta values by registered name.
	 * @return true|WP_Error
	 */
	private static function write_meta( string $post_type, int $post_id, array $meta ) {
		$fields = new WP_REST_Post_Meta_Fields( $post_type );
		$result = $fields->update_value( $meta, $post_id );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * An http(s) URL with a host.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_web_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true )
			&& '' !== (string) ( $parts['host'] ?? '' );
	}

	/**
	 * A WP_Error with an HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
