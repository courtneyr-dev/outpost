<?php
/**
 * Plugin Name: Post Kinds for IndieWeb (Outpost e2e double)
 * Description: Test double for the Post Kinds classes and routes Outpost's game flows call. Loaded only by the e2e wp-env site in CI; it never makes or reads a gc_game post.
 * Version: 0.0.0-e2e
 * Requires PHP: 8.2
 *
 * The game-flow end-to-end runs (tests/e2e/game-flows*.spec.ts) need Post
 * Kinds for IndieWeb active, with its Games Collector writer, its game
 * lookup route and its `_pkiw_` meta registered. This file stands in for
 * that plugin with the Games Collector contract's synthetic fixtures
 * (IDs from 9000001, CONTRACT.md section 9), so the browser runs reach
 * Outpost's real PHP endpoints and no request leaves the site.
 *
 * - `\PKIW\Game_Ref` reads BoardGameGeek and RPGGeek URLs for fixture IDs
 *   only. It is written for these tests and copies no Post Kinds code.
 * - `\PKIW\Integrations\Games_Collector_Writer` keeps its drafts and every
 *   call in the `outpost_e2e_pkiw_writer` option, so a retry in a later
 *   HTTP request finds the first draft (rule 4, FX-K1). It records draft
 *   IDs only; it writes no post.
 * - `GET /post-kinds-indieweb/v1/lookup/game` answers from the fixture
 *   table for title searches, `source=bgg&id=` and `source=local`.
 * - Like Post Kinds' Micropub_Content_Builder, an empty Micropub `content`
 *   gets a short card citing the kind's URL, so kind-only posts (a wish)
 *   aren't refused by WordPress as empty.
 * - Any outbound request to a game provider is refused and recorded in the
 *   `outpost_e2e_blocked_requests` option, which the specs read back.
 *
 * @package Outpost\Tests
 */

declare(strict_types=1);

namespace PKIW {

	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	/**
	 * Fixture works (CONTRACT section 9, FX-W1 to FX-W5).
	 */
	final class E2E_Fixtures {

		/**
		 * Work ID => fixture row. `url` is the share or lookup URL.
		 *
		 * @var array<string, array<string, mixed>>
		 */
		public const WORKS = array(
			'9000001' => array(
				'provider' => 'bgg',
				'type'     => 'boardgame',
				'title'    => 'Harbor Lights',
				'year'     => '1998',
				'url'      => 'https://boardgamegeek.com/boardgame/9000001/harbor-lights',
				'facts'    => array(
					'min_players' => 2,
					'max_players' => 4,
					'play_time'   => 45,
				),
			),
			'9000002' => array(
				'provider' => 'bgg',
				'type'     => 'boardgame',
				'title'    => 'Harbor Lights',
				'year'     => '2021',
				'url'      => 'https://boardgamegeek.com/boardgame/9000002/harbor-lights',
				'facts'    => array(
					'min_players' => 1,
					'max_players' => 5,
					'play_time'   => 90,
				),
			),
			'9000003' => array(
				'provider' => 'bgg',
				'type'     => 'boardgameexpansion',
				'title'    => 'Harbor Lights: Storm Season',
				'year'     => '2000',
				'url'      => 'https://boardgamegeek.com/boardgameexpansion/9000003/harbor-lights-storm-season',
				'facts'    => array(),
			),
			'9000004' => array(
				'provider' => 'bgg',
				'type'     => 'boardgameexpansion',
				'title'    => 'Harbor Lights: Lone Keeper',
				'year'     => '',
				'url'      => 'https://boardgamegeek.com/boardgameexpansion/9000004/harbor-lights-lone-keeper',
				'facts'    => array(),
			),
			'9000005' => array(
				'provider' => 'rpggeek',
				'type'     => 'rpgitem',
				'title'    => 'Lantern Wardens Core Rulebook',
				'year'     => '',
				'url'      => 'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook',
				'facts'    => array(),
			),
		);

		/**
		 * Published catalog records: FX-C1 holds FX-W1, FX-C3 holds FX-W2.
		 *
		 * @var array<int, array{0: string, 1: string}>
		 */
		public const RECORDS = array(
			9000101 => array( 'Harbor Lights', '9000001' ),
			9000103 => array( 'Harbor Lights', '9000002' ),
		);

		/** First draft ID the writer hands out. */
		public const FIRST_DRAFT_ID = 9000201;

		/** Option holding the writer's drafts and calls. */
		public const WRITER_OPTION = 'outpost_e2e_pkiw_writer';

		/** Option holding refused outbound requests. */
		public const BLOCKED_OPTION = 'outpost_e2e_blocked_requests';

		/** Hosts no test request may reach. */
		public const BLOCKED_HOSTS = array( 'boardgamegeek.com', 'rpggeek.com', 'api.rawg.io', 'store.steampowered.com', 'api.igdb.com' );
	}

	/**
	 * Game reference reader for fixture URLs.
	 */
	final class Game_Ref {

		public const META_KEY       = '_pkiw_game_ref';
		public const CATALOG_PLUGIN = 'games-collector';

		/**
		 * The `{provider, type, id}` a fixture game URL names, or null.
		 *
		 * @param mixed $input A game URL.
		 * @return array{provider: string, type: string, id: string}|null
		 */
		public static function normalize_id( mixed $input ): ?array {
			if ( ! is_string( $input ) ) {
				return null;
			}
			if ( 1 !== preg_match( '#^https?://(?:www\.)?(boardgamegeek|rpggeek)\.com/(boardgame|boardgameexpansion|rpgitem)/(\d+)(?:/[a-z0-9-]*)?/?$#', trim( $input ), $m ) ) {
				return null;
			}
			$work = E2E_Fixtures::WORKS[ $m[3] ] ?? null;
			if ( null === $work ) {
				return null;
			}
			// The Geek sites share item IDs: an rpgitem page names an RPGGeek item on either host.
			$provider = 'rpgitem' === $m[2] ? 'rpggeek' : 'bgg';
			if ( $provider !== $work['provider'] || $m[2] !== $work['type'] ) {
				return null;
			}
			return array(
				'provider' => $provider,
				'type'     => $m[2],
				'id'       => $m[3],
			);
		}

		/**
		 * Canonical citation URL for an ID triple.
		 *
		 * @param array<string, string> $id ID triple.
		 * @return string
		 */
		public static function citation_url( array $id ): string {
			return match ( $id['provider'] ?? '' ) {
				'bgg'     => 'https://boardgamegeek.com/' . $id['type'] . '/' . $id['id'],
				'rpggeek' => 'https://rpggeek.com/rpgitem/' . $id['id'],
				default   => '',
			};
		}
	}

	/**
	 * Play session constants.
	 */
	final class Play_Session {

		public const PLAYERS_KEY = '_pkiw_play_players';
	}
}

namespace PKIW\Integrations {

	use PKIW\E2E_Fixtures;
	use PKIW\Game_Ref;

	/**
	 * Read side of the Games Collector integration, from the fixture records.
	 */
	final class Games_Collector {

		/**
		 * A readable catalog record, as an in-memory post. Nothing is stored.
		 *
		 * @param int $post_id Catalog post ID.
		 * @return \WP_Post|null
		 */
		public static function readable_record( int $post_id ): ?\WP_Post {
			$record = E2E_Fixtures::RECORDS[ $post_id ] ?? null;
			if ( null === $record ) {
				return null;
			}
			return new \WP_Post(
				(object) array(
					'ID'          => $post_id,
					'post_title'  => $record[0],
					'post_type'   => 'gc_game',
					'post_status' => 'publish',
				)
			);
		}

		/**
		 * Library rows for a title, one per record.
		 *
		 * @param string $title Title to match, case-insensitively.
		 * @return list<array<string, mixed>>
		 */
		public static function search( string $title ): array {
			$rows = array();
			foreach ( E2E_Fixtures::RECORDS as $post_id => $record ) {
				if ( '' === $title || false === stripos( $record[0], trim( $title ) ) ) {
					continue;
				}
				$rows[] = self::row( $post_id );
			}
			return $rows;
		}

		/**
		 * The lookup row for one record.
		 *
		 * @param int $post_id Catalog post ID.
		 * @return array<string, mixed>
		 */
		public static function row( int $post_id ): array {
			$record = E2E_Fixtures::RECORDS[ $post_id ];
			$work   = E2E_Fixtures::WORKS[ $record[1] ] ?? array();
			return array(
				'id'          => $post_id,
				'title'       => $record[0],
				'year'        => (string) ( $work['year'] ?? '' ),
				'source'      => 'local',
				'provider'    => '' === $record[1] ? '' : 'bgg',
				'provider_id' => $record[1],
				'catalog'     => array(
					'plugin'  => Game_Ref::CATALOG_PLUGIN,
					'post_id' => $post_id,
				),
			);
		}
	}

	/**
	 * The catalog writer, with state kept across requests in an option.
	 */
	final class Games_Collector_Writer {

		/**
		 * Null while every gate is open.
		 *
		 * @return \WP_Error|null
		 */
		public static function gate(): ?\WP_Error {
			return null;
		}

		/**
		 * Create a draft record, return the key's first draft, or report a match.
		 *
		 * @param array<string, mixed> $args { source, game_ref, title, facts, new_copy }.
		 * @return array{status: string, post_id: int}
		 */
		public static function create_draft( array $args ): array {
			$state  = self::state();
			$source = (string) ( $args['source'] ?? '' );
			$ids    = is_array( $args['game_ref']['ids'] ?? null ) ? $args['game_ref']['ids'] : array();
			$id     = null;
			foreach ( $ids as $raw ) {
				$id = Game_Ref::normalize_id( $raw );
				if ( null !== $id ) {
					break;
				}
			}
			$work = null === $id ? 'title:' . strtolower( (string) ( $args['title'] ?? '' ) ) : $id['provider'] . ':' . $id['type'] . ':' . $id['id'];
			$key  = $source . '|' . $work;

			if ( isset( $state['drafts'][ $key ] ) ) {
				$result = array(
					'status'  => 'existing',
					'post_id' => (int) $state['drafts'][ $key ],
				);
			} else {
				$held = null;
				if ( null !== $id && 'bgg' === $id['provider'] && empty( $args['new_copy'] ) ) {
					foreach ( E2E_Fixtures::RECORDS as $post_id => $record ) {
						if ( $record[1] === $id['id'] ) {
							$held = $post_id;
							break;
						}
					}
				}
				if ( null !== $held ) {
					$result = array(
						'status'  => 'match',
						'post_id' => $held,
					);
				} else {
					$post_id                  = E2E_Fixtures::FIRST_DRAFT_ID + count( $state['drafts'] );
					$state['drafts'][ $key ] = $post_id;
					$result                   = array(
						'status'  => 'created',
						'post_id' => $post_id,
					);
				}
			}

			$state['calls'][] = array(
				'source'   => $source,
				'work'     => $work,
				'title'    => (string) ( $args['title'] ?? '' ),
				'facts'    => is_array( $args['facts'] ?? null ) ? $args['facts'] : array(),
				'new_copy' => ! empty( $args['new_copy'] ),
				'status'   => $result['status'],
				'post_id'  => $result['post_id'],
			);
			update_option( E2E_Fixtures::WRITER_OPTION, $state, false );
			return $result;
		}

		/**
		 * The stored drafts and calls.
		 *
		 * @return array{drafts: array<string, int>, calls: list<array<string, mixed>>}
		 */
		private static function state(): array {
			$state = get_option( E2E_Fixtures::WRITER_OPTION );
			return array(
				'drafts' => is_array( $state['drafts'] ?? null ) ? $state['drafts'] : array(),
				'calls'  => is_array( $state['calls'] ?? null ) ? $state['calls'] : array(),
			);
		}
	}
}

namespace {

	use PKIW\E2E_Fixtures;
	use PKIW\Integrations\Games_Collector;

	if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
		return;
	}

	add_action( 'init', 'outpost_e2e_pkiw_register', 5 );
	add_action( 'rest_api_init', 'outpost_e2e_pkiw_routes' );
	add_action( 'after_micropub', 'outpost_e2e_pkiw_assign_kind', 30, 2 );
	add_filter( 'micropub_post_content', 'outpost_e2e_pkiw_fill_empty_content', 20, 2 );
	add_filter( 'pre_http_request', 'outpost_e2e_block_providers', 1, 3 );

	/**
	 * Register the `kind` taxonomy and the `_pkiw_` meta Outpost writes.
	 */
	function outpost_e2e_pkiw_register(): void {
		if ( ! taxonomy_exists( 'kind' ) ) {
			register_taxonomy(
				'kind',
				'post',
				array(
					'public'       => true,
					'show_in_rest' => true,
					'label'        => 'Kinds',
				)
			);
		}

		$id_triple = array(
			'type'       => 'object',
			'properties' => array(
				'provider' => array( 'type' => 'string' ),
				'type'     => array( 'type' => 'string' ),
				'id'       => array( 'type' => 'string' ),
			),
		);
		$auth      = static fn( $allowed, $meta_key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id );

		register_post_meta(
			'post',
			'_pkiw_game_ref',
			array(
				'type'          => 'object',
				'single'        => true,
				'auth_callback' => $auth,
				'show_in_rest'  => array(
					'schema' => array(
						'type'       => 'object',
						'properties' => array(
							'ids'            => array(
								'type'  => 'array',
								'items' => $id_triple,
							),
							'catalog'        => array(
								'type'       => array( 'object', 'null' ),
								'properties' => array(
									'plugin'  => array( 'type' => 'string' ),
									'post_id' => array( 'type' => 'integer' ),
								),
							),
							'classification' => array( 'type' => 'string' ),
							'snapshot'       => array(
								'type'       => 'object',
								'properties' => array(
									'title'       => array( 'type' => 'string' ),
									'url'         => array( 'type' => 'string' ),
									'year'        => array( 'type' => 'string' ),
									'cover_url'   => array( 'type' => 'string' ),
									'cover_alt'   => array( 'type' => 'string' ),
									'captured_at' => array( 'type' => 'string' ),
								),
							),
							'match'          => array( 'type' => 'string' ),
							'expands'        => array_merge( $id_triple, array( 'type' => array( 'object', 'null' ) ) ),
							'standalone'     => array( 'type' => 'boolean' ),
						),
					),
				),
			)
		);
		register_post_meta(
			'post',
			'_pkiw_play_players',
			array(
				'type'          => 'array',
				'single'        => true,
				'auth_callback' => $auth,
				'show_in_rest'  => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'  => array( 'type' => 'string' ),
								'score' => array( 'type' => 'string' ),
							),
						),
					),
				),
			)
		);
		foreach ( array(
			'_pkiw_play_date'    => 'string',
			'_pkiw_play_minutes' => 'integer',
			'_pkiw_play_session' => 'string',
		) as $key => $type ) {
			register_post_meta(
				'post',
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'auth_callback' => $auth,
					'show_in_rest'  => true,
				)
			);
		}
	}

	/**
	 * Assign the kind term on a Micropub create, as Post Kinds does at priority 30.
	 *
	 * @param mixed $input Micropub input.
	 * @param mixed $args  Post arguments, with `ID`.
	 */
	function outpost_e2e_pkiw_assign_kind( $input, $args ): void {
		if ( ! is_array( $input ) || ! is_array( $args ) || empty( $args['ID'] ) ) {
			return;
		}
		$properties = is_array( $input['properties'] ?? null ) ? $input['properties'] : $input;
		$hint       = $properties['pkiw-kind'] ?? ( $input['pkiw-kind'] ?? null );
		$hint       = is_array( $hint ) ? ( $hint[0] ?? null ) : $hint;
		$kind       = is_string( $hint ) && '' !== $hint ? sanitize_key( $hint ) : null;
		if ( null === $kind ) {
			foreach ( array(
				'play-of'        => 'play',
				'wish-of'        => 'wish',
				'wishlist-of'    => 'wish',
				'acquisition-of' => 'acquisition',
				'item'           => 'review',
			) as $property => $slug ) {
				if ( isset( $properties[ $property ] ) ) {
					$kind = $slug;
					break;
				}
			}
		}
		if ( null !== $kind ) {
			wp_set_object_terms( (int) $args['ID'], $kind, 'kind' );
		}
	}

	/**
	 * Give a kind-only Micropub post a short card, as Post Kinds does.
	 *
	 * @param mixed $post_content Content from the request.
	 * @param mixed $input        Micropub input.
	 * @return string
	 */
	function outpost_e2e_pkiw_fill_empty_content( $post_content, $input ): string {
		$post_content = (string) $post_content;
		if ( '' !== trim( $post_content ) || ! is_array( $input ) ) {
			return $post_content;
		}
		$properties = is_array( $input['properties'] ?? null ) ? $input['properties'] : $input;
		foreach ( array( 'wish-of', 'wishlist-of', 'acquisition-of', 'play-of', 'item' ) as $property ) {
			$value = $properties[ $property ] ?? null;
			$value = is_array( $value ) ? ( $value[0] ?? null ) : $value;
			if ( is_string( $value ) && '' !== $value ) {
				return '<p><a class="u-' . esc_attr( $property ) . '" href="' . esc_url( $value ) . '">' . esc_html( $value ) . '</a></p>';
			}
		}
		return $post_content;
	}

	/**
	 * Register Post Kinds' game lookup route.
	 */
	function outpost_e2e_pkiw_routes(): void {
		register_rest_route(
			'post-kinds-indieweb/v1',
			'/lookup/game',
			array(
				'methods'             => 'GET',
				'callback'            => 'outpost_e2e_pkiw_lookup_game',
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				// The real route's args (Post Kinds 4483610, class-rest-api.php):
				// `local` joins the sources while Games Collector is active.
				'args'                => array(
					'q'      => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'bgg',
						'enum'     => array( 'bgg', 'rawg', 'local' ),
					),
					'type'   => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'boardgame',
						'enum'     => array( 'boardgame', 'videogame' ),
					),
					'id'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Answer a game lookup from the fixtures.
	 *
	 * @param WP_REST_Request $request Lookup request.
	 * @return WP_REST_Response|WP_Error
	 */
	function outpost_e2e_pkiw_lookup_game( WP_REST_Request $request ) {
		$source = (string) $request->get_param( 'source' );
		$id     = (string) $request->get_param( 'id' );
		$query  = trim( (string) $request->get_param( 'q' ) );

		// The real handler refuses a request with neither before any source answers.
		if ( '' === $query && '' === $id ) {
			return new WP_Error( 'missing_params', 'Either search query (q) or game ID (id) is required.', array( 'status' => 400 ) );
		}

		if ( 'local' === $source ) {
			if ( absint( $id ) > 0 ) {
				$post_id = absint( $id );
				// Games Collector answers an ID with one object, not a list.
				return isset( E2E_Fixtures::RECORDS[ $post_id ] )
					? rest_ensure_response( Games_Collector::row( $post_id ) )
					: new WP_Error( 'game_not_found', 'Game not found.', array( 'status' => 404 ) );
			}
			return rest_ensure_response( Games_Collector::search( $query ) );
		}

		if ( '' !== $id ) {
			$work = E2E_Fixtures::WORKS[ $id ] ?? null;
			if ( null === $work || $source !== $work['provider'] ) {
				return new WP_Error( 'game_not_found', 'Game not found.', array( 'status' => 404 ) );
			}
			return rest_ensure_response( array_merge( outpost_e2e_pkiw_game_row( $id, $work ), $work['facts'] ) );
		}

		$rows = array();
		foreach ( E2E_Fixtures::WORKS as $work_id => $work ) {
			if ( strlen( $query ) >= 2 && false !== stripos( $work['title'], $query ) ) {
				$rows[] = outpost_e2e_pkiw_game_row( (string) $work_id, $work );
			}
		}
		return rest_ensure_response( $rows );
	}

	/**
	 * A provider lookup row for one fixture work. No cover: nothing leaves the site.
	 *
	 * @param string               $id   Work ID.
	 * @param array<string, mixed> $work Fixture work.
	 * @return array<string, mixed>
	 */
	function outpost_e2e_pkiw_game_row( string $id, array $work ): array {
		return array(
			'id'     => $id,
			'bgg_id' => $id,
			'title'  => $work['title'],
			'year'   => $work['year'],
			// Real Post Kinds 44836100 puts `url` in ID answers but not in
			// BGG title search rows (`lookup_game`), so a lookup pick there
			// leaves the game URL empty. G27 (fix/bgg-search-row-url) adds
			// it. If G27 lands without `url`, drop it from search rows here:
			// FX-A2, FX-K1 and FX-K2 pass only because of it.
			'url'    => $work['url'],
			'cover'  => '',
		);
	}

	/**
	 * Refuse and record any outbound request to a game provider.
	 *
	 * Each entry is tagged with its source: "ping" for core's do_all_pings
	 * cron (pingback discovery and enclosure checks on links in published
	 * posts), "flow" for anything else. Both are refused before sending.
	 *
	 * @param mixed  $preempt Earlier short-circuit value.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	function outpost_e2e_block_providers( $preempt, $args, $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		foreach ( E2E_Fixtures::BLOCKED_HOSTS as $blocked ) {
			if ( $host === $blocked || str_ends_with( $host, '.' . $blocked ) ) {
				$seen   = get_option( E2E_Fixtures::BLOCKED_OPTION );
				$seen   = is_array( $seen ) ? $seen : array();
				$seen[] = ( doing_action( 'do_all_pings' ) ? 'ping ' : 'flow ' ) . (string) $url;
				update_option( E2E_Fixtures::BLOCKED_OPTION, $seen, false );
				return new WP_Error( 'outpost_e2e_blocked', 'Provider requests are blocked in the e2e site.' );
			}
		}
		return $preempt;
	}
}
