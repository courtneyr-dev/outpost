<?php
/**
 * Unit tests for Outpost_Collection_Endpoint with a stand-in Post Kinds writer.
 *
 * POST outpost/v1/collection hands an add-to-collection request to Post
 * Kinds' `PKIW\Integrations\Games_Collector_Writer` (post-kinds-for-indieweb
 * `2f979840`, #652) and reports its answer. The stand-in in
 * `tests/fixtures/pkiw/games-collector-writer-stub.php` answers the way that
 * writer does. Every test runs in its own process, so the stand-in class
 * never leaks into the Post Kinds-absent tests.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W2 Harbor Lights, bgg:boardgame:9000002; 1-5 players, age 12, 90 min
 *   FX-W4 Harbor Lights: Lone Keeper, bgg:boardgameexpansion:9000004,
 *         expands bgg:boardgame:9000001, standalone
 *   FX-C3 9000103, FX-W2, publish (already in the catalog)
 *   FX-K1 key (00000000-0000-4000-8000-000000000001, bgg:boardgameexpansion:9000004), sent twice
 *   FX-K2 FX-W2, which FX-C3 holds: match first, a new copy only on confirmation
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
final class CollectionEndpointTest extends \WP_Mock\Tools\TestCase {

	private const STUB = __DIR__ . '/../fixtures/pkiw/games-collector-writer-stub.php';

	/** FX-K1's client UUID. */
	private const K1_UUID = '00000000-0000-4000-8000-000000000001';

	/** FX-K2's client UUID. */
	private const K2_UUID = '00000000-0000-4000-8000-000000000002';

	/** FX-C3, the record that holds FX-W2. */
	private const C3 = 9000103;

	public function setUp(): void {
		WP_Mock::setUp();
		$this->assertFileExists( self::STUB, 'The stand-in writer fixture is missing.' );
		require_once self::STUB;
		Games_Collector_Writer::reset();

		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? trim( $v ) : ''
		);
		// Outpost writes nothing to the catalog itself (contract §3, §5).
		foreach ( array( 'wp_insert_post', 'wp_update_post', 'add_post_meta', 'update_post_meta', 'delete_post_meta', 'wp_set_object_terms', 'set_post_thumbnail' ) as $write ) {
			WP_Mock::userFunction( $write )->never();
		}
		// No provider is ever reached.
		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request' ) as $http ) {
			WP_Mock::userFunction( $http )->never();
		}
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	// --- helpers ------------------------------------------------------------

	/** FX-W4 as the PWA sends it. */
	private static function fx_w4_ref(): string {
		return (string) json_encode(
			array(
				'ids'        => array( 'bgg:boardgameexpansion:9000004' ),
				'expands'    => 'bgg:boardgame:9000001',
				'standalone' => true,
				'snapshot'   => array(
					'title' => 'Harbor Lights: Lone Keeper',
					'url'   => 'https://boardgamegeek.com/boardgameexpansion/9000004',
				),
			)
		);
	}

	/** FX-W2 as the PWA sends it. */
	private static function fx_w2_ref(): string {
		return (string) json_encode(
			array(
				'ids'      => array( 'bgg:boardgame:9000002' ),
				'snapshot' => array(
					'title' => 'Harbor Lights',
					'year'  => '2021',
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/collection' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/** FX-K1's request. */
	private static function k1(): WP_REST_Request {
		return self::request(
			array(
				'client_uuid' => self::K1_UUID,
				'title'       => 'Harbor Lights: Lone Keeper',
				'game_ref'    => self::fx_w4_ref(),
			)
		);
	}

	/**
	 * FX-K2's request.
	 *
	 * @param array<string, mixed> $extra
	 */
	private static function k2( array $extra = array() ): WP_REST_Request {
		return self::request(
			array_merge(
				array(
					'client_uuid' => self::K2_UUID,
					'title'       => 'Harbor Lights',
					'game_ref'    => self::fx_w2_ref(),
					'facts'       => array(
						'min_players' => '1',
						'max_players' => '5',
						'age'         => '12',
						'min_time'    => '90',
						'max_time'    => '90',
					),
				),
				$extra
			)
		);
	}

	/**
	 * @param mixed $result
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function response( $result ): array {
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		return array( $result->get_status(), (array) $result->get_data() );
	}

	// --- acceptance 1: one draft per key (FX-K1) --------------------------

	public function test_fx_k1_double_confirm_creates_one_draft_and_the_retry_returns_it(): void {
		[ $status, $first ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k1() ) );
		$this->assertSame( 201, $status );
		$this->assertSame( 'created', $first['status'] );

		[ $status, $second ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k1() ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'existing', $second['status'] );
		$this->assertSame( $first['postId'], $second['postId'], 'The retry must return the first record.' );

		$this->assertCount( 1, Games_Collector_Writer::$created, 'Two confirms with one key create exactly one draft.' );
		$this->assertCount( 2, Games_Collector_Writer::$calls );
		$this->assertSame( self::K1_UUID, Games_Collector_Writer::$calls[0]['source'] );
		$this->assertSame( self::K1_UUID, Games_Collector_Writer::$calls[1]['source'], 'Both calls carry the same client UUID.' );
	}

	public function test_fx_k1_forwards_the_game_ref_unchanged_for_post_kinds_to_normalize(): void {
		Outpost_Collection_Endpoint::handle_request( self::k1() );
		$this->assertSame(
			json_decode( self::fx_w4_ref(), true ),
			Games_Collector_Writer::$calls[0]['game_ref'],
			'Outpost maps no game metadata; Post Kinds sanitizes game_ref itself.'
		);
		$this->assertSame( 'Harbor Lights: Lone Keeper', Games_Collector_Writer::$calls[0]['title'] );
		$this->assertFalse( Games_Collector_Writer::$calls[0]['new_copy'] );
		$this->assertSame( array(), Games_Collector_Writer::$calls[0]['facts'] );
	}

	public function test_an_upper_case_uuid_is_sent_as_the_same_key(): void {
		Outpost_Collection_Endpoint::handle_request( self::k1() );
		$upper = self::request(
			array(
				'client_uuid' => strtoupper( self::K1_UUID ),
				'title'       => 'Harbor Lights: Lone Keeper',
				'game_ref'    => self::fx_w4_ref(),
			)
		);
		[ , $data ] = $this->response( Outpost_Collection_Endpoint::handle_request( $upper ) );
		$this->assertSame( 'existing', $data['status'] );
		$this->assertCount( 1, Games_Collector_Writer::$created );
	}

	public function test_a_busy_answer_passes_through_so_the_client_retries_with_the_same_uuid(): void {
		Games_Collector_Writer::$busy = 1;
		$busy = Outpost_Collection_Endpoint::handle_request( self::k1() );
		$this->assertInstanceOf( WP_Error::class, $busy );
		$this->assertSame( 'pkiw_catalog_busy', $busy->get_error_code() );
		$this->assertSame( array( 'status' => 409 ), $busy->get_error_data() );
		$this->assertCount( 0, Games_Collector_Writer::$created );

		[ $status, $data ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k1() ) );
		$this->assertSame( 201, $status );
		$this->assertSame( 'created', $data['status'] );
		$this->assertCount( 1, Games_Collector_Writer::$created );
	}

	// --- D4: match first, a copy only on confirmation (FX-K2) ------------

	public function test_fx_k2_returns_the_match_and_writes_nothing(): void {
		Games_Collector_Writer::$catalog['9000002'] = self::C3;
		[ $status, $data ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k2() ) );
		$this->assertSame( 200, $status );
		$this->assertSame(
			array(
				'status' => 'match',
				'postId' => self::C3,
			),
			$data
		);
		$this->assertCount( 0, Games_Collector_Writer::$created, 'A match writes nothing.' );
		$this->assertFalse( Games_Collector_Writer::$calls[0]['new_copy'], 'No copy is asked for until the person confirms one.' );
	}

	/**
	 * @dataProvider not_a_confirmation
	 * @param mixed $value
	 */
	public function test_fx_k2_only_an_explicit_new_copy_flag_asks_for_a_copy( $value ): void {
		Games_Collector_Writer::$catalog['9000002'] = self::C3;
		[ , $data ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k2( array( 'new_copy' => $value ) ) ) );
		$this->assertSame( 'match', $data['status'] );
		$this->assertCount( 0, Games_Collector_Writer::$created );
	}

	/** @return array<string, array{0: mixed}> */
	public function not_a_confirmation(): array {
		return array(
			'zero'     => array( '0' ),
			'false'    => array( 'false' ),
			'empty'    => array( '' ),
			'yes'      => array( 'yes' ),
			'on'       => array( 'on' ),
			'an array' => array( array( 'true' ) ),
		);
	}

	public function test_fx_k2_new_copy_creates_a_second_record_and_a_replay_returns_it(): void {
		Games_Collector_Writer::$catalog['9000002'] = self::C3;
		Outpost_Collection_Endpoint::handle_request( self::k2() );

		[ $status, $copy ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k2( array( 'new_copy' => 'true' ) ) ) );
		$this->assertSame( 201, $status );
		$this->assertSame( 'created', $copy['status'] );
		$this->assertNotSame( self::C3, $copy['postId'] );
		$this->assertTrue( Games_Collector_Writer::$calls[1]['new_copy'] );

		[ , $replay ] = $this->response( Outpost_Collection_Endpoint::handle_request( self::k2( array( 'new_copy' => 'true' ) ) ) );
		$this->assertSame( 'existing', $replay['status'] );
		$this->assertSame( $copy['postId'], $replay['postId'] );
		$this->assertCount( 1, Games_Collector_Writer::$created, 'The confirmed copy is created once.' );
	}

	// --- every fact the writer accepts ------------------------------------

	public function test_every_fact_the_writer_accepts_is_sent_as_a_whole_number(): void {
		Outpost_Collection_Endpoint::handle_request( self::k2() );
		$this->assertSame(
			array(
				'min_players' => 1,
				'max_players' => 5,
				'age'         => 12,
				'min_time'    => 90,
				'max_time'    => 90,
			),
			Games_Collector_Writer::$calls[0]['facts']
		);
	}

	public function test_facts_the_writer_does_not_accept_are_dropped_and_blanks_left_out(): void {
		Outpost_Collection_Endpoint::handle_request(
			self::k2(
				array(
					'facts' => array(
						'min_players' => '2',
						'max_players' => '',
						'age'         => '0',
						'_gc_bgg_id'  => '9000002',
						'rating'      => '7',
					),
				)
			)
		);
		$this->assertSame( array( 'min_players' => 2 ), Games_Collector_Writer::$calls[0]['facts'] );
	}

	/**
	 * @dataProvider bad_facts
	 * @param mixed $facts
	 */
	public function test_a_fact_that_is_not_a_whole_number_is_refused_before_the_writer( $facts ): void {
		$result = Outpost_Collection_Endpoint::handle_request( self::k2( array( 'facts' => $facts ) ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_facts', $result->get_error_code() );
		$this->assertSame( array(), Games_Collector_Writer::$calls );
		$this->assertSame( 0, Games_Collector_Writer::$gate_calls );
	}

	/** @return array<string, array{0: mixed}> */
	public function bad_facts(): array {
		return array(
			'negative' => array( array( 'age' => '-1' ) ),
			'decimal'  => array( array( 'min_time' => '4.5' ) ),
			'text'     => array( array( 'max_players' => 'many' ) ),
			'scalar'   => array( 'players=4' ),
			'huge'     => array( array( 'max_time' => '100000' ) ),
		);
	}

	// --- input validation -------------------------------------------------

	/**
	 * @dataProvider bad_uuids
	 */
	public function test_a_missing_or_malformed_uuid_is_refused_before_the_writer( string $uuid ): void {
		$result = Outpost_Collection_Endpoint::handle_request(
			self::request(
				array(
					'client_uuid' => $uuid,
					'title'       => 'Harbor Lights: Lone Keeper',
					'game_ref'    => self::fx_w4_ref(),
				)
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_client_uuid', $result->get_error_code() );
		$this->assertSame( array(), Games_Collector_Writer::$calls );
	}

	/** @return array<string, array{0: string}> */
	public function bad_uuids(): array {
		return array(
			'empty'     => array( '' ),
			'post id'   => array( '42' ),
			'short'     => array( '00000000-0000-4000-8000-00000000001' ),
			'not hex'   => array( '0000000g-0000-4000-8000-000000000001' ),
			'trailing'  => array( self::K1_UUID . 'x' ),
		);
	}

	/**
	 * @dataProvider bad_game_refs
	 * @param mixed $ref
	 */
	public function test_a_game_ref_that_is_not_a_json_object_is_refused( $ref ): void {
		$result = Outpost_Collection_Endpoint::handle_request(
			self::request(
				array(
					'client_uuid' => self::K1_UUID,
					'title'       => 'Harbor Lights: Lone Keeper',
					'game_ref'    => $ref,
				)
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_game_ref', $result->get_error_code() );
		$this->assertSame( array(), Games_Collector_Writer::$calls );
	}

	/** @return array<string, array{0: mixed}> */
	public function bad_game_refs(): array {
		return array(
			'missing'   => array( null ),
			'empty'     => array( '' ),
			'not json'  => array( '{ids:' ),
			'a list'    => array( '["bgg:boardgame:9000002"]' ),
			'a string'  => array( '"bgg:boardgame:9000002"' ),
			'too large' => array( '{"ids":["' . str_repeat( 'a', 8200 ) . '"]}' ),
		);
	}

	public function test_an_unexpected_writer_answer_is_not_reported_as_success(): void {
		// A writer answer without a positive integer post ID.
		Games_Collector_Writer::$next_id = 0;
		$result = Outpost_Collection_Endpoint::handle_request( self::k1() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'catalog_writer_error', $result->get_error_code() );
		$this->assertSame( array( 'status' => 502 ), $result->get_error_data() );
	}

	// --- acceptance 2: a closed gate explains itself and sends nothing ----

	/**
	 * @dataProvider closed_gates
	 */
	public function test_a_closed_gate_answers_its_reason_and_never_calls_the_write( string $code, int $status ): void {
		Games_Collector_Writer::$gate = new WP_Error( $code, 'reason for ' . $code, array( 'status' => $status ) );

		$result = Outpost_Collection_Endpoint::handle_request( self::k1() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 'reason for ' . $code, $result->get_error_message() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
		$this->assertSame( array(), Games_Collector_Writer::$calls, 'create_draft() must not be called while a gate is closed.' );
		$this->assertSame( 1, Games_Collector_Writer::$gate_calls );

		[ $http, $data ] = $this->response( Outpost_Collection_Endpoint::handle_status( new WP_REST_Request( 'POST', '/outpost/v1/collection/status' ) ) );
		$this->assertSame( 200, $http );
		$this->assertSame(
			array(
				'available' => false,
				'code'      => $code,
				'message'   => 'reason for ' . $code,
			),
			$data
		);
		$this->assertSame( array(), Games_Collector_Writer::$calls, 'The status check calls only gate().' );
	}

	/** @return array<string, array{0: string, 1: int}> */
	public function closed_gates(): array {
		return array(
			'opt-in off'                   => array( 'pkiw_catalog_writes_off', 409 ),
			'Games Collector inactive'     => array( 'pkiw_catalog_unsupported', 409 ),
			'Games Collector 2.0.1'        => array( 'pkiw_catalog_unsupported', 409 ),
			'post type missing'            => array( 'pkiw_catalog_type_missing', 409 ),
			'no create_posts on gc_game'   => array( 'pkiw_catalog_forbidden', 403 ),
		);
	}

	public function test_status_reports_available_when_every_gate_is_open(): void {
		[ $http, $data ] = $this->response( Outpost_Collection_Endpoint::handle_status( new WP_REST_Request( 'POST', '/outpost/v1/collection/status' ) ) );
		$this->assertSame( 200, $http );
		$this->assertSame( array( 'available' => true ), $data );
		$this->assertSame( 1, Games_Collector_Writer::$gate_calls );
		$this->assertSame( array(), Games_Collector_Writer::$calls );
	}

	// --- permission -------------------------------------------------------

	public function test_routes_register_with_the_permission_callback_and_out_of_the_index(): void {
		$routes = array();
		WP_Mock::userFunction( 'register_rest_route' )->andReturnUsing(
			static function ( $ns, $path, $args ) use ( &$routes ) {
				$routes[ $ns . $path ] = $args;
				return true;
			}
		);
		Outpost_Collection_Endpoint::register_routes();
		$this->assertSame( array( 'outpost/v1/collection/status', 'outpost/v1/collection' ), array_keys( $routes ) );
		foreach ( $routes as $route => $args ) {
			$this->assertSame( 'POST', $args['methods'], $route );
			$this->assertSame( array( Outpost_Collection_Endpoint::class, 'check_permission' ), $args['permission_callback'], $route );
			$this->assertFalse( $args['show_in_index'], $route );
		}
	}

	public function test_a_cookie_session_without_a_nonce_is_refused(): void {
		$GLOBALS['wp_rest_auth_cookie'] = true;
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );
		WP_Mock::userFunction( 'wp_verify_nonce' )->never();
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
	}

	public function test_a_token_without_create_or_update_scope_is_refused(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'read' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'read' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_a_user_without_edit_posts_is_refused(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( false );
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'status' => 401 ), $result->get_error_data() );
	}

	public function test_an_update_only_token_is_refused(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'update' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'update' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
	}

	public function test_a_create_only_token_passes(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'create' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'create' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertTrue( $result );
	}

	public function test_an_editor_with_a_composer_token_passes(): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer valid'; // outpost-lint:fixture-credential
		WP_Mock::onFilter( 'indieauth_response' )->with( null )->reply( array( 'scope' => 'create update' ) );
		WP_Mock::onFilter( 'indieauth_scopes' )->with( null )->reply( array( 'create', 'update' ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing( static fn( $v ) => $v );
		$result = Outpost_Collection_Endpoint::check_permission( self::k1() );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertTrue( $result );
	}
}
