<?php
/**
 * Unit tests for Outpost_Collection_Endpoint while Post Kinds' writer is absent.
 *
 * Post Kinds inactive, or a Post Kinds older than 1.11.0, leaves
 * `PKIW\Integrations\Games_Collector_Writer` undefined. The flow then explains
 * why and writes nothing. This class runs in the main test process, where the
 * stand-in writer is never loaded; the first assertion of each test proves it.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Collection_Endpoint;
use WP_Error;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Response;

final class CollectionEndpointPkiwAbsentTest extends \WP_Mock\Tools\TestCase {

	private const WRITER = 'PKIW\\Integrations\\Games_Collector_Writer';

	public function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static fn( $v ) => is_string( $v ) ? trim( $v ) : ''
		);
		foreach ( array( 'wp_insert_post', 'wp_update_post', 'add_post_meta', 'update_post_meta', 'rest_do_request' ) as $write ) {
			WP_Mock::userFunction( $write )->never();
		}
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function assert_writer_absent(): void {
		$this->assertTrue( class_exists( Outpost_Collection_Endpoint::class ), 'The collection endpoint must load.' );
		$this->assertFalse( class_exists( self::WRITER, false ), 'Fixture: the Post Kinds writer must be absent in this process.' );
	}

	public function test_a_write_explains_that_post_kinds_is_needed(): void {
		$this->assert_writer_absent();
		$request = new WP_REST_Request( 'POST', '/outpost/v1/collection' );
		$request->set_param( 'client_uuid', '00000000-0000-4000-8000-000000000001' );
		$request->set_param( 'title', 'Harbor Lights: Lone Keeper' );
		$request->set_param( 'game_ref', '{"ids":["bgg:boardgameexpansion:9000004"]}' );

		$result = Outpost_Collection_Endpoint::handle_request( $request );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'post_kinds_inactive', $result->get_error_code() );
		$this->assertSame( array( 'status' => 501 ), $result->get_error_data() );
		$this->assertStringContainsString( 'Post Kinds for IndieWeb', $result->get_error_message() );
		$this->assertFalse( class_exists( self::WRITER, false ), 'Nothing may autoload a writer.' );
	}

	public function test_status_reports_unavailable_with_the_reason(): void {
		$this->assert_writer_absent();
		$result = Outpost_Collection_Endpoint::handle_status( new WP_REST_Request( 'POST', '/outpost/v1/collection/status' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 200, $result->get_status() );
		$data = (array) $result->get_data();
		$this->assertFalse( $data['available'] );
		$this->assertSame( 'post_kinds_inactive', $data['code'] );
		$this->assertNotSame( '', $data['message'] );
	}
}
