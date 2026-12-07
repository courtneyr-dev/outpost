<?php
/**
 * Unit tests for the BoardGameGeek and RPGGeek share-target sources.
 *
 * A shared BoardGameGeek board game or expansion page, or an RPGGeek item
 * page, opens the wish picker. The source asks Post Kinds for IndieWeb
 * (`\PKIW\Game_Ref::normalize_id()`) which namespaced ID the URL names and
 * claims the URL only when Post Kinds answers with one of its types, so
 * Outpost parses no game URL itself.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W1 Harbor Lights, bgg:boardgame:9000001
 *   FX-W3 Harbor Lights: Storm Season, bgg:boardgameexpansion:9000003
 *   FX-W5 Lantern Wardens Core Rulebook, rpggeek:rpgitem:9000005
 *
 * The Post Kinds double (`tests/fixtures/pkiw/game-ref-stub.php`) answers
 * from a fixed table. Every test runs in its own process, so a test without
 * the double sees no `\PKIW\Game_Ref`, as on a site without Post Kinds. No
 * test reaches BoardGameGeek or RPGGeek.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost\Tests\Helpers\CoreSanitizerMocks;
use Outpost_Source_Bgg;
use Outpost_Source_Detector;
use Outpost_Source_Registry;
use Outpost_Source_Rpggeek;
use Outpost_Source_Unknown;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SourceGameShareTest extends \WP_Mock\Tools\TestCase {

	private const W1_URL = 'https://www.boardgamegeek.com/boardgame/9000001/harbor-lights';
	private const W3_URL = 'https://boardgamegeek.com/boardgameexpansion/9000003/harbor-lights-storm-season';
	private const W5_URL = 'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook';

	// FX-W5 as an rpgitem page on boardgamegeek.com.
	private const W5_BGG_HOST_URL = 'https://boardgamegeek.com/rpgitem/9000005';

	private const VERSION_URL = 'https://boardgamegeek.com/boardgameversion/9000006';

	public function setUp(): void {
		WP_Mock::setUp();
		CoreSanitizerMocks::register();
		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
		$ref  = new \ReflectionClass( \WP_Mock\Filter::class );
		$prop = $ref->getProperty( 'filtersWithAnyArgs' );
		$prop->setValue( null, array() );
		WP_Mock::userFunction( 'home_url' )->andReturnUsing(
			static function ( string $path = '' ): string {
				return 'https://example.test' . $path;
			}
		);
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
	}

	private function load_pkiw(): void {
		require_once __DIR__ . '/../fixtures/pkiw/game-ref-stub.php';
	}

	private function register_game_sources(): void {
		Outpost_Source_Registry::register( new Outpost_Source_Bgg() );
		Outpost_Source_Registry::register( new Outpost_Source_Rpggeek() );
	}

	/**
	 * The composer URL a dispatch redirects to, as query args.
	 *
	 * @param array<string, mixed> $decision Dispatch decision.
	 * @return array<string, string>
	 */
	private static function redirect_args( array $decision ): array {
		$query = (string) wp_parse_url( (string) $decision['redirect_url'], PHP_URL_QUERY );
		parse_str( $query, $args );
		return $args;
	}

	// --- Acceptance 1: each share yields the right namespaced ID -----------

	public function test_fx_w1_board_game_share_opens_the_wish_picker_with_bgg_boardgame(): void {
		$this->load_pkiw();
		$this->register_game_sources();

		$decision = Outpost_Source_Detector::dispatch( self::W1_URL );

		$this->assertSame( 'picker', $decision['route_type'] );
		$this->assertSame( 'bgg', $decision['source_id'] );
		$this->assertSame( 'wishlist', $decision['mode_default'] );
		$this->assertSame(
			array(
				'picker'  => 'reply',
				'default' => 'wishlist',
				'source'  => 'bgg',
				'url'     => self::W1_URL,
			),
			self::redirect_args( $decision )
		);

		$ref = ( new Outpost_Source_Bgg() )->game_ref_for_url( self::W1_URL );
		$this->assertSame(
			array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgame',
					'id'       => '9000001',
				),
			),
			$ref['ids']
		);
		$this->assertSame( 'https://boardgamegeek.com/boardgame/9000001', $ref['snapshot']['url'] );
		$this->assertSame( 'id', $ref['match'] );
		$this->assertContains( self::W1_URL, \PKIW\Game_Ref::$normalized );
	}

	public function test_fx_w3_expansion_share_keeps_the_expansion_type_and_citation(): void {
		$this->load_pkiw();
		$this->register_game_sources();

		$decision = Outpost_Source_Detector::dispatch( self::W3_URL );
		$this->assertSame( 'bgg', $decision['source_id'] );

		$ref = ( new Outpost_Source_Bgg() )->game_ref_for_url( self::W3_URL );
		$this->assertSame(
			array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgameexpansion',
					'id'       => '9000003',
				),
			),
			$ref['ids']
		);
		$this->assertSame( 'https://boardgamegeek.com/boardgameexpansion/9000003', $ref['snapshot']['url'] );
		// The expansion page names no base game, and Outpost invents no ID
		// (contract rule 2), so `expands` stays empty until Post Kinds or the
		// author supplies it.
		$this->assertNull( $ref['expands'] );
		$this->assertFalse( $ref['standalone'] );
	}

	public function test_fx_w5_rpggeek_share_is_an_rpgitem_and_never_a_board_game(): void {
		$this->load_pkiw();
		$this->register_game_sources();

		foreach ( array( self::W5_URL, self::W5_BGG_HOST_URL ) as $url ) {
			$decision = Outpost_Source_Detector::dispatch( $url );
			$this->assertSame( 'rpggeek', $decision['source_id'], $url );
			$this->assertSame( 'rpggeek', self::redirect_args( $decision )['source'], $url );

			$this->assertFalse( ( new Outpost_Source_Bgg() )->matches_url( $url ), $url );

			$ref = ( new Outpost_Source_Rpggeek() )->game_ref_for_url( $url );
			$this->assertSame(
				array(
					array(
						'provider' => 'rpggeek',
						'type'     => 'rpgitem',
						'id'       => '9000005',
					),
				),
				$ref['ids'],
				$url
			);
			$this->assertSame( 'https://rpggeek.com/rpgitem/9000005', $ref['snapshot']['url'], $url );
			$encoded = (string) json_encode( $ref );
			$this->assertStringNotContainsString( '/boardgame/', $encoded, $url );
			$this->assertStringNotContainsString( '"bgg"', $encoded, $url );
			// Outpost doesn't classify the item; Post Kinds or the author does.
			$this->assertSame( '', $ref['classification'], $url );
		}
	}

	// --- Acceptance 2: no ownership claim from a share ---------------------

	public function test_a_share_game_ref_carries_no_catalog_reference(): void {
		$this->load_pkiw();

		$refs = array(
			( new Outpost_Source_Bgg() )->game_ref_for_url( self::W1_URL ),
			( new Outpost_Source_Bgg() )->game_ref_for_url( self::W3_URL ),
			( new Outpost_Source_Rpggeek() )->game_ref_for_url( self::W5_URL ),
		);

		foreach ( $refs as $ref ) {
			$this->assertIsArray( $ref );
			$this->assertArrayHasKey( 'catalog', $ref );
			$this->assertNull( $ref['catalog'] );
			$this->assertSame( 1, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ref['snapshot']['captured_at'] ) );
		}
	}

	public function test_the_picker_offers_wish_acquisition_and_review_and_defaults_to_wish(): void {
		foreach ( array( new Outpost_Source_Bgg(), new Outpost_Source_Rpggeek() ) as $source ) {
			$caps = $source->capabilities();
			$this->assertSame( 'ambiguous', $caps['ambiguity'] );
			$this->assertNull( $caps['mode'] );
			$this->assertSame( array( 'wishlist', 'acquisition', 'review' ), $caps['mode_options'] );
			// A wish claims nothing about ownership, so it is the default.
			$this->assertSame( 'wishlist', $caps['mode_default'] );
			$this->assertSame( 'og_tags', $caps['extractor'] );
		}
	}

	// --- URLs the game sources leave to Source_Unknown ---------------------

	public function test_urls_post_kinds_names_no_claimed_id_for_fall_through_to_unknown(): void {
		$this->load_pkiw();
		$this->register_game_sources();

		$urls = array(
			self::VERSION_URL,
			'https://boardgamegeek.com/browse/boardgame',
			'https://boardgamegeek.com/user/fixture-user',
			'https://rpggeek.com/rpgfamily/9000007',
			'https://example.test/boardgame/9000001',
		);
		foreach ( $urls as $url ) {
			$this->assertInstanceOf( Outpost_Source_Unknown::class, Outpost_Source_Detector::find_source( $url ), $url );
		}
	}

	public function test_a_host_the_source_does_not_claim_never_reaches_post_kinds(): void {
		$this->load_pkiw();

		$this->assertFalse( ( new Outpost_Source_Bgg() )->matches_url( 'https://example.test/boardgame/9000001' ) );
		$this->assertFalse( ( new Outpost_Source_Rpggeek() )->matches_url( 'https://example.test/rpgitem/9000005' ) );
		$this->assertSame( array(), \PKIW\Game_Ref::$normalized );
	}

	// --- Post Kinds absent: the URL behaves as any unknown URL -------------

	public function test_without_post_kinds_every_game_url_dispatches_exactly_as_before(): void {
		$this->assertFalse( class_exists( '\PKIW\Game_Ref' ) );

		$urls = array( self::W1_URL, self::W3_URL, self::W5_URL, self::W5_BGG_HOST_URL );

		// Dispatch with only Source_Unknown, as at the base commit.
		$before = array();
		foreach ( $urls as $url ) {
			$before[ $url ] = Outpost_Source_Detector::dispatch( $url );
		}

		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
		$this->register_game_sources();

		foreach ( $urls as $url ) {
			$this->assertFalse( ( new Outpost_Source_Bgg() )->matches_url( $url ), $url );
			$this->assertFalse( ( new Outpost_Source_Rpggeek() )->matches_url( $url ), $url );
			$after = Outpost_Source_Detector::dispatch( $url );
			$this->assertSame( 'unknown', $after['source_id'], $url );
			$this->assertSame( $before[ $url ], $after, $url );
		}
	}

	public function test_without_post_kinds_no_game_ref_is_built(): void {
		$this->assertNull( ( new Outpost_Source_Bgg() )->game_ref_for_url( self::W1_URL ) );
		$this->assertNull( ( new Outpost_Source_Rpggeek() )->game_ref_for_url( self::W5_URL ) );
	}
}
