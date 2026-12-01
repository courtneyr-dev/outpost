<?php
/**
 * Wave 9 admin review, remaining Outpost findings (OUT-03, OUT-05, OUT-06, OUT-07).
 *
 * Renders each real screen in the wp-env install and reads the markup with
 * DOMDocument. Every test fails, rather than skips, when the screen renders
 * nothing it can check.
 *
 * - OUT-03: the OAuth table's buttons show only "Connect" or "Disconnect",
 *   carry the provider in screen-reader text, and the table sits in a
 *   container that scrolls instead of the page (1.4.10 at 320px).
 * - OUT-05: the Appearance preview is inert, so its 9 demo controls aren't
 *   tab stops (2.4.7), and the page warns before it drops unsaved edits.
 * - OUT-06: the composer link on the Outpost home screen isn't inside
 *   <code>, whose gray background held it at 4.21:1 (1.4.3).
 * - OUT-07: Outpost Settings drops the nav-tab strip when only one tab
 *   is visible, and keeps it when there are two.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class AdminReviewRemainingTest extends TestCase {

	private int $admin_id = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->admin_id = (int) wp_insert_user(
			array(
				'user_login' => 'w9r_' . uniqid(),
				'user_pass'  => wp_generate_password( 24, true ),
				'user_email' => 'w9r_' . uniqid() . '@example.test',
				'role'       => 'administrator',
			)
		);
		$this->assertGreaterThan( 0, $this->admin_id, 'fixture administrator was created' );
		wp_set_current_user( $this->admin_id );
	}

	protected function tearDown(): void {
		remove_all_filters( 'outpost_settings_tabs' );
		if ( $this->admin_id > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->admin_id );
		}
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function capture( callable $render ): string {
		ob_start();
		$render();
		$html = (string) ob_get_clean();
		$this->assertNotSame( '', trim( $html ), 'the screen rendered markup' );
		return $html;
	}

	private function xpath( string $html ): \DOMXPath {
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		return new \DOMXPath( $doc );
	}

	/**
	 * Text of a node with every .screen-reader-text descendant removed:
	 * what a sighted user sees.
	 */
	private function visible_text( \DOMNode $node ): string {
		$clone = $node->cloneNode( true );
		$xp    = new \DOMXPath( $node->ownerDocument );
		foreach ( iterator_to_array( $xp->query( './/*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]', $clone ) ) as $hidden ) {
			$hidden->parentNode->removeChild( $hidden );
		}
		return trim( preg_replace( '/\s+/', ' ', $clone->textContent ) );
	}

	public function test_oauth_buttons_show_the_verb_and_name_the_provider_for_screen_readers(): void {
		$html  = $this->capture( array( 'Outpost_OAuth_Settings_Page', 'render' ) );
		$xp    = $this->xpath( $html );
		$rows  = $xp->query( '//table//tbody/tr' );
		$this->assertGreaterThan( 0, $rows->length, 'at least one OAuth provider row rendered' );

		foreach ( $rows as $row ) {
			$cells    = $xp->query( './td', $row );
			$provider = trim( $cells->item( 0 )->textContent );
			$this->assertNotSame( '', $provider, 'provider cell has a label' );
			$button = $xp->query( './/a[contains(@class,"button")] | .//button', $cells->item( 2 ) )->item( 0 );
			$this->assertNotNull( $button, "row for {$provider} has an action" );
			$visible = $this->visible_text( $button );
			$this->assertContains( $visible, array( 'Connect', 'Disconnect' ), "visible text for {$provider} is the verb only" );
			$full = trim( preg_replace( '/\s+/', ' ', $button->textContent ) );
			$this->assertSame( $visible . ' ' . $provider, $full, "accessible name for {$provider} starts with the visible verb and names the provider" );
		}

		$table  = $xp->query( '//table' )->item( 0 );
		$parent = $table->parentNode;
		$this->assertInstanceOf( \DOMElement::class, $parent );
		$this->assertStringContainsString( 'overflow-x:auto', str_replace( ' ', '', (string) $parent->getAttribute( 'style' ) ), 'the table scrolls inside its own container, not the page' );
	}

	public function test_appearance_preview_is_inert_and_unsaved_edits_are_guarded(): void {
		$html   = $this->capture( array( 'Outpost_Appearance_Settings_Page', 'render' ) );
		$xp     = $this->xpath( $html );
		$frames = $xp->query( '//iframe[contains(@class,"outpost-appearance-preview")]' );
		$this->assertSame( 1, $frames->length, 'the preview iframe rendered' );
		$this->assertTrue( $frames->item( 0 )->hasAttribute( 'inert' ), 'the preview iframe is inert, so its demo controls are not tab stops' );

		$this->assertTrue( wp_script_is( 'outpost-appearance-unsaved-guard', 'enqueued' ), 'the unsaved-changes guard is enqueued' );
		$guard = wp_scripts()->registered['outpost-appearance-unsaved-guard'] ?? null;
		$this->assertNotNull( $guard );
		$this->assertStringEndsWith( 'assets/js/appearance-unsaved-guard.js', (string) $guard->src, 'the guard loads the file the unit test runs' );
		$this->assertMatchesRegularExpression( '/-[0-9a-f]{8}$/', (string) $guard->ver, 'the version changes with the file' );
	}

	public function test_home_screen_composer_link_is_not_inside_code(): void {
		$html  = $this->capture( array( 'Outpost_Admin_Page', 'render_page' ) );
		$xp    = $this->xpath( $html );
		$url   = home_url( '/post/' );
		$links = $xp->query( '//a[@href="' . $url . '"]' );
		$this->assertGreaterThan( 0, $links->length, 'the composer link rendered' );
		foreach ( $links as $link ) {
			$this->assertSame( 0, $xp->query( 'ancestor::code', $link )->length, 'the composer link is not inside <code>' );
		}
	}

	public function test_settings_drops_the_tab_strip_for_a_single_tab(): void {
		$tabs = \Outpost_Settings_Registry::get_tabs();
		$this->assertCount( 1, $tabs, 'precondition: only the API Keys tab is registered' );

		$xp = $this->xpath( $this->capture( array( 'Outpost_Settings_Page', 'render' ) ) );
		$this->assertSame( 1, $xp->query( '//h1' )->length, 'the page heading rendered' );
		$this->assertSame( 0, $xp->query( '//*[contains(@class,"nav-tab-wrapper")]' )->length, 'no nav-tab strip for one tab' );
	}

	public function test_settings_keeps_the_tab_strip_for_two_tabs(): void {
		add_filter(
			'outpost_settings_tabs',
			static function ( array $tabs ): array {
				$tabs['w9r_second'] = array(
					'label'      => 'Second',
					'callback'   => '__return_null',
					'capability' => 'manage_options',
				);
				return $tabs;
			}
		);
		$this->assertCount( 2, \Outpost_Settings_Registry::get_tabs(), 'precondition: two tabs are registered' );

		$xp = $this->xpath( $this->capture( array( 'Outpost_Settings_Page', 'render' ) ) );
		$this->assertSame( 2, $xp->query( '//*[contains(@class,"nav-tab-wrapper")]//a[contains(@class,"nav-tab")]' )->length, 'both tabs show in the strip' );
	}

	public function test_appearance_form_is_the_one_the_guard_reads_and_is_unmarked_on_a_clean_load(): void {
		$xp    = $this->xpath( $this->capture( array( 'Outpost_Appearance_Settings_Page', 'render' ) ) );
		$forms = $xp->query( '//form[contains(concat(" ", normalize-space(@class), " "), " outpost-appearance-form ")]' );
		$this->assertSame( 1, $forms->length, 'the real Appearance form carries the class the guard selects' );
		$this->assertFalse( $forms->item( 0 )->hasAttribute( 'data-outpost-unsaved' ), 'a clean load starts unguarded' );
	}

	public function test_a_rejected_save_marks_the_form_unsaved(): void {
		$token        = 'abcdef012345';
		$saved_get    = $_GET;
		$_GET         = array(
			'page'                                         => 'outpost-appearance',
			'notice'                                       => 'error',
			\Outpost_Appearance_Settings_Page::SAVE_TOKEN_ARG => $token,
		);
		set_transient(
			'outpost_appearance_notice_' . $this->admin_id . '_' . $token,
			array(
				'message' => 'Invalid color value for Background: banana',
				'field'   => 'outpost-color-day-bg',
				'values'  => array(),
			),
			60
		);
		try {
			$html = $this->capture( array( 'Outpost_Appearance_Settings_Page', 'render' ) );
		} finally {
			$_GET = $saved_get;
		}
		$this->assertStringContainsString( 'banana', $html, 'the rejected save rendered its message' );
		$xp = $this->xpath( $html );
		$forms = $xp->query( '//form[contains(@class,"outpost-appearance-form")]' );
		$this->assertSame( 1, $forms->length );
		$this->assertSame( '1', $forms->item( 0 )->getAttribute( 'data-outpost-unsaved' ), 'the form says it shows unsaved values' );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function editor_screens(): array {
		return array(
			'post editor'      => array( 'post', true ),
			'site editor'      => array( 'site-editor', false ),
			'widgets'          => array( 'widgets', false ),
		);
	}

	/**
	 * @dataProvider editor_screens
	 */
	public function test_sidebar_bundle_loads_only_in_the_post_editor( string $screen, bool $enqueued ): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		wp_dequeue_script( 'outpost-sidebar' );
		set_current_screen( $screen );
		try {
			\Outpost_Sidebar_Assets::enqueue();
			$this->assertSame( $enqueued, wp_script_is( 'outpost-sidebar', 'enqueued' ), $screen );
		} finally {
			wp_dequeue_script( 'outpost-sidebar' );
			set_current_screen( 'front' );
		}
	}
}
