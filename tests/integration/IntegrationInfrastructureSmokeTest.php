<?php
/**
 * Verify the wp-env integration bootstrap and its WireMock sidecar.
 *
 * @package Outpost\Tests\Integration
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class IntegrationInfrastructureSmokeTest extends TestCase {

	public function test_wordpress_is_loaded(): void {
		$this->assertTrue( function_exists( 'wp_safe_remote_get' ) );
		$this->assertTrue( function_exists( 'register_post_type' ) );
	}

	public function test_outpost_plugin_is_loaded(): void {
		$this->assertTrue( class_exists( 'Outpost_Mock_Server_Filter' ) );
		$this->assertTrue( defined( 'OUTPOST_VERSION' ) );
	}

	public function test_mock_server_url_constant_is_promoted_from_env(): void {
		$this->assertTrue( defined( 'OUTPOST_TEST_MOCK_SERVER_URL' ) );
		$url = getenv( 'OUTPOST_TEST_MOCK_SERVER_URL' );
		if ( false === $url || '' === $url ) {
			$host = gethostbyname( 'host.docker.internal' );
			$url  = 'host.docker.internal' === $host ? 'http://172.17.0.1:8080' : 'http://host.docker.internal:8080';
		}
		$this->assertSame( $url, OUTPOST_TEST_MOCK_SERVER_URL );
	}

	public function test_wiremock_admin_endpoint_is_reachable(): void {
		$this->assertTrue( defined( 'OUTPOST_TEST_MOCK_SERVER_URL' ) );
		$health_url = rtrim( OUTPOST_TEST_MOCK_SERVER_URL, '/' ) . '/__admin/health';
		$response   = wp_remote_get( $health_url, array( 'timeout' => 10 ) );
		$this->assertFalse( is_wp_error( $response ), is_wp_error( $response ) ? $response->get_error_message() : '' );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
	}

	public function test_outpost_filter_registered_when_constant_defined(): void {
		$this->assertTrue( defined( 'OUTPOST_TEST_MOCK_SERVER_URL' ) );
		$this->assertNotFalse( has_filter( 'pre_http_request', array( 'Outpost_Mock_Server_Filter', 'maybe_rewrite' ) ) );
	}
}
