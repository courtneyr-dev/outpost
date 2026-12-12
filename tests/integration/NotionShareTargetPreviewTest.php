<?php
/**
 * G8b — integration test: Notion API in share-target preview.
 *
 * @package Outpost\Tests\Integration
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_Credentials_Store;
use Outpost_Mock_Server;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

/**
 * @coversNothing
 */
final class NotionShareTargetPreviewTest extends TestCase {

	private const NOTION_PAGE_ID  = 'aaaaaaaa11112222333344445555aaaa';
	private const NOTION_PAGE_URL = 'https://www.notion.so/Workspace-aaaaaaaa11112222333344445555aaaa';

	private int $test_user_id = 0;
	private $previous_cookie;
	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();
		$this->previous_cookie = $GLOBALS['wp_rest_auth_cookie'] ?? null;

		// Real WP user with edit_posts capability — REST permission_callback
		// gates on this. Direct wp_insert_user keeps tests independent of
		// WP_UnitTestCase factory inheritance (matches PR #65/#66 pattern
		// of extending plain TestCase).
		$id = wp_insert_user(
			array(
				'user_login' => 'g8b_test_' . uniqid(),
				'user_pass'  => wp_generate_password( 24, true ),
				'user_email' => 'g8b_' . uniqid() . '@example.test',
				'role'       => 'editor',
			)
		);
		$this->assertIsInt( $id );
		$this->test_user_id = $id;
		wp_set_current_user( $this->test_user_id );

		// Arrive the way the PWA does: IndieAuth verified a bearer token
		// issued to this site's Outpost client. Connected Notion enrichment
		// is reserved for that client (T10-S3-06; ConnectedAccountReadsTest
		// covers every other caller).
		$GLOBALS['wp_rest_auth_cookie'] = false;
		add_filter( 'indieauth_response', array( self::class, 'outpost_pwa_response' ) );
		add_filter( 'indieauth_scopes', array( self::class, 'outpost_pwa_scopes' ) );
	}

	/** @return array<string, string> */
	public static function outpost_pwa_response(): array {
		return array(
			'client_id' => \Outpost_Client_Identity::outpost_client_id(),
			'scope'     => 'create update media',
		);
	}

	/** @return string[] */
	public static function outpost_pwa_scopes(): array {
		return array( 'create', 'update', 'media' );
	}

	protected function tearDown(): void {
		remove_filter( 'indieauth_response', array( self::class, 'outpost_pwa_response' ) );
		remove_filter( 'indieauth_scopes', array( self::class, 'outpost_pwa_scopes' ) );
		if ( $this->test_user_id > 0 ) {
			delete_transient( 'outpost_preview_rl_' . $this->test_user_id );
			Outpost_Credentials_Store::delete( 'notion', $this->test_user_id );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->test_user_id );
			$this->test_user_id = 0;
		}
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_auth_cookie'] = $this->previous_cookie;
		parent::tearDown();
	}

	/**
	 * Build a WP_REST_Request matching what the PWA composer sends to
	 * /wp-json/outpost/v1/preview. The body carries the shared URL; the
	 * user and the verified Outpost client come from setUp().
	 */
	private function build_preview_request( string $url ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/preview' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'url' => $url ) ) );
		return $request;
	}

	/**
	 * Connected user shares a Notion URL; integration has access.
	 * Asserts the structured authenticated_source='notion' shape with
	 * page title, icon, and block-count from the WireMock-backed API.
	 *
	 * @test
	 */
	public function connected_user_gets_structured_notion_preview(): void {
		Outpost_Mock_Server::reset();
		Outpost_Mock_Server::stub_from_fixture( 'notion/page-success-full.json' );
		Outpost_Mock_Server::stub_from_fixture( 'notion/blocks-success.json' );

		$persisted = Outpost_Credentials_Store::set(
			'notion',
			array( 'access_token' => 'mock-access-token-g8b' ),
			$this->test_user_id
		);
		$this->assertTrue( $persisted, 'Failed to persist mock Notion credentials.' );

		$request  = $this->build_preview_request( self::NOTION_PAGE_URL );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( 'notion', $data['authenticated_source'] ?? null );
		$this->assertSame( 'ok', $data['authenticated_status'] ?? null );

		$extracted = $data['extracted'] ?? array();
		$this->assertIsArray( $extracted );
		$this->assertSame( 'Sample Notion Page', $extracted['p-name'] );
		$this->assertSame( '📝', $extracted['notion-icon'] );
		$this->assertGreaterThanOrEqual( 1, (int) ( $extracted['notion-block-count'] ?? 0 ) );
	}

	/**
	 * Connected user shares a Notion page the integration hasn't been
	 * granted access to. Notion API returns 404; the endpoint responds
	 * with HTTP 200 + authenticated_status='page_not_shared' so the
	 * composer can render a hint instead of a hard error.
	 *
	 * @test
	 */
	public function connected_user_unshared_page_surfaces_notice_and_falls_through(): void {
		Outpost_Mock_Server::reset();
		Outpost_Mock_Server::stub_from_fixture( 'notion/page-not-found.json' );

		$persisted = Outpost_Credentials_Store::set(
			'notion',
			array( 'access_token' => 'mock-access-token-g8b' ),
			$this->test_user_id
		);
		$this->assertTrue( $persisted );

		$request  = $this->build_preview_request( self::NOTION_PAGE_URL );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'page_not_shared', $data['authenticated_status'] ?? null );
		$this->assertNotEmpty( $data['authenticated_message'] ?? '' );

		$warnings = $data['warnings'] ?? array();
		$this->assertIsArray( $warnings );
		$this->assertNotEmpty( $warnings );
		$this->assertSame( 'outpost_notion_page_not_shared', $warnings[0]['code'] ?? null );
	}

	/**
	 * Non-Notion URL (Spotify) shared while the user happens to have
	 * Notion credentials persisted. The preview endpoint must dispatch
	 * to the Spotify source path, NOT the Notion authenticated branch.
	 * Asserts source_id='spotify' and absent authenticated_* fields.
	 *
	 * @test
	 */
	public function non_notion_url_routes_unchanged(): void {
		Outpost_Mock_Server::reset();
		Outpost_Mock_Server::stub_from_fixture( 'notion/spotify-oembed-track.json' );

		// Notion creds exist but should be ignored — Spotify is unauthenticated.
		Outpost_Credentials_Store::set(
			'notion',
			array( 'access_token' => 'mock-access-token-g8b' ),
			$this->test_user_id
		);

		$spotify_url = 'https://open.spotify.com/track/0000000000000000000000';
		$request     = $this->build_preview_request( $spotify_url );
		$response    = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'spotify', $data['source_id'] ?? null );
		$this->assertArrayNotHasKey( 'authenticated_source', $data );
		$this->assertArrayNotHasKey( 'authenticated_status', $data );

		$extracted = $data['extracted'] ?? array();
		$this->assertIsArray( $extracted );
		$this->assertSame( 'Sample Track', $extracted['p-name'] ?? null );
	}

	private function public_preview(): \WP_REST_Response {
		$resolve = static fn() => array( '93.184.216.34' );
		$reply   = function ( $pre, $args, $url ): array {
			$this->requests[] = $url;
			if ( self::NOTION_PAGE_URL === $url ) {
				return array(
					'headers'  => array( 'content-type' => 'text/html' ),
					'body'     => '<html><head><meta property="og:title" content="Public page"></head></html>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
				);
			}
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => '{}',
				'response' => array(
					'code'    => 503,
					'message' => 'Unavailable',
				),
			);
		};
		add_filter( 'outpost_resolve_host_ips', $resolve );
		add_filter( 'pre_http_request', $reply, 0, 3 );
		try {
			return rest_get_server()->dispatch( $this->build_preview_request( self::NOTION_PAGE_URL ) );
		} finally {
			remove_filter( 'pre_http_request', $reply, 0 );
			remove_filter( 'outpost_resolve_host_ips', $resolve );
		}
	}

	private function assert_public_preview( \WP_REST_Response $response ): void {
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'notion', $data['source_id'] );
		$this->assertSame( 'Public page', $data['extracted']['p-name'] );
		$this->assertSame( self::NOTION_PAGE_URL, $data['extracted']['u-bookmark-of'] );
		$this->assertArrayNotHasKey( 'authenticated_source', $data );
		$this->assertArrayNotHasKey( 'authenticated_status', $data );
	}

	public function test_disconnected_user_falls_through_to_og_title(): void {
		$response = $this->public_preview();
		$this->assertSame( array( self::NOTION_PAGE_URL ), $this->requests );
		$this->assert_public_preview( $response );
	}

	public function test_anonymous_request_is_refused_before_any_fetch(): void {
		remove_filter( 'indieauth_response', array( self::class, 'outpost_pwa_response' ) );
		remove_filter( 'indieauth_scopes', array( self::class, 'outpost_pwa_scopes' ) );
		wp_set_current_user( 0 );
		$response = $this->public_preview();
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_notion_transport_failure_falls_through(): void {
		$this->assertTrue( Outpost_Credentials_Store::set( 'notion', array( 'access_token' => 'mock-access-token-g8b' ), $this->test_user_id ) );
		$response = $this->public_preview();
		$this->assertSame( array( 'https://api.notion.com/v1/pages/' . self::NOTION_PAGE_ID, self::NOTION_PAGE_URL ), $this->requests );
		$this->assert_public_preview( $response );
	}
}
