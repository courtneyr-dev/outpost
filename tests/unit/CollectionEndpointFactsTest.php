<?php
/**
 * Unit tests: the collection endpoint reads a game's facts from Post Kinds.
 *
 * OUT-COLLECT-MOUNT acceptance 2: the facts Post Kinds can read come from
 * Post Kinds, not from Outpost's lookup proxy (which keeps only title,
 * cover, creator, year, ID and URL), and override any the caller sends.
 * Once Post Kinds answers for a BGG ID, the caller's age and play time are
 * dropped, so a value Post Kinds answered 0 for stays empty (outpost #394
 * R1 P3-2). A game without a BGG ID keeps the caller's facts; the composer
 * sends none. The endpoint reads the reference's
 * BoardGameGeek board game or expansion ID, the types the writer accepts,
 * through Post Kinds' `Game_Ref::normalize_id()` and asks Post Kinds' own
 * `/lookup/game` route for it through `rest_do_request()`.
 *
 * Stand-ins: `tests/fixtures/pkiw/games-collector-writer-stub.php` (the
 * writer) and `tests/fixtures/pkiw/game-ref-stub.php` (the normalizer).
 * `rest_do_request` answers the way Post Kinds `1881cd28`'s BoardGameGeek
 * lookup does: `normalize_result()` returns `min_players`, `max_players` and
 * `play_time` (BoardGameGeek's `playingtime`), and no age. Post Kinds 1.11
 * (post-kinds #657) adds `min_age`, `min_play_time` and `max_play_time`; the
 * age and time tests answer with those.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W2 Harbor Lights, bgg:boardgame:9000002; 1-5 players, age 12, 90 min
 *   FX-W5 Lantern Wardens Core Rulebook, rpggeek:rpgitem:9000005
 *   boardgameversion 9000006, a BGG type the writer doesn't accept
 *
 * No test here reaches BoardGameGeek or any provider.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Collection_Endpoint;
use PKIW\Integrations\Games_Collector_Writer;
use WP_Error;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CollectionEndpointFactsTest extends \WP_Mock\Tools\TestCase {

	private const WRITER_STUB = __DIR__ . '/../fixtures/pkiw/games-collector-writer-stub.php';

	private const GAME_REF_STUB = __DIR__ . '/../fixtures/pkiw/game-ref-stub.php';

	private const UUID = '00000000-0000-4000-8000-000000000002';

	private const W2_URL = 'https://boardgamegeek.com/boardgame/9000002';

	private const W5_URL = 'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook';

	private const VERSION_URL = 'https://boardgamegeek.com/boardgameversion/9000006';

	/** Requests sent to Post Kinds. @var WP_REST_Request[] */
	private array $dispatched = array();

	public function setUp(): void {
		WP_Mock::setUp();
		$this->assertFileExists( self::WRITER_STUB, 'The stand-in writer fixture is missing.' );
		$this->assertFileExists( self::GAME_REF_STUB, 'The stand-in Game_Ref fixture is missing.' );
		require_once self::WRITER_STUB;
		require_once self::GAME_REF_STUB;
		Games_Collector_Writer::reset();
		$this->dispatched = array();

		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? trim( $v ) : ''
		);
		foreach ( array( 'wp_insert_post', 'wp_update_post', 'add_post_meta', 'update_post_meta', 'delete_post_meta', 'get_post_meta' ) as $catalog_call ) {
			WP_Mock::userFunction( $catalog_call )->never();
		}
		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request' ) as $http ) {
			WP_Mock::userFunction( $http )->never();
		}
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Post Kinds' `/lookup/game` answers with this response.
	 *
	 * @param WP_REST_Response|WP_Error $answer
	 */
	private function pkiw_answers( $answer ): void {
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			function ( $inner ) use ( $answer ) {
				$this->dispatched[] = $inner;
				return $answer;
			}
		);
	}

	/** FX-W2 as Post Kinds' BoardGameGeek lookup returns it. */
	private static function fx_w2_row(): array {
		return array(
			'id'          => '9000002',
			'title'       => 'Harbor Lights',
			'year'        => '2021',
			'cover'       => '',
			'type'        => 'boardgame',
			'min_players' => 1,
			'max_players' => 5,
			'play_time'   => 90,
			'url'         => self::W2_URL,
			'source'      => 'bgg',
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private static function request( string $url, array $extra = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/collection' );
		$params  = array_merge(
			array(
				'client_uuid' => self::UUID,
				'title'       => 'Harbor Lights',
				'game_ref'    => (string) wp_json_encode( array( 'ids' => array( $url ) ) ),
			),
			$extra
		);
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	public function test_fx_w2_facts_come_from_post_kinds_lookup_by_its_bgg_id(): void {
		$this->pkiw_answers( new WP_REST_Response( self::fx_w2_row(), 200 ) );

		$result = Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL ) );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 201, $result->get_status() );

		$this->assertCount( 1, $this->dispatched, 'Post Kinds is asked once.' );
		$inner = $this->dispatched[0];
		$this->assertSame( 'GET', $inner->get_method() );
		$this->assertSame( '/post-kinds-indieweb/v1/lookup/game', $inner->get_route() );
		$this->assertSame( 'bgg', $inner->get_param( 'source' ) );
		$this->assertSame( '9000002', $inner->get_param( 'id' ) );

		$this->assertCount( 1, Games_Collector_Writer::$calls );
		$this->assertSame(
			array(
				'min_players' => 1,
				'max_players' => 5,
				'min_time'    => 90,
			),
			Games_Collector_Writer::$calls[0]['facts'],
			'The writer gets every fact Post Kinds reads, by the writer\'s names.'
		);
	}

	public function test_post_kinds_values_win_over_client_facts_and_the_clients_age_is_dropped(): void {
		$this->pkiw_answers( new WP_REST_Response( self::fx_w2_row(), 200 ) );

		Outpost_Collection_Endpoint::handle_request(
			self::request(
				self::W2_URL,
				array(
					'facts' => array(
						'min_players' => '3',
						'age'         => '12',
					),
				)
			)
		);

		$this->assertSame(
			array(
				'min_players' => 1,
				'max_players' => 5,
				'min_time'    => 90,
			),
			Games_Collector_Writer::$calls[0]['facts']
		);
	}

	/**
	 * Post Kinds answered 0 for a value, and the caller sent one. The
	 * caller's age and play time never reach the writer once Post Kinds has
	 * answered, so BGG 45/0 can't become `45-30`.
	 *
	 * @return array<string, array{0: array<string, int>, 1: array<string, string>, 2: array<string, int>}>
	 */
	public function client_age_and_time_rows(): array {
		return array(
			'BGG 45/0, client maximum 30'              => array(
				array(
					'min_age'       => 10,
					'min_play_time' => 45,
					'max_play_time' => 0,
					'play_time'     => 0,
				),
				array( 'max_time' => '30' ),
				array(
					'age'      => 10,
					'min_time' => 45,
				),
			),
			'BGG 0/0, playing time 60, client max 120' => array(
				array(
					'min_age'       => 10,
					'min_play_time' => 0,
					'max_play_time' => 0,
					'play_time'     => 60,
				),
				array( 'max_time' => '120' ),
				array(
					'age'      => 10,
					'min_time' => 60,
				),
			),
			'BGG age 0, client age 12'                 => array(
				array(
					'min_age'       => 0,
					'min_play_time' => 45,
					'max_play_time' => 60,
					'play_time'     => 60,
				),
				array( 'age' => '12' ),
				array(
					'min_time' => 45,
					'max_time' => 60,
				),
			),
			'everything 0, client age and time'        => array(
				array(
					'min_age'       => 0,
					'min_play_time' => 0,
					'max_play_time' => 0,
					'play_time'     => 0,
				),
				array(
					'age'      => '12',
					'min_time' => '30',
					'max_time' => '60',
				),
				array(),
			),
		);
	}

	/**
	 * @dataProvider client_age_and_time_rows
	 * @param array<string, int>    $values   Age and time fields in Post Kinds' answer.
	 * @param array<string, string> $client   Facts the caller sends.
	 * @param array<string, int>    $expected Facts the writer gets.
	 */
	public function test_a_bgg_lookup_drops_the_clients_age_and_time( array $values, array $client, array $expected ): void {
		$row = array_merge(
			self::fx_w2_row(),
			array(
				'min_players' => 0,
				'max_players' => 0,
			),
			$values
		);
		$this->pkiw_answers( new WP_REST_Response( $row, 200 ) );

		Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL, array( 'facts' => $client ) ) );

		$this->assertSame( $expected, Games_Collector_Writer::$calls[0]['facts'] );
	}

	/**
	 * FX-W1 and FX-W2 as Post Kinds 1.11 (post-kinds #657) answers them,
	 * with `min_age`, `min_play_time` and `max_play_time`.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, int>}>
	 */
	public function age_and_time_rows(): array {
		$w1 = array(
			'id'            => '9000001',
			'title'         => 'Harbor Lights',
			'min_players'   => 2,
			'max_players'   => 4,
			'play_time'     => 50,
			'min_age'       => 10,
			'min_play_time' => 45,
			'max_play_time' => 60,
			'source'        => 'bgg',
		);
		$w2 = array_merge(
			self::fx_w2_row(),
			array(
				'min_age'       => 12,
				'min_play_time' => 90,
				'max_play_time' => 90,
			)
		);
		return array(
			'FX-W1 45-60 range' => array(
				$w1,
				array(
					'min_players' => 2,
					'max_players' => 4,
					'age'         => 10,
					'min_time'    => 45,
					'max_time'    => 60,
				),
			),
			'FX-W2 90 single'   => array(
				$w2,
				array(
					'min_players' => 1,
					'max_players' => 5,
					'age'         => 12,
					'min_time'    => 90,
					'max_time'    => 90,
				),
			),
		);
	}

	/**
	 * The writer gets `age`, `min_time` and `max_time` from Post Kinds, and
	 * builds `_gc_age` and `_gc_time` from them the way Games Collector
	 * 2.0.0's importer does (`45-60`, `90`). `play_time` (50 for FX-W1)
	 * isn't used when the range is there.
	 *
	 * @dataProvider age_and_time_rows
	 * @param array<string, mixed> $row      Post Kinds' answer.
	 * @param array<string, int>   $expected Facts the writer gets.
	 */
	public function test_minimum_age_and_play_time_range_come_from_post_kinds( array $row, array $expected ): void {
		$this->pkiw_answers( new WP_REST_Response( $row, 200 ) );
		$request = self::request( self::W2_URL );
		$request->set_param( 'game_ref', (string) wp_json_encode( array( 'ids' => array( 'https://boardgamegeek.com/boardgame/' . $row['id'] ) ) ) );

		$result = Outpost_Collection_Endpoint::handle_request( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( $row['id'], $this->dispatched[0]->get_param( 'id' ) );
		$this->assertSame( $expected, Games_Collector_Writer::$calls[0]['facts'] );
	}

	/**
	 * A zero or missing value. The writer writes `_gc_time` only when
	 * `min_time` is above 0 and `_gc_age` only when `age` is, so it can't
	 * store the importer's `0-60`, `45-0` or `0`. Outpost uses the range when
	 * the minimum is above 0 and otherwise keeps #392's `play_time` value.
	 *
	 * @return array<string, array{0: array<string, int>, 1: array<string, int>}>
	 */
	public function zero_age_and_time_rows(): array {
		return array(
			'minimum 0, maximum 60'    => array(
				array(
					'min_age'       => 10,
					'min_play_time' => 0,
					'max_play_time' => 60,
					'play_time'     => 50,
				),
				array(
					'age'      => 10,
					'min_time' => 50,
				),
			),
			'minimum 45, maximum 0'    => array(
				array(
					'min_age'       => 10,
					'min_play_time' => 45,
					'max_play_time' => 0,
					'play_time'     => 0,
				),
				array(
					'age'      => 10,
					'min_time' => 45,
				),
			),
			'range 0, playing time 30' => array(
				array(
					'min_age'       => 10,
					'min_play_time' => 0,
					'max_play_time' => 0,
					'play_time'     => 30,
				),
				array(
					'age'      => 10,
					'min_time' => 30,
				),
			),
			'age 0'                    => array(
				array(
					'min_age'       => 0,
					'min_play_time' => 45,
					'max_play_time' => 60,
					'play_time'     => 60,
				),
				array(
					'min_time' => 45,
					'max_time' => 60,
				),
			),
			'everything 0'             => array(
				array(
					'min_age'       => 0,
					'min_play_time' => 0,
					'max_play_time' => 0,
					'play_time'     => 0,
				),
				array(),
			),
		);
	}

	/**
	 * @dataProvider zero_age_and_time_rows
	 * @param array<string, int> $values   Age and time fields in Post Kinds' answer.
	 * @param array<string, int> $expected Age and time facts the writer gets.
	 */
	public function test_a_zero_age_or_time_is_left_out( array $values, array $expected ): void {
		$row = array_merge(
			self::fx_w2_row(),
			array(
				'min_players' => 0,
				'max_players' => 0,
			),
			$values
		);
		$this->pkiw_answers( new WP_REST_Response( $row, 200 ) );

		Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL ) );

		$this->assertSame( $expected, Games_Collector_Writer::$calls[0]['facts'] );
	}

	public function test_values_that_are_not_whole_numbers_above_zero_are_left_out(): void {
		$row                = self::fx_w2_row();
		$row['min_players'] = 0;
		$row['max_players'] = '5';
		$row['play_time']   = 'ninety';
		$this->pkiw_answers( new WP_REST_Response( $row, 200 ) );

		Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL ) );

		$this->assertSame( array( 'max_players' => 5 ), Games_Collector_Writer::$calls[0]['facts'] );
	}

	/**
	 * @return array<string, array{0: WP_REST_Response|WP_Error}>
	 */
	public function failed_lookups(): array {
		return array(
			'game not found' => array( new WP_REST_Response( array( 'code' => 'game_not_found' ), 404 ) ),
			'not configured' => array( new WP_REST_Response( array( 'code' => 'api_not_configured' ), 400 ) ),
			'lookup failed'  => array( new WP_REST_Response( array( 'code' => 'lookup_failed' ), 500 ) ),
			'not an object'  => array( new WP_REST_Response( 'Harbor Lights', 200 ) ),
			'dispatch error' => array( new WP_Error( 'rest_no_route', 'No route.' ) ),
		);
	}

	/**
	 * @dataProvider failed_lookups
	 * @param WP_REST_Response|WP_Error $answer
	 */
	public function test_a_failed_lookup_writes_nothing_and_says_so( $answer ): void {
		$this->pkiw_answers( $answer );

		$result = Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'collection_facts_unavailable', $result->get_error_code() );
		$this->assertSame( array( 'status' => 502 ), $result->get_error_data() );
		$this->assertSame( array(), Games_Collector_Writer::$calls, 'Nothing reaches the writer without its facts.' );
		$this->assertSame( array(), Games_Collector_Writer::$created );
	}

	public function test_a_game_without_a_bgg_id_is_not_looked_up(): void {
		WP_Mock::userFunction( 'rest_do_request' )->never();

		$result = Outpost_Collection_Endpoint::handle_request(
			self::request( self::W5_URL, array( 'title' => 'Lantern Wardens Core Rulebook' ) )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( array(), Games_Collector_Writer::$calls[0]['facts'] );
	}

	public function test_a_game_without_a_bgg_id_keeps_the_clients_age_and_time(): void {
		WP_Mock::userFunction( 'rest_do_request' )->never();

		Outpost_Collection_Endpoint::handle_request(
			self::request(
				self::W5_URL,
				array(
					'title' => 'Lantern Wardens Core Rulebook',
					'facts' => array(
						'age'      => '12',
						'min_time' => '30',
						'max_time' => '60',
					),
				)
			)
		);

		$this->assertSame(
			array(
				'age'      => 12,
				'min_time' => 30,
				'max_time' => 60,
			),
			Games_Collector_Writer::$calls[0]['facts']
		);
	}

	public function test_a_bgg_version_url_is_not_looked_up_because_the_writer_reads_no_id_from_it(): void {
		WP_Mock::userFunction( 'rest_do_request' )->never();

		$result = Outpost_Collection_Endpoint::handle_request( self::request( self::VERSION_URL ) );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertCount( 1, Games_Collector_Writer::$calls );
		$this->assertSame( array(), Games_Collector_Writer::$calls[0]['facts'], 'A version page lends no other game its facts.' );
	}

	public function test_the_lookup_uses_the_first_board_game_or_expansion_id_as_the_writer_does(): void {
		$this->pkiw_answers( new WP_REST_Response( self::fx_w2_row(), 200 ) );
		$request = self::request( self::VERSION_URL );
		$request->set_param( 'game_ref', (string) wp_json_encode( array( 'ids' => array( self::VERSION_URL, self::W2_URL ) ) ) );

		Outpost_Collection_Endpoint::handle_request( $request );

		$this->assertCount( 1, $this->dispatched );
		$this->assertSame( '9000002', $this->dispatched[0]->get_param( 'id' ) );
	}

	public function test_a_closed_gate_answers_before_any_lookup(): void {
		Games_Collector_Writer::$gate = new WP_Error( 'pkiw_catalog_writes_off', 'Creating Games Collector records is off.', array( 'status' => 403 ) );
		WP_Mock::userFunction( 'rest_do_request' )->never();

		$result = Outpost_Collection_Endpoint::handle_request( self::request( self::W2_URL ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pkiw_catalog_writes_off', $result->get_error_code() );
		$this->assertSame( array(), Games_Collector_Writer::$calls );
	}
}
