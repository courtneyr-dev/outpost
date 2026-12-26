<?php
/**
 * The bookmarklet cards on the Outpost home screen follow the site's language.
 *
 * A filter stands in for a language file: it puts brackets around every string
 * that goes through Outpost's text domain. Text on a card without brackets
 * would stay in English on a translated site.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class AdminPageTranslationTest extends TestCase {

	private int $admin_id = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->admin_id = (int) wp_insert_user(
			array(
				'user_login' => 'i18n_' . uniqid(),
				'user_pass'  => wp_generate_password( 24, true ),
				'user_email' => 'i18n_' . uniqid() . '@example.test',
				'role'       => 'administrator',
			)
		);
		$this->assertGreaterThan( 0, $this->admin_id, 'fixture administrator was created' );
		wp_set_current_user( $this->admin_id );
		add_filter( 'gettext_outpost-mobile-publishing', array( self::class, 'bracket' ) );
		add_filter( 'gettext_with_context_outpost-mobile-publishing', array( self::class, 'bracket' ) );
	}

	protected function tearDown(): void {
		remove_filter( 'gettext_outpost-mobile-publishing', array( self::class, 'bracket' ) );
		remove_filter( 'gettext_with_context_outpost-mobile-publishing', array( self::class, 'bracket' ) );
		if ( $this->admin_id > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->admin_id );
		}
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public static function bracket( string $translation ): string {
		return '[' . $translation . ']';
	}

	public function test_every_bookmarklet_card_shows_a_translated_name_and_description(): void {
		ob_start();
		\Outpost_Admin_Page::render_page();
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		$xp    = new \DOMXPath( $doc );
		$cards = $xp->query( '//section[contains(@class,"outpost-admin__bookmarklet")]' );
		$this->assertSame( 4, $cards->length, 'the four bookmarklet cards rendered' );

		$untranslated = array();
		foreach ( $cards as $card ) {
			$heading     = trim( $xp->query( './/h3', $card )->item( 0 )->textContent );
			$description = trim( $xp->query( './/p[contains(@class,"bookmarklet-desc")]', $card )->item( 0 )->textContent );
			if ( 1 !== preg_match( '/^\[Outpost: \[.+\]\]$/', $heading ) ) {
				$untranslated[] = $heading;
			}
			if ( 1 !== preg_match( '/^\[.+\]$/', $description ) ) {
				$untranslated[] = $description;
			}
		}
		$this->assertSame( array(), $untranslated, 'every card name and description can be translated' );
	}
}
