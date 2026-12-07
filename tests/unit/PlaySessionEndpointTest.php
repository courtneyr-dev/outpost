<?php
/**
 * Unit tests for Outpost_Play_Session_Endpoint (`POST outpost/v1/play-session`).
 *
 * The play composer publishes a play through Micropub, then sends the game
 * reference, the session fields and the players here. The route writes them
 * as Post Kinds post meta through core's REST meta handler. Micropub stores
 * every request property as an `mf2_<property>` row that `q=source` returns
 * to any valid token, so players never travel through Micropub.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W1 Harbor Lights, bgg:boardgame:9000001
 *   FX-W2 Harbor Lights, bgg:boardgame:9000002
 *   FX-W7 Salt and Ink, no IDs
 *   FX-C1 9000101 (FX-W1, published)   FX-C4 9000104 (draft, unreadable)
 *   FX-A1 play of FX-W1, catalog FX-C1, match selected
 *   FX-A2 play of FX-W1, no catalog
 *   FX-A3 play of FX-W2, no catalog
 *   FX-A4 play of FX-W7, players "Fixture Player A" 12 and "Fixture Player B" 9
 *
 * The PKIW doubles (`tests/fixtures/pkiw/game-ref-stub.php`) answer from a
 * fixed table, so every ID, citation URL and catalog decision below comes
 * from Post Kinds, never from Outpost. No test reaches a game provider.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Play_Session_Endpoint;
use WP_Error;
use WP_Mock;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

final class PlaySessionEndpointTest extends \WP_Mock\Tools\TestCase {

	/** The play post the composer just published. */
	private const PLAY_ID = 9000501;

	private const C1 = 9000101;
	private const C2 = 9000102;
	private const C4 = 9000104;

	private const W1_URL = 'https://boardgamegeek.com/boardgame/9000001';
	private const W2_URL = 'https://boardgamegeek.com/boardgame/9000002';

	public function setUp(): void {
		WP_Mock::setUp();
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	}

	// --- helpers ------------------------------------------------------------

	private function load_pkiw(): void {
		require_once __DIR__ . '/../fixtures/pkiw/game-ref-stub.php';
		require_once __DIR__ . '/../fixtures/wp-rest-post-meta-fields-stub.php';
	}

	/**
	 * Post Kinds active, the play post present, editable and filed as a play.
	 */
	private function prime( bool $can_edit = true, bool $is_play = true, bool $players_registered = true ): void {
		WP_Mock::userFunction( 'is_plugin_active' )->andReturnUsing(
			static fn ( string $file ): bool => OUTPOST_POST_KINDS_PLUGIN_FILE === $file
		);
		WP_Mock::userFunction( 'get_plugins' )->andReturn( array() );
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static fn ( $id ) => self::PLAY_ID === (int) $id
				? new WP_Post(
					array(
						'ID'          => self::PLAY_ID,
						'post_type'   => 'post',
						'post_status' => 'publish',
					)
				)
				: null
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static fn ( string $cap ): bool => 'edit_post' === $cap ? $can_edit : true
		);
		WP_Mock::userFunction( 'has_term' )->andReturnUsing(
			static fn ( $term, $taxonomy ): bool => $is_play && 'play' === $term && 'kind' === $taxonomy
		);
		WP_Mock::userFunction( 'registered_meta_key_exists' )->andReturnUsing(
			static fn ( $type, $key ): bool => $players_registered || '_pkiw_play_players' !== $key
		);
		// Outpost never reads or writes a catalog record's meta.
		foreach ( array( 'get_post_meta', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'wp_insert_post', 'wp_update_post' ) as $fn ) {
			WP_Mock::userFunction( $fn )->never();
		}
		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post' ) as $http ) {
			WP_Mock::userFunction( $http )->never();
		}
	}

	/**
	 * @param array<string, mixed> $session Session payload.
	 */
	private static function request( array $session, int $id = self::PLAY_ID ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/play-session' );
		$request->set_param( 'id', $id );
		$request->set_param( 'session', (string) json_encode( $session ) );
		return $request;
	}

	/**
	 * @return array<string, mixed> The single meta write the route made.
	 */
	private function only_write(): array {
		$writes = \WP_REST_Post_Meta_Fields::$writes;
		$this->assertCount( 1, $writes, 'Exactly one meta write.' );
		$this->assertSame( 'post', $writes[0]['post_type'] );
		$this->assertSame( self::PLAY_ID, $writes[0]['post_id'] );
		return $writes[0]['meta'];
	}

	private function assert_error( $result, string $code, int $status ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] ?? null );
	}

	// --- permission ---------------------------------------------------------

	public function test_permission_refuses_a_token_without_create_or_update(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing( static fn( $v ) => is_string( $v ) ? trim( $v ) : '' );
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'read profile' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'read', 'profile' ) );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );

		$this->assertFalse( Outpost_Play_Session_Endpoint::permission_check( new WP_REST_Request( 'POST', '/outpost/v1/play-session' ) ) );
	}

	public function test_permission_accepts_a_create_token_for_an_author(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing( static fn( $v ) => is_string( $v ) ? trim( $v ) : '' );
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'create profile update media' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'create', 'profile', 'update', 'media' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );

		$this->assertTrue( Outpost_Play_Session_Endpoint::permission_check( new WP_REST_Request( 'POST', '/outpost/v1/play-session' ) ) );
	}

	// --- Post Kinds absent --------------------------------------------------

	public function test_without_post_kinds_game_ref_the_route_answers_501_and_writes_nothing(): void {
		$this->assertFalse( class_exists( '\PKIW\Game_Ref' ), 'Precondition: older Post Kinds.' );
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle( self::request( array( 'game' => array( 'title' => 'Harbor Lights' ) ) ) );

		$this->assert_error( $result, 'outpost_play_session_unsupported', 501 );
	}

	// --- FX-A1 to FX-A4 -----------------------------------------------------

	/**
	 * FX-A1: picking an owned game stores the catalog reference and the
	 * namespaced ID, with `match: selected`.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fx_a1_picked_library_game_stores_catalog_and_ids_with_match_selected(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'             => self::W1_URL,
						'title'           => 'Harbor Lights',
						'year'            => '1998',
						'picked'          => true,
						'catalog_post_id' => self::C1,
					),
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame(
			array(
				'saved'   => true,
				'match'   => 'selected',
				'catalog' => true,
			),
			$result->get_data()
		);

		$ref = $this->only_write()['_pkiw_game_ref'];
		$this->assertSame(
			array(
				'plugin'  => 'games-collector',
				'post_id' => self::C1,
			),
			$ref['catalog']
		);
		$this->assertSame(
			array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgame',
					'id'       => '9000001',
				),
			),
			$ref['ids']
		);
		$this->assertSame( 'selected', $ref['match'] );
		$this->assertSame( 'Harbor Lights', $ref['snapshot']['title'] );
		$this->assertSame( self::W1_URL, $ref['snapshot']['url'] );
		$this->assertSame( '1998', $ref['snapshot']['year'] );
		// Post Kinds decided the record is readable; Outpost asked about it once.
		$this->assertSame( array( self::C1 ), \PKIW\Integrations\Games_Collector::$asked );
		$this->assertSame( array( self::W1_URL ), \PKIW\Game_Ref::$normalized );
	}

	/**
	 * FX-A2: a typed game URL with no pick stores the ID and no catalog
	 * reference, so the play claims no ownership.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fx_a2_typed_game_without_a_pick_has_no_catalog_and_no_ownership_claim(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'    => self::W1_URL,
						'title'  => 'Harbor Lights',
						'picked' => false,
					),
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$ref = $this->only_write()['_pkiw_game_ref'];
		$this->assertNull( $ref['catalog'] );
		$this->assertSame( 'id', $ref['match'] );
		$this->assertSame(
			array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgame',
					'id'       => '9000001',
				),
			),
			$ref['ids']
		);
		$this->assertSame( array(), \PKIW\Integrations\Games_Collector::$asked, 'No catalog lookup without a pick.' );
	}

	/**
	 * A catalog reference without the author's pick is refused, so the
	 * composer can't claim ownership the author didn't choose.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_catalog_reference_without_a_pick_is_refused_and_nothing_is_written(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'             => self::W1_URL,
						'title'           => 'Harbor Lights',
						'picked'          => false,
						'catalog_post_id' => self::C1,
					),
				)
			)
		);

		$this->assert_error( $result, 'invalid_catalog', 400 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * FX-A3: a game picked from provider results stores `match: selected`
	 * and no catalog reference.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fx_a3_provider_pick_has_match_selected_and_no_catalog(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'    => self::W2_URL,
						'title'  => 'Harbor Lights',
						'year'   => '2021',
						'picked' => true,
					),
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame(
			array(
				'saved'   => true,
				'match'   => 'selected',
				'catalog' => false,
			),
			$result->get_data()
		);
		$ref = $this->only_write()['_pkiw_game_ref'];
		$this->assertNull( $ref['catalog'] );
		$this->assertSame(
			array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgame',
					'id'       => '9000002',
				),
			),
			$ref['ids']
		);
	}

	/**
	 * FX-A4: players and scores go only to `_pkiw_play_players`, with the
	 * session fields in their own keys. A game with no IDs is unresolved.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fx_a4_players_and_session_fields_are_written_as_post_kinds_meta(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game'    => array( 'title' => 'Salt and Ink' ),
					'date'    => '2026-12-06',
					'minutes' => 0,
					'label'   => 'Evening session',
					'players' => array(
						array(
							'name'  => 'Fixture Player A',
							'score' => 12,
						),
						array(
							'name'  => 'Fixture Player B',
							'score' => '9',
						),
					),
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$meta = $this->only_write();
		$this->assertSame(
			array(
				array(
					'name'  => 'Fixture Player A',
					'score' => '12',
				),
				array(
					'name'  => 'Fixture Player B',
					'score' => '9',
				),
			),
			$meta['_pkiw_play_players']
		);
		$this->assertSame( '2026-12-06', $meta['_pkiw_play_date'] );
		$this->assertSame( 0, $meta['_pkiw_play_minutes'] );
		$this->assertSame( 'Evening session', $meta['_pkiw_play_session'] );
		$this->assertSame( array(), $meta['_pkiw_game_ref']['ids'] );
		$this->assertNull( $meta['_pkiw_game_ref']['catalog'] );
		$this->assertSame( 'unresolved', $meta['_pkiw_game_ref']['match'] );
		// Player names never reach the public snapshot.
		$this->assertStringNotContainsString( 'Fixture Player', (string) json_encode( $meta['_pkiw_game_ref'] ) );
		$this->assertSame(
			array( '_pkiw_game_ref', '_pkiw_play_date', '_pkiw_play_minutes', '_pkiw_play_session', '_pkiw_play_players' ),
			array_keys( $meta )
		);
	}

	// --- refusals -----------------------------------------------------------

	/**
	 * A catalog record Post Kinds won't read back (FX-C4, a draft) is
	 * refused, not stored.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unreadable_catalog_record_is_refused_and_nothing_is_written(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'title'           => 'Harbor Lights',
						'picked'          => true,
						'catalog_post_id' => self::C4,
					),
				)
			)
		);

		$this->assert_error( $result, 'invalid_catalog', 400 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * A library record must be a copy of the game the play names. FX-C1 is a
	 * copy of FX-W1, so it can't stand for FX-W2: the route refuses the pair
	 * and writes nothing, rather than store an ownership claim for the wrong
	 * work. Post Kinds' own lookup row supplies the record's ID.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_library_record_for_another_work_is_refused_and_nothing_is_written(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'             => self::W2_URL,
						'title'           => 'Harbor Lights',
						'picked'          => true,
						'catalog_post_id' => self::C1,
					),
				)
			)
		);

		$this->assert_error( $result, 'outpost_catalog_mismatch', 400 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
		$this->assertSame( array( 'Harbor Lights' ), \PKIW\Integrations\Games_Collector::$searched );
	}

	/**
	 * FX-C2 names no game ID, so it matches only a play that names none
	 * either (FX-W7 Salt and Ink). Paired with a URL that has an ID, the
	 * route can't tie the two and refuses.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_library_record_without_an_id_refuses_a_game_that_has_one(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'url'             => self::W1_URL,
						'title'           => 'Salt and Ink',
						'picked'          => true,
						'catalog_post_id' => self::C2,
					),
				)
			)
		);

		$this->assert_error( $result, 'outpost_catalog_mismatch', 400 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_library_record_without_an_id_links_a_game_without_one(): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle(
			self::request(
				array(
					'game' => array(
						'title'           => 'Salt and Ink',
						'picked'          => true,
						'catalog_post_id' => self::C2,
					),
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$ref = $this->only_write()['_pkiw_game_ref'];
		$this->assertSame(
			array(
				'plugin'  => 'games-collector',
				'post_id' => self::C2,
			),
			$ref['catalog']
		);
		$this->assertSame( array(), $ref['ids'] );
		$this->assertSame( 'selected', $ref['match'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid_sessions(): array {
		$game = array( 'title' => 'Salt and Ink' );
		return array(
			'negative minutes'     => array(
				array(
					'game'    => $game,
					'minutes' => -30,
				),
			),
			'fractional minutes'   => array(
				array(
					'game'    => $game,
					'minutes' => 1.5,
				),
			),
			'boolean minutes'      => array(
				array(
					'game'    => $game,
					'minutes' => true,
				),
			),
			'string minutes'       => array(
				array(
					'game'    => $game,
					'minutes' => '30',
				),
			),
			'boolean player name'  => array(
				array(
					'game'    => $game,
					'players' => array(
						array(
							'name'  => true,
							'score' => 1,
						),
					),
				),
			),
			'numeric player name'  => array(
				array(
					'game'    => $game,
					'players' => array(
						array(
							'name'  => 7,
							'score' => 1,
						),
					),
				),
			),
			'boolean score'        => array(
				array(
					'game'    => $game,
					'players' => array(
						array(
							'name'  => 'Fixture Player A',
							'score' => true,
						),
					),
				),
			),
			'players as an object' => array(
				array(
					'game'    => $game,
					'players' => array( 'a' => array( 'name' => 'Fixture Player A' ) ),
				),
			),
			'impossible date'      => array(
				array(
					'game' => $game,
					'date' => '2026-02-30',
				),
			),
			'non-http game url'    => array( array( 'game' => array( 'url' => 'javascript:alert(1)' ) ) ),
			'string picked'        => array(
				array(
					'game' => array(
						'title'  => 'Salt and Ink',
						'picked' => 'true',
					),
				),
			),
		);
	}

	/**
	 * Session input is checked before anything is written: Post Kinds'
	 * sanitizers would store `-30` as `30` and `true` as `"1"`.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider invalid_sessions
	 *
	 * @param array<string, mixed> $session Invalid session.
	 */
	public function test_invalid_session_input_is_refused_and_nothing_is_written( array $session ): void {
		$this->load_pkiw();
		$this->prime();

		$result = Outpost_Play_Session_Endpoint::handle( self::request( $session ) );

		$this->assert_error( $result, 'invalid_session', 400 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * Post Kinds without the session meta registered for this post type
	 * can't store a session; nothing is written.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unregistered_session_meta_answers_501_and_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( true, true, false );

		$result = Outpost_Play_Session_Endpoint::handle( self::request( array( 'game' => array( 'title' => 'Harbor Lights' ) ) ) );

		$this->assert_error( $result, 'outpost_play_session_unsupported', 501 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_post_the_user_cannot_edit_is_refused(): void {
		$this->load_pkiw();
		$this->prime( false );

		$result = Outpost_Play_Session_Endpoint::handle( self::request( array( 'game' => array( 'title' => 'Harbor Lights' ) ) ) );

		$this->assert_error( $result, 'outpost_play_unavailable', 403 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_post_that_is_not_a_play_is_refused(): void {
		$this->load_pkiw();
		$this->prime( true, false );

		$result = Outpost_Play_Session_Endpoint::handle( self::request( array( 'game' => array( 'title' => 'Harbor Lights' ) ) ) );

		$this->assert_error( $result, 'outpost_play_unavailable', 403 );
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}
}
