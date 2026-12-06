<?php
/**
 * Unit tests for the catalog parameters on Outpost_Media_Lookup_Endpoint.
 *
 * POST outpost/v1/lookup forwards `source`, `type` and `id` to Post Kinds for
 * IndieWeb's `/lookup/game` route, but only while that route accepts
 * `source=local` (the Games Collector integration in post-kinds-for-indieweb
 * `f7ac7f78`, `includes/integrations/class-games-collector.php`). Rows PKIW
 * returns for `source=local` come back labeled as catalog records.
 *
 * Outpost never reads `gc_game` posts or `_gc_` meta. The fake PKIW below
 * stands in for `rest_do_request` and answers the way PKIW `f7ac7f78` does:
 * a search returns one row per published, password-free record, and an ID
 * lookup answers 404 for missing and unreadable records alike. No test here
 * reaches BoardGameGeek or any other provider.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W1 Harbor Lights, bgg:boardgame:9000001, year 1998
 *   FX-W2 Harbor Lights, bgg:boardgame:9000002, year 2021
 *   FX-C1 9000101  FX-W1  publish                   (public record)
 *   FX-C2 9000102  FX-W1  publish                   (second copy)
 *   FX-C3 9000103  FX-W2  publish                   (same title, other work)
 *   FX-C4 9000104  FX-W3  draft
 *   FX-C5 9000105  FX-W5  private
 *   FX-C6 9000106  FX-W11 publish, password `fixture-pass`
 *
 * The parity tests (Post Kinds inactive, Games Collector inactive) assert
 * full responses as `main` (`e338f3e1`) produces them; they pass on `main`
 * unchanged.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Media_Lookup_Endpoint;
use WP_Error;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Response;

final class MediaLookupCatalogSourceTest extends \WP_Mock\Tools\TestCase {

	private const GAME_ROUTE = '/post-kinds-indieweb/v1/lookup/game';

	/** Catalog record post IDs (FX-C1 to FX-C6). */
	private const C1 = 9000101;
	private const C2 = 9000102;
	private const C3 = 9000103;
	private const C4 = 9000104;
	private const C5 = 9000105;
	private const C6 = 9000106;

	/** A catalog record ID no fixture uses. */
	private const MISSING = 9000199;

	/** @var array<int, WP_REST_Request> Inner requests the fake PKIW received. */
	private array $dispatched = array();

	public function setUp(): void {
		WP_Mock::setUp();
		$this->dispatched = array();
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	// --- helpers ------------------------------------------------------------

	/**
	 * @param array<string, string> $params
	 */
	private function request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/lookup' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * Every parameter an inner request carries.
	 *
	 * @return array<string, mixed>
	 */
	private function params_of( WP_REST_Request $request ): array {
		$prop = new \ReflectionProperty( WP_REST_Request::class, 'params' );
		$params = $prop->getValue( $request );
		return is_array( $params ) ? $params : array();
	}

	/**
	 * Sanitizers, filters, rate limit and response wrapping for a request
	 * that reaches the inner dispatch.
	 */
	private function prime_common(): void {
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_transient' )->andReturn( false );
		WP_Mock::userFunction( 'set_transient' )->andReturn( true );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? trim( $v ) : $v
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ) : ''
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			static fn( $tag, $value ) => $value
		);
		WP_Mock::userFunction( 'rest_ensure_response' )->andReturnUsing(
			static fn( $data ) => new WP_REST_Response( $data )
		);
		// No provider is ever reached from these tests.
		foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request' ) as $http ) {
			WP_Mock::userFunction( $http )->never();
		}
	}

	/**
	 * Post Kinds active, with `/lookup/game` accepting the given sources.
	 *
	 * @param array<int, string>|null $sources  Null: the route isn't registered.
	 * @param callable|null           $dispatch Inner-request answer; default the fake PKIW.
	 */
	private function prime_pkiw( ?array $sources, ?callable $dispatch = null ): void {
		$this->prime_common();
		WP_Mock::userFunction( 'is_plugin_active' )->andReturn( true );

		$routes = array();
		if ( null !== $sources ) {
			$routes[ self::GAME_ROUTE ] = array(
				array(
					'methods' => array( 'GET' => true ),
					'args'    => array(
						'q'      => array(
							'required' => false,
							'type'     => 'string',
						),
						'source' => array(
							'required' => false,
							'type'     => 'string',
							'default'  => 'bgg',
							'enum'     => $sources,
						),
						'type'   => array(
							'required' => false,
							'type'     => 'string',
							'default'  => 'boardgame',
							'enum'     => array( 'boardgame', 'videogame' ),
						),
						'id'     => array(
							'required' => false,
							'type'     => 'string',
						),
					),
				),
			);
		}
		$server = new class( $routes ) extends \WP_REST_Server {
			/** @var array<string, mixed> */
			private array $routes;

			/**
			 * @param array<string, mixed> $routes
			 */
			public function __construct( array $routes ) {
				$this->routes = $routes;
			}

			/**
			 * @param string $route_namespace
			 * @return array<string, mixed>
			 */
			public function get_routes( $route_namespace = '' ) {
				return $this->routes;
			}
		};
		WP_Mock::userFunction( 'rest_get_server' )->andReturn( $server );

		$dispatch = $dispatch ?? fn( WP_REST_Request $inner ): WP_REST_Response => $this->fake_pkiw( $inner );
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			function ( $inner ) use ( $dispatch ) {
				$this->dispatched[] = $inner;
				return $dispatch( $inner );
			}
		);
	}

	/**
	 * Post Kinds inactive: the 501 gate answers and nothing is dispatched.
	 */
	private function prime_pkiw_inactive(): void {
		WP_Mock::userFunction( 'is_plugin_active' )->andReturn( false );
		WP_Mock::userFunction( 'get_plugins' )->andReturn( array() );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? trim( $v ) : $v
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ) : ''
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			static fn( $tag, $value ) => $value
		);
		WP_Mock::userFunction( 'rest_do_request' )->never();
		WP_Mock::userFunction( 'rest_get_server' )->never();
		WP_Mock::userFunction( 'set_transient' )->never();
	}

	/**
	 * The catalog behind the fake PKIW: post ID => record.
	 *
	 * @return array<int, array{title: string, status: string, password: string, bgg_id: string, year: string}>
	 */
	private function catalog(): array {
		return array(
			self::C1 => array( 'title' => 'Harbor Lights', 'status' => 'publish', 'password' => '', 'bgg_id' => '9000001', 'year' => '1998' ),
			self::C2 => array( 'title' => 'Harbor Lights', 'status' => 'publish', 'password' => '', 'bgg_id' => '9000001', 'year' => '' ),
			self::C3 => array( 'title' => 'Harbor Lights', 'status' => 'publish', 'password' => '', 'bgg_id' => '9000002', 'year' => '' ),
			self::C4 => array( 'title' => 'Harbor Lights: Storm Season', 'status' => 'draft', 'password' => '', 'bgg_id' => '9000003', 'year' => '' ),
			self::C5 => array( 'title' => 'Lantern Wardens Core Rulebook', 'status' => 'private', 'password' => '', 'bgg_id' => '9000005', 'year' => '' ),
			self::C6 => array( 'title' => 'Glasshouse Garden', 'status' => 'publish', 'password' => 'fixture-pass', 'bgg_id' => '9000010', 'year' => '' ),
		);
	}

	/**
	 * One PKIW local row, shaped as `Games_Collector::describe()` builds it.
	 *
	 * @return array<string, mixed>
	 */
	private function local_row( int $post_id ): array {
		$record = $this->catalog()[ $post_id ];
		return array(
			'id'          => $post_id,
			'title'       => $record['title'],
			'year'        => $record['year'],
			'type'        => '',
			'source'      => 'local',
			'provider'    => 'bgg',
			'provider_id' => $record['bgg_id'],
			'catalog'     => array(
				'plugin'  => 'games-collector',
				'post_id' => $post_id,
			),
		);
	}

	/**
	 * Answer an inner `/lookup/game` request the way PKIW `f7ac7f78` does.
	 */
	private function fake_pkiw( WP_REST_Request $inner ): WP_REST_Response {
		$this->assertSame( self::GAME_ROUTE, $inner->get_route() );
		$source = $inner->get_param( 'source' ) ?? 'bgg';

		if ( 'local' !== $source ) {
			// A BoardGameGeek search row (FX-W1), as PKIW enriches it.
			return new WP_REST_Response(
				array(
					array(
						'id'     => '9000001',
						'title'  => 'Harbor Lights',
						'year'   => '1998',
						'type'   => 'boardgame',
						'source' => 'bgg',
					),
				),
				200
			);
		}

		$readable = array_filter(
			$this->catalog(),
			static fn( array $r ): bool => 'publish' === $r['status'] && '' === $r['password']
		);

		$id = absint_like( $inner->get_param( 'id' ) );
		if ( $id > 0 ) {
			if ( ! isset( $readable[ $id ] ) ) {
				return new WP_REST_Response(
					array(
						'code'    => 'game_not_found',
						'message' => 'Game not found.',
						'data'    => array( 'status' => 404 ),
					),
					404
				);
			}
			return new WP_REST_Response( $this->local_row( $id ), 200 );
		}

		$q    = strtolower( trim( (string) $inner->get_param( 'q' ) ) );
		$rows = array();
		foreach ( $readable as $post_id => $record ) {
			if ( '' !== $q && false !== strpos( strtolower( $record['title'] ), $q ) ) {
				$rows[] = $this->local_row( $post_id );
			}
		}
		return new WP_REST_Response( $rows, 200 );
	}

	/**
	 * A labeled catalog row as Outpost returns it.
	 *
	 * @return array<string, mixed>
	 */
	private function labeled( int $post_id ): array {
		$record = $this->catalog()[ $post_id ];
		return array(
			'title'       => $record['title'],
			'cover'       => '',
			'creator'     => '',
			'year'        => $record['year'],
			'external_id' => '',
			'url'         => '',
			'source'      => 'local',
			'catalog'     => array(
				'plugin'  => 'games-collector',
				'post_id' => $post_id,
			),
			'provider'    => 'bgg',
			'provider_id' => $record['bgg_id'],
		);
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private function data_of( $result ): array {
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$data = $result->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	// --- forwarding ---------------------------------------------------------

	public function test_forwards_source_for_a_local_search(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local' ) )
		);

		$this->assertCount( 1, $this->dispatched );
		$this->assertSame(
			array( 'q' => 'Harbor Lights', 'source' => 'local' ),
			$this->params_of( $this->dispatched[0] )
		);
	}

	public function test_forwards_source_and_id_for_a_local_record_without_a_query(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => '', 'source' => 'local', 'id' => (string) self::C1 ) )
		);

		$this->assertCount( 1, $this->dispatched );
		$this->assertSame(
			array( 'q' => '', 'source' => 'local', 'id' => '9000101' ),
			$this->params_of( $this->dispatched[0] )
		);
	}

	public function test_forwards_source_type_and_id_for_a_provider_lookup(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request(
				array(
					'kind'   => 'game',
					'q'      => 'Harbor Lights',
					'source' => 'bgg',
					'type'   => 'boardgame',
					'id'     => '9000001',
				)
			)
		);

		$this->assertCount( 1, $this->dispatched );
		$this->assertSame(
			array( 'q' => 'Harbor Lights', 'source' => 'bgg', 'type' => 'boardgame', 'id' => '9000001' ),
			$this->params_of( $this->dispatched[0] )
		);
	}

	public function test_non_game_kinds_never_forward_catalog_parameters(): void {
		$this->prime_pkiw(
			array( 'bgg', 'rawg', 'local' ),
			static fn(): WP_REST_Response => new WP_REST_Response( array(), 200 )
		);

		Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'watch', 'q' => 'Inception', 'source' => 'local', 'id' => '9000101' ) )
		);

		$this->assertCount( 1, $this->dispatched );
		$this->assertSame( '/post-kinds-indieweb/v1/lookup/video', $this->dispatched[0]->get_route() );
		$this->assertSame(
			array( 'q' => 'Inception', 'type' => 'movie' ),
			$this->params_of( $this->dispatched[0] )
		);
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public function invalid_catalog_params(): array {
		return array(
			'unknown source'              => array( array( 'source' => 'steam' ), 'invalid_source' ),
			'type outside the route enum' => array( array( 'type' => 'movie' ), 'invalid_type' ),
			'zero local id'               => array( array( 'source' => 'local', 'id' => '0' ), 'invalid_id' ),
			'negative local id'           => array( array( 'source' => 'local', 'id' => '-9000101' ), 'invalid_id' ),
			'non-numeric local id'        => array( array( 'source' => 'local', 'id' => 'harbor' ), 'invalid_id' ),
			'path in provider id'         => array( array( 'id' => '../9000001' ), 'invalid_id' ),
		);
	}

	/**
	 * @dataProvider invalid_catalog_params
	 * @param array<string, string> $extra
	 */
	public function test_invalid_catalog_parameters_are_refused_before_dispatch( array $extra, string $code ): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array_merge( array( 'kind' => 'play', 'q' => 'Harbor Lights' ), $extra ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertSame( array(), $this->dispatched );
	}

	// --- labels and visibility ---------------------------------------------

	public function test_local_search_returns_only_public_records_labeled_as_catalog_records(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local' ) )
		);

		// FX-C1, FX-C2 (second copy) and FX-C3 (same title, other work) stay
		// three rows; draft FX-C4 never appears.
		$this->assertSame(
			array(
				'results'       => array(
					$this->labeled( self::C1 ),
					$this->labeled( self::C2 ),
					$this->labeled( self::C3 ),
				),
				'kind'          => 'play',
				'notConfigured' => false,
			),
			$this->data_of( $result )
		);
	}

	public function test_local_record_lookup_returns_one_labeled_row(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => '', 'source' => 'local', 'id' => (string) self::C1 ) )
		);

		$this->assertSame(
			array(
				'results'       => array( $this->labeled( self::C1 ) ),
				'kind'          => 'play',
				'notConfigured' => false,
			),
			$this->data_of( $result )
		);
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public function withheld_records(): array {
		return array(
			'draft FX-C4'               => array( self::C4 ),
			'private FX-C5'             => array( self::C5 ),
			'password-protected FX-C6'  => array( self::C6 ),
			'missing record'            => array( self::MISSING ),
		);
	}

	/**
	 * @dataProvider withheld_records
	 */
	public function test_withheld_and_missing_records_get_the_same_empty_answer( int $post_id ): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => '', 'source' => 'local', 'id' => (string) $post_id ) )
		);

		$this->assertSame(
			array(
				'results'       => array(),
				'kind'          => 'play',
				'notConfigured' => false,
			),
			$this->data_of( $result )
		);
		$this->assertSame( 'local', $this->dispatched[0]->get_param( 'source' ) );
	}

	public function test_local_rows_pkiw_did_not_label_are_dropped_and_links_cleared(): void {
		$good           = $this->local_row( self::C1 );
		$good['url']    = 'https://example.test/?post_type=gc_game&p=9000101';
		$good['cover']  = 'https://example.test/wp-content/uploads/fx-c1.jpg';
		$no_catalog     = $this->local_row( self::C2 );
		$wrong_plugin   = $this->local_row( self::C3 );
		$zero_post      = $this->local_row( self::C3 );
		$not_local      = $this->local_row( self::C2 );
		unset( $no_catalog['catalog'] );
		$wrong_plugin['catalog']['plugin'] = 'other-catalog';
		$zero_post['catalog']['post_id']   = 0;
		$not_local['source']               = 'bgg';
		$this->prime_pkiw(
			array( 'bgg', 'rawg', 'local' ),
			static fn(): WP_REST_Response => new WP_REST_Response( array( $no_catalog, $wrong_plugin, $zero_post, $not_local, $good ), 200 )
		);

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local' ) )
		);

		$this->assertSame( array( $this->labeled( self::C1 ) ), $this->data_of( $result )['results'] );
		$this->assertCount( 1, $this->dispatched );
	}

	public function test_provider_rows_are_not_labeled_as_catalog_records(): void {
		$this->prime_pkiw( array( 'bgg', 'rawg', 'local' ) );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'bgg' ) )
		);

		$this->assertSame(
			array(
				array(
					'title'       => 'Harbor Lights',
					'cover'       => '',
					'creator'     => '',
					'year'        => '1998',
					'external_id' => '9000001',
					'url'         => '',
				),
			),
			$this->data_of( $result )['results']
		);
	}

	// --- parity with main: Post Kinds inactive -----------------------------

	/**
	 * Requests carrying the new parameters, and the code `main` answers.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string, 2: int}>
	 */
	public function pkiw_inactive_cases(): array {
		return array(
			'local search'            => array( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local' ), 'post_kinds_inactive', 501 ),
			'local id with type'      => array( array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local', 'type' => 'boardgame', 'id' => '9000101' ), 'post_kinds_inactive', 501 ),
			'id without a query'      => array( array( 'kind' => 'play', 'q' => '', 'source' => 'local', 'id' => '9000101' ), 'invalid_query', 400 ),
			'unknown source'          => array( array( 'kind' => 'game', 'q' => 'Harbor Lights', 'source' => 'steam' ), 'post_kinds_inactive', 501 ),
			'bad id'                  => array( array( 'kind' => 'game', 'q' => 'Harbor Lights', 'id' => '../9000001' ), 'post_kinds_inactive', 501 ),
		);
	}

	/**
	 * @dataProvider pkiw_inactive_cases
	 * @param array<string, string> $params
	 */
	public function test_post_kinds_inactive_answers_as_main( array $params, string $code, int $status ): void {
		$this->prime_pkiw_inactive();

		$result = Outpost_Media_Lookup_Endpoint::handle_request( $this->request( $params ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$messages = array(
			'post_kinds_inactive' => 'Post Kinds for IndieWeb must be active to look up media.',
			'invalid_query'       => 'Search query must be between 2 and 200 characters.',
		);
		$this->assertSame( $messages[ $code ], $result->get_error_message() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
	}

	// --- parity with main: Games Collector inactive ------------------------

	/**
	 * Route states where PKIW takes no `source=local`.
	 *
	 * @return array<string, array{0: array<int, string>|null}>
	 */
	public function catalog_unavailable(): array {
		return array(
			'games collector inactive' => array( array( 'bgg', 'rawg' ) ),
			'no lookup/game route'     => array( null ),
		);
	}

	/**
	 * @dataProvider catalog_unavailable
	 * @param array<int, string>|null $sources
	 */
	public function test_without_the_local_source_only_q_is_forwarded_as_on_main( ?array $sources ): void {
		$requests = array(
			array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local' ),
			array( 'kind' => 'play', 'q' => 'Harbor Lights', 'source' => 'local', 'type' => 'boardgame', 'id' => '9000101' ),
			array( 'kind' => 'game', 'q' => 'Harbor Lights', 'source' => 'rawg' ),
			array( 'kind' => 'game', 'q' => 'Harbor Lights', 'source' => 'steam', 'type' => 'movie', 'id' => '../9000001' ),
		);
		$expected = array(
			'results'       => array(
				array(
					'title'       => 'Harbor Lights',
					'cover'       => '',
					'creator'     => '',
					'year'        => '1998',
					'external_id' => '9000001',
					'url'         => '',
				),
			),
			'notConfigured' => false,
		);

		$this->prime_pkiw( $sources );
		foreach ( $requests as $i => $params ) {
			$result = Outpost_Media_Lookup_Endpoint::handle_request( $this->request( $params ) );

			$this->assertSame(
				array(
					'results'       => $expected['results'],
					'kind'          => $params['kind'],
					'notConfigured' => false,
				),
				$this->data_of( $result ),
				'Request ' . $i
			);
			$this->assertSame( array( 'q' => 'Harbor Lights' ), $this->params_of( $this->dispatched[ $i ] ), 'Request ' . $i );
		}
		$this->assertCount( count( $requests ), $this->dispatched );
	}

	/**
	 * @dataProvider catalog_unavailable
	 * @param array<int, string>|null $sources
	 */
	public function test_without_the_local_source_an_id_does_not_lift_the_query_check( ?array $sources ): void {
		$this->prime_pkiw( $sources );

		$result = Outpost_Media_Lookup_Endpoint::handle_request(
			$this->request( array( 'kind' => 'play', 'q' => '', 'source' => 'local', 'id' => '9000101' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_query', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertSame( array(), $this->dispatched );
	}
}

/**
 * absint() for the fake PKIW, without WordPress.
 *
 * @param mixed $value
 */
function absint_like( $value ): int {
	return is_numeric( $value ) ? abs( (int) $value ) : 0;
}
