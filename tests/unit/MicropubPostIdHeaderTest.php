<?php
/**
 * Outpost_Micropub_Bridges::add_post_id_header() names the post a Micropub
 * create made, so the play composer can send the session to
 * `outpost/v1/play-session`.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Micropub_Bridges;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Each test runs alone: it defines MICROPUB_NAMESPACE, which the rest of the
 * unit suite runs without.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class MicropubPostIdHeaderTest extends \WP_Mock\Tools\TestCase {

	public function setUp(): void {
		WP_Mock::setUp();
		if ( ! defined( 'MICROPUB_NAMESPACE' ) ) {
			define( 'MICROPUB_NAMESPACE', 'micropub/1.0' );
		}
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function create( int $status = 201, string $route = '/micropub/1.0/endpoint' ): array {
		return array(
			new WP_REST_Response( array( 'ID' => 9000501 ), $status ),
			new WP_REST_Request( 'POST', $route ),
		);
	}

	public function test_a_create_names_the_post_for_its_author(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_post', 9000501 )->andReturn( true );
		[ $response, $request ] = self::create();

		$result = Outpost_Micropub_Bridges::add_post_id_header( $response, array(), $request );

		$this->assertSame( '9000501', $result->get_headers()['X-Outpost-Post-Id'] ?? null );
		$this->assertSame( 'private, no-store', $result->get_headers()['Cache-Control'] ?? null );
	}

	public function test_no_header_when_the_user_cannot_edit_the_post(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_post', 9000501 )->andReturn( false );
		[ $response, $request ] = self::create();

		$result = Outpost_Micropub_Bridges::add_post_id_header( $response, array(), $request );

		$this->assertArrayNotHasKey( 'X-Outpost-Post-Id', $result->get_headers() );
	}

	public function test_no_header_outside_a_micropub_create(): void {
		WP_Mock::userFunction( 'current_user_can' )->never();
		foreach ( array( self::create( 200 ), self::create( 201, '/wp/v2/posts' ) ) as [ $response, $request ] ) {
			$result = Outpost_Micropub_Bridges::add_post_id_header( $response, array(), $request );
			$this->assertArrayNotHasKey( 'X-Outpost-Post-Id', $result->get_headers() );
		}
	}
}
