<?php
/**
 * Unit tests for Outpost_Game_Share_Prefill.
 *
 * A wish, acquisition or review the composer posts after a BoardGameGeek or
 * RPGGeek share cites the game URL (`wish-of`, `acquisition-of` or `item`).
 * After Post Kinds for IndieWeb assigns the kind on `after_micropub`, the
 * prefill writes the post's `_pkiw_game_ref` from the share source, through
 * core's REST meta handler, with the ID Post Kinds normalized and no catalog
 * reference: a share claims no ownership.
 *
 * Fixtures (Games Collector contract §9, synthetic IDs from 9000001):
 *
 *   FX-W1 Harbor Lights, bgg:boardgame:9000001
 *   FX-W3 Harbor Lights: Storm Season, bgg:boardgameexpansion:9000003
 *   FX-W5 Lantern Wardens Core Rulebook, rpggeek:rpgitem:9000005
 *   FX-C1 9000101, the published catalog record of FX-W1
 *
 * Every test runs in its own process with the Post Kinds double
 * (`tests/fixtures/pkiw/game-ref-stub.php`) and the recording
 * `WP_REST_Post_Meta_Fields`. No test reaches a game provider.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost\Tests\Helpers\CoreSanitizerMocks;
use Outpost_Game_Share_Prefill;
use Outpost_Source_Bgg;
use Outpost_Source_Detector;
use Outpost_Source_Registry;
use Outpost_Source_Rpggeek;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class GameSharePrefillTest extends \WP_Mock\Tools\TestCase {

	private const POST_ID = 9000601;

	private const W1_URL = 'https://www.boardgamegeek.com/boardgame/9000001/harbor-lights';
	private const W3_URL = 'https://boardgamegeek.com/boardgameexpansion/9000003/harbor-lights-storm-season';
	private const W5_URL = 'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook';

	private const C1 = 9000101;

	public function setUp(): void {
		WP_Mock::setUp();
		CoreSanitizerMocks::register();
		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
		$ref  = new \ReflectionClass( \WP_Mock\Filter::class );
		$prop = $ref->getProperty( 'filtersWithAnyArgs' );
		$prop->setValue( null, array() );
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Outpost_Source_Registry::reset_for_tests();
		Outpost_Source_Detector::reset_cache_for_tests();
	}

	// --- helpers ------------------------------------------------------------

	private function load_pkiw(): void {
		require_once __DIR__ . '/../fixtures/pkiw/game-ref-stub.php';
		require_once __DIR__ . '/../fixtures/wp-rest-post-meta-fields-stub.php';
	}

	/**
	 * Stub the WordPress state the prefill reads.
	 *
	 * @param string $kind           Kind term Post Kinds assigned, or '' for none.
	 * @param bool   $can_edit       Whether the actor may edit the post.
	 * @param bool   $has_game_ref   Whether the post already stores a game_ref.
	 * @param bool   $key_registered Whether Post Kinds registers `_pkiw_game_ref` here.
	 */
	private function prime( string $kind, bool $can_edit = true, bool $has_game_ref = false, bool $key_registered = true ): void {
		Outpost_Source_Registry::register( new Outpost_Source_Bgg() );
		Outpost_Source_Registry::register( new Outpost_Source_Rpggeek() );

		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static fn ( string $cap ): bool => 'edit_post' === $cap ? $can_edit : true
		);
		WP_Mock::userFunction( 'get_post_type' )->andReturn( 'post' );
		WP_Mock::userFunction( 'has_term' )->andReturnUsing(
			static fn ( $term, $taxonomy ): bool => '' !== $kind && $kind === $term && 'kind' === $taxonomy
		);
		WP_Mock::userFunction( 'registered_meta_key_exists' )->andReturnUsing(
			static fn ( $type, $key, $subtype = '' ): bool => $key_registered && 'post' === $type && '_pkiw_game_ref' === $key && 'post' === $subtype
		);
		WP_Mock::userFunction( 'metadata_exists' )->andReturnUsing(
			static fn ( $type, $id, $key ): bool => $has_game_ref && '_pkiw_game_ref' === $key
		);
		// Outpost never reads or writes a catalog record or its meta.
		WP_Mock::userFunction( 'get_post_meta' )->never();
		WP_Mock::userFunction( 'update_post_meta' )->never();
	}

	/**
	 * @param array<string, mixed> $properties Micropub properties.
	 * @return array<string, mixed>
	 */
	private static function create( array $properties ): array {
		return array(
			'type'       => array( 'h-entry' ),
			'properties' => $properties,
		);
	}

	private static function args(): array {
		return array( 'ID' => self::POST_ID );
	}

	/** @return array<string, mixed> The one game_ref written. */
	private function only_game_ref(): array {
		$writes = \WP_REST_Post_Meta_Fields::$writes;
		$this->assertCount( 1, $writes, 'Exactly one meta write.' );
		$this->assertSame( 'post', $writes[0]['post_type'] );
		$this->assertSame( self::POST_ID, $writes[0]['post_id'] );
		$this->assertSame( array( '_pkiw_game_ref' ), array_keys( $writes[0]['meta'] ) );
		return $writes[0]['meta']['_pkiw_game_ref'];
	}

	private function assert_nothing_written(): void {
		$this->assertSame( array(), \WP_REST_Post_Meta_Fields::$writes );
	}

	// --- hook ---------------------------------------------------------------

	public function test_runs_on_after_micropub_after_post_kinds_assigns_the_kind(): void {
		// Post Kinds' Micropub_Content_Builder assigns the kind at priority 30.
		\outpost_test_reset_hooks();

		Outpost_Game_Share_Prefill::register();

		$this->assertSame(
			array(
				array(
					'hook'     => 'after_micropub',
					'callback' => array( Outpost_Game_Share_Prefill::class, 'apply' ),
					'priority' => 40,
				),
			),
			array_map(
				static fn ( array $entry ): array => array(
					'hook'     => $entry['hook'],
					'callback' => $entry['callback'],
					'priority' => $entry['priority'],
				),
				\outpost_test_actions_for( 'after_micropub' )
			)
		);
	}

	// --- acceptance 2: wish, acquisition and review carry game_ref ----------

	public function test_fx_a5_wish_of_an_expansion_share_carries_the_game_ref_and_no_catalog(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W3_URL ) ) ), self::args() );

		$ref = $this->only_game_ref();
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
		$this->assertNull( $ref['catalog'] );
		$this->assertSame( 'id', $ref['match'] );
		$this->assertSame( 'https://boardgamegeek.com/boardgameexpansion/9000003', $ref['snapshot']['url'] );
		$this->assertNull( $ref['expands'] );
	}

	public function test_wishlist_of_is_read_as_a_wish(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wishlist-of' => array( self::W1_URL ) ) ), self::args() );

		$this->assertSame( 'boardgame', $this->only_game_ref()['ids'][0]['type'] );
	}

	public function test_acquisition_of_a_board_game_share_carries_the_game_ref_and_no_catalog(): void {
		$this->load_pkiw();
		$this->prime( 'acquisition' );

		Outpost_Game_Share_Prefill::apply(
			self::create(
				array(
					'acquisition-of' => array( self::W1_URL ),
					// A catalog ID in the request never becomes a catalog reference.
					'mp-catalog-post-id' => array( (string) self::C1 ),
				)
			),
			self::args()
		);

		$ref = $this->only_game_ref();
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
		$this->assertNull( $ref['catalog'] );
		$this->assertSame( 'https://boardgamegeek.com/boardgame/9000001', $ref['snapshot']['url'] );
	}

	public function test_review_of_an_rpggeek_share_carries_an_rpgitem_and_never_a_board_game(): void {
		$this->load_pkiw();
		$this->prime( 'review' );

		// The Doing tab posts `item` as an h-cite.
		Outpost_Game_Share_Prefill::apply(
			self::create(
				array(
					'item' => array(
						array(
							'type'       => array( 'h-cite' ),
							'properties' => array(
								'name' => array( 'Lantern Wardens Core Rulebook' ),
								'url'  => array( self::W5_URL ),
							),
						),
					),
				)
			),
			self::args()
		);

		$ref = $this->only_game_ref();
		$this->assertSame(
			array(
				array(
					'provider' => 'rpggeek',
					'type'     => 'rpgitem',
					'id'       => '9000005',
				),
			),
			$ref['ids']
		);
		$this->assertNull( $ref['catalog'] );
		$this->assertSame( 'https://rpggeek.com/rpgitem/9000005', $ref['snapshot']['url'] );
		$this->assertStringNotContainsString( '/boardgame/', (string) json_encode( $ref ) );
	}

	public function test_a_form_encoded_create_is_read_the_same_way(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply(
			array(
				'h'       => 'entry',
				'wish-of' => self::W1_URL,
			),
			self::args()
		);

		$this->assertSame( '9000001', $this->only_game_ref()['ids'][0]['id'] );
	}

	// --- writes nothing -----------------------------------------------------

	public function test_an_update_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply(
			array(
				'action'  => 'update',
				'url'     => 'https://example.test/2026/12/06/wish/',
				'replace' => array( 'wish-of' => array( self::W1_URL ) ),
			),
			self::args()
		);

		$this->assert_nothing_written();
	}

	public function test_a_post_that_already_has_a_game_ref_keeps_it(): void {
		$this->load_pkiw();
		$this->prime( 'wish', true, true );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W1_URL ) ) ), self::args() );

		$this->assert_nothing_written();
	}

	public function test_a_url_no_game_source_claims_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		foreach ( array( 'https://example.test/boardgame/9000001', 'https://boardgamegeek.com/boardgameversion/9000006' ) as $url ) {
			Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( $url ) ) ), self::args() );
		}

		$this->assert_nothing_written();
	}

	public function test_another_kind_citing_a_game_url_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'bookmark' );

		Outpost_Game_Share_Prefill::apply(
			self::create(
				array(
					'bookmark-of' => array( self::W1_URL ),
					'wish-of'     => array( self::W1_URL ),
				)
			),
			self::args()
		);

		$this->assert_nothing_written();
	}

	public function test_a_wish_reads_only_its_own_property(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'item' => array( self::W1_URL ) ) ), self::args() );

		$this->assert_nothing_written();
	}

	public function test_an_actor_who_cannot_edit_the_post_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'wish', false );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W1_URL ) ) ), self::args() );

		$this->assert_nothing_written();
	}

	public function test_a_post_kinds_without_game_ref_on_this_post_type_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'wish', true, false, false );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W1_URL ) ) ), self::args() );

		$this->assert_nothing_written();
	}

	public function test_without_post_kinds_nothing_is_written(): void {
		require_once __DIR__ . '/../fixtures/wp-rest-post-meta-fields-stub.php';
		$this->prime( 'wish' );
		$this->assertFalse( class_exists( '\PKIW\Game_Ref' ) );

		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W1_URL ) ) ), self::args() );

		$this->assert_nothing_written();
	}

	public function test_malformed_input_writes_nothing(): void {
		$this->load_pkiw();
		$this->prime( 'wish' );

		Outpost_Game_Share_Prefill::apply( null, self::args() );
		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( self::W1_URL ) ) ), array() );
		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array() ) ), self::args() );
		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( '   ' ) ) ), self::args() );
		Outpost_Game_Share_Prefill::apply( self::create( array( 'wish-of' => array( 42 ) ) ), self::args() );

		$this->assert_nothing_written();
	}
}
