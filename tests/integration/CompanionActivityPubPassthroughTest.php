<?php
/**
 * Exercise Micropub's local-media create and ActivityPub's gallery transformation.
 *
 * @package Outpost\Tests\Integration
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class CompanionActivityPubPassthroughTest extends TestCase {

	private bool $supported    = false;
	private int $previous_user = 0;
	private array $hooks       = array();
	private array $images      = array();
	private int $post_id       = 0;
	private int $author        = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->previous_user = get_current_user_id();
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			$this->hooks[ $name ] = clone $hook;
		}
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'offline_fixture' ), PHP_INT_MAX );
		require_once WP_PLUGIN_DIR . '/micropub/micropub.php';
		require_once WP_PLUGIN_DIR . '/activitypub/activitypub.php';
		$this->author = wp_insert_user(
			array(
				'user_login' => uniqid( 'photo_author_' ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'author',
			)
		);
		wp_set_current_user( $this->author );
		$this->supported = post_type_supports( 'post', 'activitypub' );
		add_post_type_support( 'post', 'activitypub' );
	}

	protected function tearDown(): void {
		if ( ! $this->supported ) {
			remove_post_type_support( 'post', 'activitypub' );
		}
		foreach ( $this->images as $id ) {
			wp_delete_attachment( $id, true );
		}
		if ( $this->post_id ) {
			wp_delete_post( $this->post_id, true );
		}
		wp_set_current_user( $this->previous_user );
		if ( $this->author ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->author );
		}
		$GLOBALS['wp_filter'] = $this->hooks;
		parent::tearDown();
	}

	private function publish( array $alts ): array {
		$urls = array();
		foreach ( $alts as $index => $alt ) {
			$file = wp_upload_bits( uniqid( 'gallery-' ) . '.jpg', null, file_get_contents( dirname( __DIR__ ) . '/fixtures/sample-photo-200x200.jpg' ) );
			$this->assertFalse( $file['error'] );
			$id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => 'Fixture ' . $index,
					'post_status'    => 'inherit',
					'menu_order'     => $index,
				),
				$file['file']
			);
			$this->assertGreaterThan( 0, $id );
			$this->images[] = $id;
			$urls[]         = wp_get_attachment_url( $id );
		}
		$properties = array(
			'content' => array( 'Gallery fixture' ),
			'photo'   => $urls,
		);
		if ( array( null ) !== $alts ) {
			$properties['mp-photo-alt'] = $alts;
		}
		$input   = array(
			'type'       => array( 'h-entry' ),
			'properties' => $properties,
		);
		$request = new \WP_REST_Request( 'POST', '/micropub/1.0/endpoint' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $input ) );
		$scopes = static fn() => array( 'create', 'media' );
		$auth   = static fn() => array(
			'client_id' => home_url( '/post/' ),
			'scope'     => 'create media',
		);
		$read   = function ( $input, $args ) {
			$this->post_id = (int) $args['ID'];
		};
		add_filter( 'indieauth_scopes', $scopes, PHP_INT_MAX );
		add_filter( 'indieauth_response', $auth, PHP_INT_MAX );
		add_action( 'after_micropub', $read, 99, 2 );
		try {
			$controller = new \Micropub\Rest\Endpoint_Controller();
			$this->assertTrue( $controller->create_item_permissions_check( $request ) );
			$response = $controller->create_item( $request );
		} finally {
			remove_filter( 'indieauth_scopes', $scopes, PHP_INT_MAX );
			remove_filter( 'indieauth_response', $auth, PHP_INT_MAX );
			remove_action( 'after_micropub', $read, 99 );
		}
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertGreaterThan( 0, $this->post_id );
		$this->assertSame( get_permalink( $this->post_id ), $response->get_headers()['Location'] );
		$post = get_post( $this->post_id );
		$this->assertStringContainsString( '[gallery', \Micropub\Render::generate_post_content( $post->post_content, $input ) );
		foreach ( $this->images as $id ) {
			$this->assertSame( $this->post_id, (int) wp_get_post_parent_id( $id ) );
		}
		$object = \Activitypub\Transformer\Post::transform( $post )->to_object();
		$media = $object->get_attachment();
		$this->assertCount( count( $alts ), $media );
		$this->assertSame( $urls, array_column( $media, 'url' ) );
		return $media;
	}

	/** @test */
	public function single_photo_alt_text_passes_through_to_ap_attachment_name(): void {
		$alt   = 'A red apple on a wooden table';
		$media = $this->publish( array( $alt ) );
		$this->assertSame( $alt, get_post_meta( $this->images[0], '_wp_attachment_image_alt', true ) );
		$this->assertSame( $alt, $media[0]['name'] );
	}

	/** @test */
	public function four_image_gallery_passes_through_with_correct_alt_per_image(): void {
		$alts  = array( 'First', 'Second', 'Third', 'Fourth' );
		$media = $this->publish( $alts );
		foreach ( $this->images as $index => $id ) {
			$this->assertSame( $alts[ $index ], get_post_meta( $id, '_wp_attachment_image_alt', true ) );
			$this->assertSame( $alts[ $index ], $media[ $index ]['name'] );
		}
	}

	public function test_gallery_respects_the_posts_activitypub_limit(): void {
		$this->publish( array( 'First', 'Second', 'Third', 'Fourth' ) );
		$post = get_post( $this->post_id );
		update_post_meta( $post->ID, 'activitypub_max_image_attachments', 2 );
		$object = \Activitypub\Transformer\Post::transform( $post )->to_object();
		$this->assertSame( array( 'First', 'Second' ), array_column( $object->get_attachment(), 'name' ) );
		update_post_meta( $post->ID, 'activitypub_max_image_attachments', 0 );
		$object = \Activitypub\Transformer\Post::transform( $post )->to_object();
		$this->assertEmpty( $object->get_attachment() );
	}

	public function test_only_selected_local_images_follow_the_outpost_post(): void {
		$this->publish( array( 'First', 'Second', 'Third', 'Fourth' ) );
		$post = get_post( $this->post_id );
		$urls = array_map( 'wp_get_attachment_url', $this->images );
		wp_update_post( array( 'ID' => $this->images[1], 'post_parent' => 0 ) );
		update_post_meta( $post->ID, 'mf2_photo', array( $urls[0], $urls[1], array( 'value' => $urls[3] ), $urls[3], 'https://example.test/external.jpg' ) );
		$existing = array( array( 'id' => $this->images[0] ) );
		$expected = array( $existing[0], array( 'id' => $this->images[3] ) );
		$this->assertSame( $expected, \Outpost_Micropub_Bridges::gallery_attachments( $existing, $post ) );
		update_post_meta( $post->ID, 'micropub_auth_response', array( 'client_id' => home_url( '/other/' ) ) );
		$this->assertSame( $existing, \Outpost_Micropub_Bridges::gallery_attachments( $existing, $post ) );
	}

	/** @test */
	public function missing_alt_text_leaves_metadata_absent(): void {
		$media = $this->publish( array( null ) );
		$this->assertFalse( metadata_exists( 'post', $this->images[0], '_wp_attachment_image_alt' ) );
		$this->assertArrayNotHasKey( 'name', $media[0] );
	}

	/** @test */
	public function decorative_alt_text_persists_as_empty_string(): void {
		$media = $this->publish( array( '' ) );
		$this->assertTrue( metadata_exists( 'post', $this->images[0], '_wp_attachment_image_alt' ) );
		$this->assertSame( '', get_post_meta( $this->images[0], '_wp_attachment_image_alt', true ) );
		$this->assertArrayNotHasKey( 'name', $media[0] );
	}

	/** @test */
	public function without_outpost_bridge_alt_text_is_lost(): void {
		$bridge = array( 'Outpost_Micropub_Bridges', 'apply_bridges' );
		$this->assertTrue( remove_action( 'after_micropub', $bridge, 20 ) );
		try {
			$media = $this->publish( array( 'A red apple on a wooden table' ) );
			$this->assertFalse( metadata_exists( 'post', $this->images[0], '_wp_attachment_image_alt' ) );
			$this->assertArrayNotHasKey( 'name', $media[0] );
		} finally {
			add_action( 'after_micropub', $bridge, 20, 2 );
		}
	}
}
