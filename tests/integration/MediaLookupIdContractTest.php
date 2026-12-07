<?php
/**
 * The lookup route's argument contract for an ID lookup.
 *
 * `/outpost/v1/lookup` registers `q` as required. WordPress checks
 * registered arguments before the permission callback, so the real REST
 * server answers a body without `q` with 400 rest_missing_callback_param
 * before Outpost's code runs. That refused the composer's ID lookups (the
 * library pick and "Link to the existing record"). An empty `q` is present,
 * passes the argument check and reaches the permission callback; the
 * handler then skips its length check when an `id` comes with it
 * (MediaLookupCatalogSourceTest). The client sends that empty `q`; the
 * route stays as it is for every other caller.
 *
 * Both requests are anonymous, so neither reaches the handler or Post
 * Kinds, and nothing is fetched.
 *
 * @package Outpost\Tests\Integration
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class MediaLookupIdContractTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'wp_insert_user' ) || ! class_exists( 'Outpost_Media_Lookup_Endpoint' ) ) {
			$this->markTestSkipped( 'Skipped under unit bootstrap. Run via `npm run test:integration` inside wp-env tests-cli.' );
		}
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	protected function tearDown(): void {
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $params Form fields.
	 * @return array{status: int, code: string}
	 */
	private function post( array $params ): array {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/lookup' );
		$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( $params );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		return array(
			'status' => $response->get_status(),
			'code'   => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
		);
	}

	/** @return array<string, array{0: array<string, string>}> */
	public static function id_lookups(): array {
		return array(
			'library pick (provider ID)' => array( array( 'kind' => 'play', 'source' => 'bgg', 'id' => '9000001' ) ),
			'link (catalog record)'      => array( array( 'kind' => 'play', 'source' => 'local', 'id' => '9000103' ) ),
		);
	}

	/**
	 * @dataProvider id_lookups
	 * @param array<string, string> $params
	 */
	public function test_an_id_lookup_without_q_is_refused_before_outpost_runs( array $params ): void {
		$this->assertSame(
			array( 'status' => 400, 'code' => 'rest_missing_callback_param' ),
			$this->post( $params )
		);
	}

	/**
	 * @dataProvider id_lookups
	 * @param array<string, string> $params
	 */
	public function test_an_id_lookup_with_an_empty_q_passes_the_argument_check( array $params ): void {
		$answer = $this->post( $params + array( 'q' => '' ) );
		// Past the argument check, the permission callback refuses the anonymous request.
		$this->assertSame( array( 'status' => 401, 'code' => 'rest_forbidden' ), $answer );
	}
}
