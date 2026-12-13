<?php
/**
 * Appearance preferences across the REST API, settings form and PWA shell.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_Appearance_Settings_Page as Settings;
use Outpost_Token_Resolver as Tokens;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class AppearanceSettingsFlowTest extends TestCase {

	private int $editor;
	private $prior_cookie;
	private $prior_nonce;

	protected function setUp(): void {
		parent::setUp();
		$this->prior_cookie = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		$this->prior_nonce  = $_SERVER['HTTP_X_WP_NONCE'] ?? null;
		$user               = wp_insert_user(
			array(
				'user_login' => uniqid( 'appearance_' ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'editor',
			)
		);
		$this->assertIsInt( $user );
		$this->editor = $user;
		wp_set_current_user( $user );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
	}

	protected function tearDown(): void {
		$GLOBALS['wp_rest_auth_cookie'] = $this->prior_cookie;
		if ( null === $this->prior_nonce ) {
			unset( $_SERVER['HTTP_X_WP_NONCE'] );
		} else {
			$_SERVER['HTTP_X_WP_NONCE'] = $this->prior_nonce;
		}
		wp_set_current_user( 0 );
		if ( isset( $this->editor ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			Tokens::invalidate_cache_for_user( $this->editor );
			wp_delete_user( $this->editor );
		}
		parent::tearDown();
	}

	private function request( ?array $body = null, int $status = 200 ): array {
		$request = new WP_REST_Request( null === $body ? 'GET' : 'POST', '/outpost/v1/appearance/tokens' );
		$request->set_query_params( array( 'mode' => 'day' ) );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$response = rest_do_request( $request );
		$this->assertSame( $status, $response->get_status() );
		return $response->get_data();
	}

	private function save( array $fields ): void {
		$previous = $_POST;
		$_POST    = array(
			'action'             => Settings::SAVE_ACTION,
			Settings::NONCE_NAME => wp_create_nonce( Settings::NONCE_ACTION ),
		) + $fields;
		try {
			do_action( 'admin_post_' . Settings::SAVE_ACTION );
		} finally {
			$_POST = $previous;
		}
	}

	private function render( callable $callback ): string {
		ob_start();
		try {
			$callback();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_settings_page_renders_for_user_with_edit_posts_capability(): void {
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$html = $this->render( array( Settings::class, 'render' ) );
		$this->assertStringContainsString( '<h1>Outpost Appearance</h1>', $html );
		$this->assertStringContainsString( 'name="action" value="outpost_appearance_save_settings"', $html );
		$this->assertStringContainsString( wp_create_nonce( Settings::NONCE_ACTION ), $html );
	}

	public function test_rest_get_returns_resolved_tokens_for_authenticated_user(): void {
		$data = $this->request();
		$this->assertSame( 'day', $data['mode'] );
		$this->assertSame( 'system', $data['mode_preference'] );
		foreach ( array( 'colors', 'fonts', 'sizes', 'sources', 'adjusted' ) as $key ) {
			$this->assertIsArray( $data[ $key ] );
		}
	}

	public function test_rest_get_returns_401_for_unauthenticated(): void {
		wp_set_current_user( 0 );
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$GLOBALS['wp_rest_auth_cookie'] = false;
		$this->assertSame( 'outpost_appearance_unauthorized', $this->request( null, 401 )['code'] );
	}

	public function test_rest_post_persists_color_override(): void {
		$response = $this->request( array( 'day' => array( 'colors' => array( 'bg' => '#abcdef' ) ) ) );
		$this->assertTrue( $response['saved'] );
		$data = $this->request();
		$this->assertSame( '#abcdef', $data['colors']['bg'] );
		$this->assertSame( 'override', $data['sources']['colors.bg'] );
	}

	private function assert_rejected( array $day, string $error ): void {
		$this->request( array( 'day' => array( 'colors' => array( 'bg' => '#abcdef' ) ) ) );
		$before = get_user_meta( $this->editor, Tokens::OVERRIDE_META_KEY, true );
		$result = $this->request(
			array(
				'day'             => $day,
				'mode_preference' => 'night',
			),
			400
		);
		$this->assertSame( $error, $result['code'] );
		$this->assertSame( $before, get_user_meta( $this->editor, Tokens::OVERRIDE_META_KEY, true ) );
		$data = $this->request();
		$this->assertSame( '#abcdef', $data['colors']['bg'] );
		$this->assertSame( 'system', $data['mode_preference'] );
	}

	public function test_rest_post_with_invalid_color_returns_400(): void {
		$this->assert_rejected( array( 'colors' => array( 'bg' => 'not-a-color' ) ), 'outpost_appearance_invalid_color_value' );
	}

	public function test_rest_post_with_invalid_font_returns_400(): void {
		$this->assert_rejected( array( 'fonts' => array( 'body' => 'Inter; serif' ) ), 'outpost_appearance_invalid_font_value' );
	}

	public function test_settings_form_save_via_admin_post_writes_user_meta(): void {
		$this->save(
			array(
				'mode_preference' => 'night',
				'colors_day'      => array( 'bg' => '#abcdef' ),
			)
		);
		$this->assertSame( 'night', get_user_meta( $this->editor, 'outpost_appearance_mode', true ) );
		$this->assertSame( '#abcdef', get_user_meta( $this->editor, 'outpost_appearance_overrides', true )['day']['colors']['bg'] );
	}

	public function test_contrast_warning_renders_for_low_contrast_user_override(): void {
		$this->save( array( 'colors_day' => array( 'text' => '#cccccc', 'surface' => '#ffffff' ) ) );
		$html = $this->render( array( Settings::class, 'render' ) );
		$this->assertStringContainsString( 'Contrast adjustment applied.', $html );
		$this->assertSame( 1, preg_match( '/<input[^>]+name="bypass_contrast_row\[day__text\]"[^>]*>/', $html, $matches ) );
		$this->assertStringNotContainsString( 'checked', $matches[0] );
		$data = $this->request();
		$this->assertNotSame( '#cccccc', $data['colors']['text'] );
		$this->assertSame( '#cccccc', $data['adjusted']['text']['original'] );
		$this->assertGreaterThanOrEqual( 4.5, $data['adjusted']['text']['ratio_after'] );
	}

	public function test_bypass_contrast_preserves_failing_value_on_save(): void {
		$this->save(
			array(
				'colors_day'              => array( 'text' => '#cccccc', 'surface' => '#ffffff' ),
				'bypass_contrast_offered' => array( 'day__text' => '1' ),
				'bypass_contrast_row'     => array( 'day__text' => '1' ),
			)
		);
		$data = $this->request();
		$this->assertSame( '#cccccc', $data['colors']['text'] );
		$this->assertArrayNotHasKey( 'text', $data['adjusted'] );
		$this->assertSame( array( 'text' ), get_user_meta( $this->editor, Tokens::OVERRIDE_META_KEY, true )['bypass_contrast'] );
	}

	public function test_settings_save_invalidates_resolved_tokens_transient(): void {
		Tokens::resolve( $this->editor, 'day', 'site' );
		$key = Tokens::TRANSIENT_PREFIX . $this->editor . '_day';
		$this->assertNotFalse( get_transient( $key ) );
		$this->save(
			array(
				'style_source' => 'outpost',
				'colors_day'   => array( 'bg' => '#abcdef' ),
			)
		);
		$this->assertFalse( get_transient( $key ) );
		$this->assertSame( '#abcdef', Tokens::resolve( $this->editor, 'day', 'site' )['colors']['bg'] );
	}

	public function test_mode_preference_change_persists_and_reflects_in_root_class(): void {
		$this->save( array( 'mode_preference' => 'night' ) );
		$this->assertSame( 'night', $this->request()['mode_preference'] );
		$html = $this->render( array( \Outpost_PWA_Shell::class, 'render_shell' ) );
		$this->assertStringContainsString( '<body class="outpost-composer-shell outpost-mode-night ', $html );
	}

	public function test_rest_post_rejected_for_invalid_token_slug(): void {
		$this->assert_rejected( array( 'colors' => array( 'bg' => '#123456', 'invalid slug' => '#000' ) ), 'outpost_appearance_invalid_color_slug' );
	}

	public function test_rest_post_clears_token_when_value_blank(): void {
		$before = $this->request();
		$this->request( array( 'day' => array( 'colors' => array( 'bg' => '#abcdef' ) ) ) );
		$this->assertSame( 'override', $this->request()['sources']['colors.bg'] );
		$this->request( array( 'day' => array( 'colors' => array( 'bg' => '' ) ) ) );
		$data = $this->request();
		$this->assertSame( $before['colors']['bg'], $data['colors']['bg'] );
		$this->assertSame( $before['sources']['colors.bg'], $data['sources']['colors.bg'] );
		$this->assertNotSame( 'override', $data['sources']['colors.bg'] );
	}
}
