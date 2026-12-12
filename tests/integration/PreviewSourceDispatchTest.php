<?php
/**
 * Preview REST dispatch with in-process HTTP responses.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewSourceDispatchTest extends TestCase {

	private const ARTICLE = 'https://example.org/article';
	private const TRACK   = 'https://open.spotify.com/track/0000000000000000000000';

	private int $editor = 0;
	private $previous_cookie;
	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();
		$this->previous_cookie          = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		$GLOBALS['wp_rest_auth_cookie'] = false;
		$id                             = wp_insert_user(
			array(
				'user_login' => uniqid( 'preview_editor_' ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			)
		);
		$this->assertIsInt( $id );
		$this->editor = $id;
		wp_set_current_user( $id );
		add_filter( 'outpost_resolve_host_ips', array( $this, 'resolve' ), 10, 2 );
		add_filter( 'pre_http_request', array( $this, 'reply' ), 0, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'reply' ), 0 );
		remove_filter( 'outpost_resolve_host_ips', array( $this, 'resolve' ) );
		$GLOBALS['wp_rest_auth_cookie'] = $this->previous_cookie;
		wp_set_current_user( 0 );
		if ( $this->editor ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			delete_transient( 'outpost_preview_rl_' . $this->editor );
			wp_delete_user( $this->editor );
		}
		parent::tearDown();
	}

	public function resolve( array $ips, string $host ): array {
		return in_array( $host, array( 'example.org', 'open.spotify.com' ), true ) ? array( '93.184.216.34' ) : array();
	}

	public function reply( $pre, array $args, string $url ): array {
		$this->requests[] = $url;
		$html             = self::ARTICLE === $url;
		return array(
			'headers'  => array( 'content-type' => $html ? 'text/html' : 'application/json' ),
			'body'     => $html ? '<p>Sample article</p>' : '{"title":"Sample track","thumbnail_url":"https://example.org/photo.jpg"}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
		);
	}

	private function preview( string $url, ?string $id = null ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/outpost/v1/preview' );
		$request->set_param( 'url', $url );
		if ( null !== $id ) {
			$request->set_param( 'source_id', $id );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_legacy_path_preserved_when_no_concrete_source_matches(): void {
		$response = $this->preview( self::ARTICLE );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( self::ARTICLE ), $this->requests );
		$this->assertSame(
			array(
				'html'        => '<p>Sample article</p>',
				'finalUrl'    => self::ARTICLE,
				'contentType' => 'text/html',
			),
			$response->get_data()
		);
	}

	public function test_explicit_unknown_uses_url_detection(): void {
		$response = $this->preview( self::TRACK, 'unknown' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'spotify', $response->get_data()['source_id'] );
		$this->assertSame( array( 'https://open.spotify.com/oembed?url=' . rawurlencode( self::TRACK ) ), $this->requests );
	}

	public function test_local_recipe_target_is_refused_before_http(): void {
		$local = static function ( array $caps, string $id ): array {
			if ( 'spotify' === $id ) {
				$caps['recipe']['endpoint'] = 'http://localhost/oembed?url={url}';
			}
			return $caps;
		};
		add_filter( 'outpost_source_capabilities', $local, 10, 2 );
		try {
			$response = $this->preview( self::TRACK, 'spotify' );
			$this->assertSame( 502, $response->get_status() );
			$this->assertSame( 'fetch_failed', $response->get_data()['code'] );
			$this->assertSame( array(), $this->requests );
		} finally {
			remove_filter( 'outpost_source_capabilities', $local );
		}
	}

	public function test_oembed_dispatch_returns_extracted_shape(): void {
		$response = $this->preview( self::TRACK );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'https://open.spotify.com/oembed?url=' . rawurlencode( self::TRACK ) ), $this->requests );
		$data = $response->get_data();
		$this->assertSame( self::TRACK, $data['source_url'] );
		$this->assertSame( 'spotify', $data['source_id'] );
		$this->assertSame( 'Sample track', $data['raw']['title'] );
		$this->assertSame( 'Sample track', $data['extracted']['p-name'] );
		$this->assertSame( 'https://example.org/photo.jpg', $data['extracted']['u-photo'] );
		$this->assertSame( self::TRACK, $data['extracted']['u-listen-of'] );
		$this->assertSame( array(), $data['warnings'] );
	}
}
