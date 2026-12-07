<?php
/**
 * Unit tests: the collection endpoint reads a game's facts from Post Kinds.
 *
 * OUT-COLLECT-MOUNT acceptance 2: the facts Post Kinds can read come from
 * Post Kinds, not from Outpost's lookup proxy (which keeps only title,
 * cover, creator, year, ID and URL), and override any the caller sends.
 * A fact Post Kinds doesn't read (age, a time range) passes through from
 * the caller; the composer sends none. The endpoint reads the reference's
 * BoardGameGeek board game or expansion ID, the types the writer accepts,
 * through Post Kinds' `Game_Ref::normalize_id()` and asks Post Kinds' own
 * `/lookup/game` route for it through `rest_do_request()`.
 *
 * Stand-ins: `tests/fixtures/pkiw/games-collector-writer-stub.php` (the
 * writer) and `tests/fixtures/pkiw/game-ref-stub.php` (the normalizer).
 * `rest_do_request` answers the way Post Kinds `1881cd28`'s BoardGameGeek
 * lookup does: `normalize_result()` returns `min_players`, `max_players` and
 * `play_time` (BoardGameGeek's `playingtime`), and no age.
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

	public function test_post_kinds_values_win_over_client_facts_and_other_client_facts_stay(): void {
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
				'age'         => 12,
				'max_players' => 5,
				'min_time'    => 90,
			),
			Games_Collector_Writer::$calls[0]['facts']
		);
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
