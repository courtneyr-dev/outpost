<?php
/**
 * Add a game to the Games Collector catalog, through Post Kinds.
 *
 * Outpost never writes a catalog record. Post Kinds for IndieWeb owns the
 * only `gc_game` writer (`PKIW\Integrations\Games_Collector_Writer`, added
 * in Post Kinds 1.11.0 under the Games Collector contract's decision 10).
 * This endpoint is the server side of the PWA's add-to-collection flow: it
 * checks the caller, then hands the request to that writer unchanged and
 * reports its answer. It maps no game metadata itself; the writer sanitizes
 * the `game_ref` with Post Kinds' own `Game_Ref`.
 *
 * Contract:
 *   POST /wp-json/outpost/v1/collection/status
 *   → 200 { available: true }
 *   → 200 { available: false, code, message }   a closed gate, explained
 *
 *   POST /wp-json/outpost/v1/collection
 *        { client_uuid, title, game_ref (JSON), facts[min_players|max_players|age|min_time|max_time]?, new_copy? }
 *   → 201 { status: "created",  postId }
 *   → 200 { status: "existing", postId }   the key's first record (a retry)
 *   → 200 { status: "match",    postId }   same BGG ID already in the catalog; nothing written
 *   → 400 invalid_client_uuid / invalid_game_ref / invalid_facts
 *   → 502 collection_facts_unavailable     Post Kinds' lookup didn't answer; nothing written
 *   → 501 post_kinds_inactive              Post Kinds, or its writer, is missing
 *   → 409 / 403 the writer's own error codes (gates, pkiw_catalog_busy)
 *
 * The client UUID is the idempotency key's source half (contract §1 rule 4).
 * The PWA makes it once, when the person confirms, and keeps it with a
 * queued request, so a double confirm or an offline replay sends the same
 * key and the writer returns its first record.
 *
 * Before any call to `create_draft()`, the endpoint checks the writer's
 * gates through `gate()`. A closed gate answers with the writer's reason and
 * nothing is sent to the writer's write path.
 *
 * Facts come from Post Kinds. When the game reference names a BoardGameGeek
 * ID (as Post Kinds' `Game_Ref::normalize_id()` reads it), the endpoint asks
 * Post Kinds' own `/lookup/game` route for that ID and passes the player
 * counts and play time it answers to the writer. Post Kinds' values win over
 * any the client sent. If that lookup fails, nothing is written and the
 * client may retry with the same UUID (`collection_facts_unavailable`, 502).
 * Post Kinds 1.11 (post-kinds #657) also answers `min_age`, `min_play_time`
 * and `max_play_time`. They become `age`, `min_time` and `max_time`, and the
 * writer builds `_gc_age` and `_gc_time` from them as Games Collector 2.0.0's
 * importer does (`45-60`, or `90` when the two match). A value of 0 is left
 * out: the writer can't store the importer's `0-60` or `45-0`. Without a
 * play-time minimum, `min_time` comes from `play_time`, as before.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Collection_Endpoint {

	use Outpost_Bearer_Auth;

	private const ROUTE_NAMESPACE = 'outpost/v1';
	private const ROUTE_PATH      = '/collection';
	private const STATUS_PATH     = '/collection/status';

	/** Post Kinds' catalog writer: the only `gc_game` write path. */
	private const WRITER = 'PKIW\\Integrations\\Games_Collector_Writer';

	/** Facts the writer accepts, by its own names. */
	private const FACTS = array( 'min_players', 'max_players', 'age', 'min_time', 'max_time' );

	/** Post Kinds' ID normalizer. */
	private const GAME_REF = 'PKIW\\Game_Ref';

	/** Post Kinds' game lookup route. */
	private const LOOKUP_ROUTE = '/post-kinds-indieweb/v1/lookup/game';

	/**
	 * Writer fact => the field Post Kinds' `/lookup/game` answers for a
	 * BoardGameGeek ID. Play time is read separately (`lookup_time()`).
	 */
	private const LOOKUP_FACTS = array(
		'min_players' => 'min_players',
		'max_players' => 'max_players',
		'age'         => 'min_age',
	);

	/**
	 * Facts the caller can't send once Post Kinds answered for a BGG ID: a
	 * value Post Kinds answered 0 for stays empty instead of taking the
	 * caller's (so BGG 45/0 never becomes `45-30`).
	 */
	private const LOOKUP_ONLY = array(
		'age'      => true,
		'min_time' => true,
		'max_time' => true,
	);

	/** Cap on the JSON `game_ref` field, in bytes. */
	private const GAME_REF_MAX_BYTES = 8192;

	/** Writer answers the endpoint passes on, with their HTTP status. */
	private const STATUSES = array(
		'created'  => 201,
		'existing' => 200,
		'match'    => 200,
	);

	/**
	 * Hook the route registration onto rest_api_init.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register both routes, kept out of the public route index.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::STATUS_PATH,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_status' ),
				'permission_callback' => array( self::class, 'check_permission' ),
				'show_in_index'       => false,
			)
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE_PATH,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_request' ),
				'permission_callback' => array( self::class, 'check_permission' ),
				'show_in_index'       => false,
				'args'                => array(
					'client_uuid' => array(
						'required' => true,
						'type'     => 'string',
					),
					'title'       => array(
						'required' => true,
						'type'     => 'string',
					),
					'game_ref'    => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for both routes.
	 *
	 * The credential comes first: a cookie session needs a valid REST nonce
	 * and a token needs the `create` or `update` scope (Outpost_Bearer_Auth).
	 * Then the `edit_posts` capability. The writer checks the `gc_game`
	 * type's own `create_posts` capability as one of its gates.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 * @return bool|WP_Error
	 */
	public static function check_permission( WP_REST_Request $request ) {
		$message = __( 'Adding a game to the collection requires an authenticated user.', 'outpost-mobile-publishing' );
		if ( ! self::bearer_has_scope( $request, self::COMPOSER_SCOPES ) ) {
			return new WP_Error(
				'rest_forbidden',
				$message,
				array( 'status' => current_user_can( 'edit_posts' ) ? 403 : 401 )
			);
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				$message,
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * Report whether a write could run now, and why not when it can't.
	 *
	 * Calls only the writer's `gate()`. Writes nothing.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_status( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		$closed = self::closed_gate();
		if ( null === $closed ) {
			return new WP_REST_Response( array( 'available' => true ), 200 );
		}
		return new WP_REST_Response(
			array(
				'available' => false,
				'code'      => $closed->get_error_code(),
				'message'   => $closed->get_error_message(),
			),
			200
		);
	}

	/**
	 * Validate the request, check the writer's gates, then call the writer.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_request( WP_REST_Request $request ) {
		$uuid = strtolower( trim( (string) $request->get_param( 'client_uuid' ) ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid ) ) {
			return new WP_Error(
				'invalid_client_uuid',
				__( 'The request needs the client UUID made when you confirmed.', 'outpost-mobile-publishing' ),
				array( 'status' => 400 )
			);
		}

		$game_ref = self::game_ref( $request->get_param( 'game_ref' ) );
		if ( null === $game_ref ) {
			return new WP_Error(
				'invalid_game_ref',
				__( 'The game reference is missing or isn\'t valid JSON.', 'outpost-mobile-publishing' ),
				array( 'status' => 400 )
			);
		}

		$facts = self::facts( $request->get_param( 'facts' ) );
		if ( null === $facts ) {
			return new WP_Error(
				'invalid_facts',
				__( 'Player counts, age and play time must be whole numbers.', 'outpost-mobile-publishing' ),
				array( 'status' => 400 )
			);
		}

		$closed = self::closed_gate();
		if ( null !== $closed ) {
			return $closed;
		}

		$looked_up = self::lookup_facts( $game_ref );
		if ( is_wp_error( $looked_up ) ) {
			return $looked_up;
		}
		if ( null !== $looked_up ) {
			$facts = array_merge( array_diff_key( $facts, self::LOOKUP_ONLY ), $looked_up );
		}

		$new_copy = in_array( $request->get_param( 'new_copy' ), array( true, 'true', '1', 1 ), true );

		$writer = self::WRITER;
		$result = $writer::create_draft(
			array(
				'source'   => $uuid,
				'game_ref' => $game_ref,
				'title'    => sanitize_text_field( (string) $request->get_param( 'title' ) ),
				'facts'    => $facts,
				'new_copy' => $new_copy,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$status  = is_array( $result ) ? ( $result['status'] ?? null ) : null;
		$post_id = is_array( $result ) ? ( $result['post_id'] ?? null ) : null;
		if ( ! is_string( $status ) || ! isset( self::STATUSES[ $status ] ) || ! is_int( $post_id ) || $post_id < 1 ) {
			return new WP_Error(
				'catalog_writer_error',
				__( 'Post Kinds answered in a form Outpost doesn\'t recognize. Nothing was confirmed.', 'outpost-mobile-publishing' ),
				array( 'status' => 502 )
			);
		}

		return new WP_REST_Response(
			array(
				'status' => $status,
				'postId' => $post_id,
			),
			self::STATUSES[ $status ]
		);
	}

	/**
	 * The writer's first closed gate, or Outpost's own reason when Post
	 * Kinds or its writer is missing. Null when every gate is open.
	 *
	 * @return WP_Error|null
	 */
	private static function closed_gate(): ?WP_Error {
		if ( ! class_exists( self::WRITER ) || ! is_callable( array( self::WRITER, 'gate' ) ) || ! is_callable( array( self::WRITER, 'create_draft' ) ) ) {
			return new WP_Error(
				'post_kinds_inactive',
				__( 'Adding games to the collection needs Post Kinds for IndieWeb 1.11 or later, active on this site.', 'outpost-mobile-publishing' ),
				array( 'status' => 501 )
			);
		}

		$writer = self::WRITER;
		$closed = $writer::gate();
		if ( $closed instanceof WP_Error ) {
			return $closed;
		}
		if ( null !== $closed ) {
			return new WP_Error(
				'catalog_writer_error',
				__( 'Post Kinds answered in a form Outpost doesn\'t recognize. Nothing was confirmed.', 'outpost-mobile-publishing' ),
				array( 'status' => 502 )
			);
		}
		return null;
	}

	/**
	 * The facts Post Kinds' game lookup holds for the reference's
	 * BoardGameGeek ID.
	 *
	 * Reads each `ids` entry through Post Kinds' `Game_Ref::normalize_id()`
	 * and takes the first `bgg` ID. Without Post Kinds' normalizer or a BGG
	 * ID there is nothing to look up, and the answer is null. Otherwise the
	 * ID goes to Post Kinds' `/lookup/game` route through `rest_do_request()`,
	 * as the current user; only whole numbers above zero are kept.
	 *
	 * @param array<string, mixed> $game_ref Decoded game reference.
	 * @return array<string, int>|WP_Error|null Facts by the writer's names, why Post Kinds didn't answer, or null without a lookup.
	 */
	private static function lookup_facts( array $game_ref ) {
		$bgg_id = self::bgg_id( $game_ref );
		if ( '' === $bgg_id ) {
			return null;
		}

		$inner = new WP_REST_Request( 'GET', self::LOOKUP_ROUTE );
		$inner->set_param( 'source', 'bgg' );
		$inner->set_param( 'id', $bgg_id );
		$response = rest_do_request( $inner );
		$data     = ( $response instanceof WP_REST_Response && $response->get_status() < 400 ) ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'collection_facts_unavailable',
				__( 'Post Kinds couldn\'t read this game\'s player counts and play time, so nothing was added.', 'outpost-mobile-publishing' ),
				array( 'status' => 502 )
			);
		}

		$facts = array();
		foreach ( self::LOOKUP_FACTS as $fact => $field ) {
			$value = self::lookup_number( $data, $field );
			if ( $value > 0 ) {
				$facts[ $fact ] = $value;
			}
		}
		return array_merge( $facts, self::lookup_time( $data ) );
	}

	/**
	 * The play time Post Kinds' lookup answered, by the writer's names.
	 *
	 * With a `min_play_time` above 0, it's `min_time`, plus `max_time` when
	 * `max_play_time` is above 0; the writer writes `min` when they match and
	 * `min-max` otherwise. Without one, `min_time` is `play_time`
	 * (BoardGameGeek's `playingtime`), the value Outpost sent before Post
	 * Kinds read the range.
	 *
	 * @param array<mixed> $data Post Kinds' lookup answer.
	 * @return array<string, int>
	 */
	private static function lookup_time( array $data ): array {
		$min = self::lookup_number( $data, 'min_play_time' );
		if ( $min < 1 ) {
			$play_time = self::lookup_number( $data, 'play_time' );
			return $play_time > 0 ? array( 'min_time' => $play_time ) : array();
		}
		$time = array( 'min_time' => $min );
		$max  = self::lookup_number( $data, 'max_play_time' );
		if ( $max > 0 ) {
			$time['max_time'] = $max;
		}
		return $time;
	}

	/**
	 * A whole number from 1 to 9999 in Post Kinds' lookup answer, or 0.
	 *
	 * @param array<mixed> $data  Post Kinds' lookup answer.
	 * @param string       $field Field name.
	 * @return int
	 */
	private static function lookup_number( array $data, string $field ): int {
		$value = $data[ $field ] ?? null;
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,4}$/', $value ) ) {
			$value = (int) $value;
		}
		return ( is_int( $value ) && $value > 0 && $value < 10000 ) ? $value : 0;
	}

	/**
	 * The first BoardGameGeek board game or expansion ID in the reference's
	 * `ids`, the types Post Kinds' writer stores as `_gc_bgg_id`, or ''.
	 *
	 * @param array<string, mixed> $game_ref Decoded game reference.
	 * @return string
	 */
	private static function bgg_id( array $game_ref ): string {
		if ( ! class_exists( self::GAME_REF ) || ! is_callable( array( self::GAME_REF, 'normalize_id' ) ) ) {
			return '';
		}
		$ids = $game_ref['ids'] ?? null;
		foreach ( is_array( $ids ) ? $ids : array() as $raw ) {
			$id = call_user_func( array( self::GAME_REF, 'normalize_id' ), $raw );
			if ( is_array( $id ) && 'bgg' === ( $id['provider'] ?? '' ) && in_array( $id['type'] ?? '', array( 'boardgame', 'boardgameexpansion' ), true ) && is_string( $id['id'] ?? null ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $id['id'] ) ) {
				return $id['id'];
			}
		}
		return '';
	}

	/**
	 * Decode the JSON `game_ref` field into an array, unchanged. The writer
	 * sanitizes it with Post Kinds' `Game_Ref`.
	 *
	 * @param mixed $raw Raw field.
	 * @return array<string, mixed>|null Null when missing, too large or not a JSON object.
	 */
	private static function game_ref( $raw ): ?array {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::GAME_REF_MAX_BYTES ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) && ! array_is_list( $decoded ) ? $decoded : null;
	}

	/**
	 * Keep the facts the writer accepts, as whole numbers. Empty values are
	 * left out; other keys are dropped.
	 *
	 * @param mixed $raw Raw `facts` field: an array of the writer's fact names.
	 * @return array<string, int>|null Null when a known fact isn't a whole number.
	 */
	private static function facts( $raw ): ?array {
		if ( null === $raw || '' === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$facts = array();
		foreach ( self::FACTS as $name ) {
			$value = $raw[ $name ] ?? '';
			if ( '' === $value ) {
				continue;
			}
			if ( is_int( $value ) ) {
				$value = (string) $value;
			}
			if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]{1,4}$/', $value ) ) {
				return null;
			}
			if ( (int) $value > 0 ) {
				$facts[ $name ] = (int) $value;
			}
		}
		return $facts;
	}
}
