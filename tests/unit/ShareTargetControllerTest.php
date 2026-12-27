<?php
/**
 * Outpost_Share_Target_Controller unit tests — the photo-share fallback.
 *
 * A Web Share Target Level 2 POST that carries only files normally never
 * reaches PHP: the service worker parks the photos and redirects. When it
 * does reach PHP (no controlling worker yet), the controller must still
 * land the composer on the Photo tab, and must never touch the upload.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost\Tests\Helpers\CoreSanitizerMocks;
use Outpost_Share_Target_Controller;
use Outpost_Source_Detector;
use Outpost_Source_Registry;
use Outpost_Source_YouTube;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class ShareTargetControllerTest extends TestCase {

	/** @var array<int, array{0:string,1:int}> */
	private array $redirects = array();

	public function setUp(): void {
		WP_Mock::setUp();
		$_GET   = array();
		$_POST  = array();
		$_FILES = array();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->redirects           = array();
		Outpost_Share_Target_Controller::set_redirect_callback_for_tests(
			function ( string $url, int $status ): void {
				$this->redirects[] = array( $url, $status );
			}
		);
	}

	public function tearDown(): void {
		Outpost_Share_Target_Controller::set_redirect_callback_for_tests( null );
		$_GET   = array();
		$_POST  = array();
		$_FILES = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		WP_Mock::tearDown();
	}

	public function test_photo_only_share_lands_on_the_photo_tab(): void {
		$_FILES = array(
			'photos' => array(
				'name'     => 'IMG_0001.jpg',
				'type'     => 'image/jpeg',
				'tmp_name' => '/tmp/php-upload-test',
				'error'    => 0,
				'size'     => 4096,
			),
		);
		// No preview warm-up, no upload handling: the file is never read.
		WP_Mock::userFunction( 'set_transient' )->never();
		WP_Mock::userFunction( 'media_handle_upload' )->never();
		WP_Mock::userFunction( 'wp_handle_upload' )->never();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( array( array( '/post/?mode=photo', 303 ) ), $this->redirects );
	}

	public function test_direct_navigation_without_share_data_falls_through_to_the_shell(): void {
		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( array(), $this->redirects, 'No share data means no redirect — the caller renders the shell.' );
	}

	public function test_text_share_with_a_photo_still_routes_by_the_text(): void {
		// A photo plus a caption that reached PHP: the text is the only
		// content PHP can carry forward, so the Note route wins, as before.
		$_POST  = array( 'text' => 'Sunset over the ridge' );
		$_FILES = array(
			'photos' => array(
				'name'     => 'IMG_0002.jpg',
				'type'     => 'image/jpeg',
				'tmp_name' => '/tmp/php-upload-test',
				'error'    => 0,
				'size'     => 4096,
			),
		);
		CoreSanitizerMocks::register();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertCount( 1, $this->redirects );
		$this->assertSame( 303, $this->redirects[0][1] );
		$this->assertStringStartsWith( '/post/?mode=note', $this->redirects[0][0] );
	}

	/**
	 * Core sanitizers modeled on recorded WordPress 7.1 output (see
	 * CoreSanitizerMocks), plus the functions dispatch needs.
	 */
	private function mock_core_sanitizers(): void {
		CoreSanitizerMocks::register();
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static fn( $key ) => is_scalar( $key ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) : ''
		);
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( false );
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://site.test' );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing( static fn( $url ) => parse_url( $url ) );
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing( static fn( $hook, $value ) => $value );
	}

	/**
	 * The `url=` value the composer redirect carries, decoded once — what
	 * the PWA reads from its query string.
	 */
	private function redirected_url_param(): ?string {
		$this->assertCount( 1, $this->redirects, 'Expected exactly one redirect.' );
		$this->assertSame( 303, $this->redirects[0][1] );
		parse_str( (string) parse_url( $this->redirects[0][0], PHP_URL_QUERY ), $query );
		return isset( $query['url'] ) && is_string( $query['url'] ) ? $query['url'] : null;
	}

	public function test_shared_url_keeps_its_percent_encoding(): void {
		$_POST = array( 'url' => 'https://example.com/a%20b/caf%C3%A9?q=hello%20world' );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertCount( 1, $this->redirects );
		$this->assertStringContainsString(
			rawurlencode( 'https://example.com/a%20b/caf%C3%A9?q=hello%20world' ),
			$this->redirects[0][0],
			'The shared URL must reach the composer byte-for-byte; sanitize_text_field() strips %XX octets.'
		);
	}

	public function test_url_field_holding_a_text_blob_still_yields_its_link(): void {
		// iOS apps put a quote plus the link in the url field.
		$_POST = array( 'url' => 'A good line. https://example.com/page' );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertCount( 1, $this->redirects );
		$this->assertStringContainsString( rawurlencode( 'https://example.com/page' ), $this->redirects[0][0] );
	}

	/**
	 * @return array<string, array{0:string, 1:string, 2:string}> field, raw value, URL the composer must receive
	 */
	public function encoded_link_shares(): array {
		return array(
			// Android share sheets put the link in `text`, often mid-sentence.
			'text: link inside a sentence'       => array( 'text', 'Check this out https://example.com/a%20b/caf%C3%A9?q=hello%20world', 'https://example.com/a%20b/caf%C3%A9?q=hello%20world' ),
			'text: bare link'                    => array( 'text', 'https://example.com/a%20b/caf%C3%A9', 'https://example.com/a%20b/caf%C3%A9' ),
			'text: query string ampersand'       => array( 'text', 'Look https://example.com/s?a=1&b=hello%20world now', 'https://example.com/s?a=1&b=hello%20world' ),
			'text: unclosed less-than first'     => array( 'text', 'I <3 this https://example.com/a%20b?x=1&y=2', 'https://example.com/a%20b?x=1&y=2' ),
			'text: tags around the link'         => array( 'text', '<p>Read <b>this</b> https://example.com/a%20b</p>', 'https://example.com/a%20b' ),
			'text: control characters'           => array( 'text', "Read\x00 this\x1b\r\nhttps://example.com/a%20b", 'https://example.com/a%20b' ),
			'title: bare link'                   => array( 'title', 'https://example.com/caf%C3%A9', 'https://example.com/caf%C3%A9' ),
			// iOS apps put a quote plus the link in the url field.
			'url: text blob with an encoded link' => array( 'url', "A good line.\n\nhttps://example.com/a%20b/caf%C3%A9", 'https://example.com/a%20b/caf%C3%A9' ),
		);
	}

	/**
	 * @dataProvider encoded_link_shares
	 */
	public function test_posted_link_reaches_the_composer_byte_for_byte( string $field, string $raw, string $expected ): void {
		$_POST = array( $field => $raw );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( $expected, $this->redirected_url_param() );
	}

	/**
	 * Level 1 (GET) shape: /post/share-target?text=...
	 *
	 * @dataProvider encoded_link_shares
	 */
	public function test_query_string_link_reaches_the_composer_byte_for_byte( string $field, string $raw, string $expected ): void {
		$_GET = array( $field => $raw );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( $expected, $this->redirected_url_param() );
	}

	public function test_text_only_share_prefills_clean_text_and_keeps_percent_sequences(): void {
		$_POST = array(
			'title' => "<b>Sale</b>\x07 notes",
			'text'  => "Code SAVE%2B20 is <i>live</i>\r\ntoday",
		);
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertCount( 1, $this->redirects );
		parse_str( (string) parse_url( $this->redirects[0][0], PHP_URL_QUERY ), $query );
		$this->assertSame( 'note', $query['mode'] ?? null );
		$this->assertSame( 'Sale notes', $query['title'] ?? null );
		$this->assertSame( 'Code SAVE%2B20 is live today', $query['text'] ?? null );
	}

	public function test_invalid_utf8_text_carries_no_share_data(): void {
		$_POST = array( 'text' => "bad \xC3\x28 https://example.com/a%20b" );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( array(), $this->redirects );
	}

	public function test_array_valued_fields_are_dropped(): void {
		$_POST = array(
			'url'   => array( 'https://example.com/page' ),
			'text'  => array( 'x' ),
			'title' => array( 'y' ),
		);
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( array(), $this->redirects, 'Array-valued fields carry no share data.' );
	}

	public function test_array_valued_query_string_fields_are_dropped(): void {
		// Level 1 (GET) shape: /post/share-target?url[]=...
		$_GET = array(
			'url'  => array( 'https://example.com/page' ),
			'text' => array( 'x' ),
		);
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( array(), $this->redirects );
	}

	/**
	 * wp.org review 2026-09-14: the url field is sanitized before anything
	 * inspects it. Markup and non-http schemes never reach the composer.
	 *
	 * @return array<string, array{0:string, 1:string}> superglobal, raw url field
	 */
	public function hostile_url_fields(): array {
		return array(
			'POST: markup after a bare link'  => array( 'POST', 'https://example.com/a%20b"><script>alert(1)</script>' ),
			'GET: markup after a bare link'   => array( 'GET', 'https://example.com/a%20b"><script>alert(1)</script>' ),
			'POST: javascript scheme'         => array( 'POST', 'javascript:alert(document.cookie)' ),
			'GET: data scheme'                => array( 'GET', 'data:text/html,<script>alert(1)</script>' ),
			'POST: tag-wrapped link'          => array( 'POST', '<a href="javascript:alert(1)">https://example.com/a%20b</a>' ),
		);
	}

	/**
	 * @dataProvider hostile_url_fields
	 */
	public function test_hostile_url_field_never_reaches_the_composer_raw( string $source, string $raw ): void {
		if ( 'GET' === $source ) {
			$_GET = array( 'url' => $raw );
		} else {
			$_POST = array( 'url' => $raw );
		}
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$carried = '';
		foreach ( $this->redirects as $redirect ) {
			parse_str( (string) parse_url( $redirect[0], PHP_URL_QUERY ), $query );
			$carried .= ' ' . implode( ' ', array_filter( $query, 'is_string' ) );
		}
		// No markup and no non-http scheme survives. Quote stripping is
		// core's esc_url_raw(), which the unit mock passes through; the
		// integration suite checks it against real core.
		$this->assertStringNotContainsString( '<', $carried );
		$this->assertStringNotContainsStringIgnoringCase( 'javascript:', $carried );
		$this->assertStringNotContainsStringIgnoringCase( 'data:', $carried );
	}

	public function test_tag_wrapped_url_field_keeps_only_the_http_link(): void {
		$_POST = array( 'url' => '<a href="javascript:alert(1)">https://example.com/a%20b</a>' );
		$this->mock_core_sanitizers();

		Outpost_Share_Target_Controller::handle_request();

		$this->assertSame( 'https://example.com/a%20b', $this->redirected_url_param() );
	}

	/**
	 * The query a share redirects to the composer with.
	 *
	 * @param array<string, mixed> $query What /post/share-target was opened with.
	 */
	private function redirect_query_for( array $query ): string {
		$this->redirects = array();
		$_GET            = $query;
		Outpost_Share_Target_Controller::handle_request();
		$this->assertCount( 1, $this->redirects, 'Expected exactly one redirect.' );
		$this->assertSame( 303, $this->redirects[0][1] );
		return (string) parse_url( $this->redirects[0][0], PHP_URL_QUERY );
	}

	/**
	 * The same file drives pwa/src/lib/bookmarklet-share.test.tsx, which
	 * checks what the composer makes of each redirect.
	 *
	 * @return array<string, array{0:string, 1:string}> bookmarklet query, composer query
	 */
	public function bookmarklet_shares(): array {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/bookmarklet-shares.json' ), true );
		$cases   = array();
		foreach ( $fixture['shares'] as $share ) {
			$cases[ $share['variant'] ] = array( $share['request'], $share['redirect'] );
		}
		return $cases;
	}

	/**
	 * @dataProvider bookmarklet_shares
	 */
	public function test_bookmarklet_share_carries_its_type_address_title_and_selection( string $request, string $redirect ): void {
		$this->mock_core_sanitizers();
		parse_str( $request, $query );

		$this->assertSame( $redirect, $this->redirect_query_for( $query ) );
	}

	public function test_a_bookmarklet_type_wins_over_the_tab_a_source_would_choose(): void {
		$this->mock_core_sanitizers();
		$url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
		Outpost_Source_Registry::register( new Outpost_Source_YouTube() );
		Outpost_Source_Registry::mark_bootstrapped_for_tests();

		try {
			$this->assertStringStartsWith( 'mode=watch&source=youtube&', $this->redirect_query_for( array( 'url' => $url ) ) );
			$this->assertStringStartsWith(
				'picker=reply&default=like&',
				$this->redirect_query_for(
					array(
						'url'     => $url,
						'variant' => 'like',
					)
				)
			);
		} finally {
			Outpost_Source_Registry::reset_for_tests();
			Outpost_Source_Detector::reset_cache_for_tests();
		}
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public function unknown_variants(): array {
		return array(
			'missing'               => array( null ),
			'empty'                 => array( '' ),
			'no bookmarklet for it' => array( 'rsvp' ),
			'markup'                => array( 'like"><script>' ),
			'array'                 => array( array( 'like' ) ),
		);
	}

	/**
	 * Phone share sheets never send a variant. Their redirect stays the one
	 * the source chooses, with no title or text added.
	 *
	 * @dataProvider unknown_variants
	 * @param mixed $variant Raw variant field.
	 */
	public function test_a_share_without_a_known_type_keeps_the_source_redirect( $variant ): void {
		$this->mock_core_sanitizers();
		$share = array(
			'url'     => 'https://example.com/page',
			'title'   => 'A page',
			'text'    => 'A quote',
			'variant' => $variant,
		);

		$this->assertSame(
			'picker=reply&default=bookmark&source=unknown&url=https%3A%2F%2Fexample.com%2Fpage',
			$this->redirect_query_for( array_filter( $share, static fn( $value ) => null !== $value ) )
		);
	}

	public function test_a_bookmarklet_never_targets_a_link_inside_the_selection(): void {
		// The page's own address is too long to use, and the selection holds
		// another page's link. "Like" was meant for the page, not that link.
		$this->mock_core_sanitizers();
		$query = $this->redirect_query_for(
			array(
				'variant' => 'like',
				'url'     => 'https://example.com/' . str_repeat( 'a', 2048 ),
				'title'   => 'A page',
				'text'    => 'See https://other.example/post for more',
			)
		);

		$this->assertStringNotContainsString( 'default=like', $query );
	}

	/**
	 * @return array<string, array{0:string, 1:bool}> page address, whether the title and text still fit
	 */
	public function long_bookmarklet_shares(): array {
		return array(
			'short address'                => array( 'https://example.com/page', true ),
			'address that fills the query' => array( 'https://example.com/?' . str_repeat( '&', 2020 ), false ),
		);
	}

	/**
	 * @dataProvider long_bookmarklet_shares
	 */
	public function test_long_bookmarklet_shares_stay_within_the_query_limit( string $url, bool $text_fits ): void {
		$this->mock_core_sanitizers();
		$query = $this->redirect_query_for(
			array(
				'variant' => 'repost',
				'url'     => $url,
				'title'   => str_repeat( 'é', 3000 ),
				'text'    => str_repeat( '日', 4000 ),
			)
		);
		parse_str( $query, $sent );

		$this->assertSame( $url, $sent['url'] ?? null, 'The address is never cut.' );
		$this->assertSame( 'repost', $sent['default'] ?? null );
		if ( ! $text_fits ) {
			$this->assertSame( array( 'picker', 'default', 'url' ), array_keys( $sent ), 'No room is left for the title or text.' );
		} else {
			$this->assertLessThanOrEqual( Outpost_Share_Target_Controller::NOTE_QUERY_MAX_BYTES, strlen( $query ) );
			$this->assertMatchesRegularExpression( '/^é+$/u', $sent['title'] );
			$this->assertMatchesRegularExpression( '/^日+$/u', $sent['text'] );
		}
	}
}
