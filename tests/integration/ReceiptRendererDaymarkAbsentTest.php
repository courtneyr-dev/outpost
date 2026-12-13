<?php
/**
 * Outpost's syndication links with Daymark absent, under every renderer
 * choice (TASK-OUTPOST-RECEIPTS).
 *
 * Runs inside wp-env without Daymark. Each case renders a post through the
 * real `the_content` filter and compares Outpost's markup with what it
 * printed before the choice existed: one hidden list, one anchor per
 * stored link, no source attributes.
 *
 * @package Outpost\Tests\Integration
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_Receipt_Renderer_Choice;
use PHPUnit\Framework\TestCase;
use WP_HTML_Tag_Processor;

final class ReceiptRendererDaymarkAbsentTest extends TestCase {

	private const LINKS = array(
		array(
			'platform_id' => 'instagram-feed',
			'url'         => 'https://www.instagram.com/p/abc',
			'added_at'    => '2026-12-05T10:00:00+00:00',
			'source'      => 'manual_share',
		),
		array(
			'platform_id' => 'x-twitter',
			'url'         => 'https://twitter.com/me/status/1234567890',
			'added_at'    => '2026-12-05T10:01:00+00:00',
			'source'      => 'manual_share',
		),
	);

	private int $post_id = 0;

	/** @var array<int, string> */
	private array $requests = array();

	/** @var callable|null */
	private $planted = null;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'wp_insert_post' ) ) {
			$this->markTestSkipped( 'Run via `npm run test:integration` inside wp-env tests-cli.' );
		}
		$this->assertFalse( class_exists( 'Daymark_Syndication_Links', false ), 'This suite runs without Daymark.' );

		$this->post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Receipt renderer without Daymark',
				'post_content' => 'Body.',
				'post_status'  => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $this->post_id );
		update_post_meta( $this->post_id, 'outpost_syndication_links', self::LINKS );

		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
		if ( null !== $this->planted ) {
			remove_filter( 'pre_option_' . Outpost_Receipt_Renderer_Choice::OPTION, $this->planted );
		}
		delete_option( Outpost_Receipt_Renderer_Choice::OPTION );
		if ( $this->post_id > 0 ) {
			wp_delete_post( $this->post_id, true );
		}
		unset( $GLOBALS['post'] );
		$this->assertSame( array(), $this->requests, 'No request leaves the test process.' );
		parent::tearDown();
	}

	/**
	 * @param mixed  $preempt Preempt value.
	 * @param array  $args    Request args.
	 * @param string $url     Request URL.
	 * @return \WP_Error
	 */
	public function refuse_http( $preempt, $args, $url ) {
		unset( $preempt, $args );
		$this->requests[] = (string) $url;
		return new \WP_Error( 'http_blocked', 'Outbound HTTP is refused in this test.' );
	}

	/**
	 * @return array<string, array{0: string|null}>
	 */
	public static function choices(): array {
		return array(
			'unset'    => array( null ),
			'separate' => array( 'separate' ),
			'outpost'  => array( 'outpost' ),
			'daymark'  => array( 'daymark' ),
			'unknown'  => array( 'everyone' ),
		);
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string|null $choice Stored option value.
	 */
	public function test_every_choice_prints_outposts_links_as_before( ?string $choice ): void {
		$this->store_choice( $choice );

		$GLOBALS['post'] = get_post( $this->post_id );
		$html            = (string) apply_filters( 'the_content', 'Body.' );

		$expected = '<div class="outpost-syndication-links" hidden>'
			. '<a class="u-syndication outpost-u-syndication-link" href="https://www.instagram.com/p/abc" rel="syndication">Instagram</a>'
			. '<a class="u-syndication outpost-u-syndication-link" href="https://twitter.com/me/status/1234567890" rel="syndication">X</a>'
			. '</div>';
		$this->assertStringContainsString( $expected, $html );
		$this->assertSame( 2, $this->count_anchors( $html ) );
		$this->assertStringNotContainsString( 'data-outpost-sources', $html );
		$this->assertSame( self::LINKS, get_post_meta( $this->post_id, 'outpost_syndication_links', true ), 'Stored links are unchanged.' );
	}

	public function test_password_form_and_excerpt_omit_receipts(): void {
		wp_update_post(
			array(
				'ID'            => $this->post_id,
				'post_password' => wp_generate_password( 16, false ),
			)
		);
		$GLOBALS['post'] = get_post( $this->post_id );
		$this->assertTrue( post_password_required( $this->post_id ) );
		$this->assertSame( 0, $this->count_anchors( apply_filters( 'the_content', get_the_content() ) ) );
		$this->assertSame( 0, $this->count_anchors( apply_filters( 'the_excerpt', get_the_excerpt() ) ) );
		$this->assertSame( self::LINKS, get_post_meta( $this->post_id, 'outpost_syndication_links', true ) );
	}

	public function test_unknown_stored_choice_reads_as_separate(): void {
		$this->store_choice( 'everyone' );
		$this->assertSame( 'separate', Outpost_Receipt_Renderer_Choice::mode() );
	}

	public function test_saving_an_unknown_choice_keeps_the_stored_one(): void {
		update_option( Outpost_Receipt_Renderer_Choice::OPTION, 'outpost' );
		update_option( Outpost_Receipt_Renderer_Choice::OPTION, 'everyone' );
		$this->assertSame( 'outpost', get_option( Outpost_Receipt_Renderer_Choice::OPTION ) );
	}

	/**
	 * Store a valid choice through the options API, or plant any other
	 * value as if the row held it (the sanitizer would refuse to save it).
	 *
	 * @param string|null $choice Choice, or null for none.
	 */
	private function store_choice( ?string $choice ): void {
		if ( null === $choice ) {
			return;
		}
		if ( in_array( $choice, array( 'separate', 'outpost', 'daymark' ), true ) ) {
			update_option( Outpost_Receipt_Renderer_Choice::OPTION, $choice );
			$this->assertSame( $choice, get_option( Outpost_Receipt_Renderer_Choice::OPTION ) );
			return;
		}
		$this->planted = static fn () => $choice;
		add_filter( 'pre_option_' . Outpost_Receipt_Renderer_Choice::OPTION, $this->planted );
	}

	private function count_anchors( string $html ): int {
		$count     = 0;
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'a' ) ) {
			if ( $processor->has_class( 'u-syndication' ) ) {
				++$count;
			}
		}
		return $count;
	}
}
