<?php
/**
 * Daymark 0.23.0 and Outpost syndication links under each renderer
 * choice (TASK-OUTPOST-RECEIPTS, SC-RECEIPTS, SC-PRIVACY).
 *
 * One post carries both receipt sources: Daymark's own connector result
 * (`_daymark_external_posts`), copies Daymark reads from Share on Mastodon,
 * XPoster and ActivityPub meta, and Outpost's `outpost_syndication_links`.
 * Two addresses repeat across sources (a toot with and without a trailing
 * slash, a tweet as twitter.com and x.com), two destinations have no
 * recorded address (XPoster's Bluesky hash, ActivityPub), and Outpost has
 * a POSSE target with no receipt. That makes three recorded copies.
 *
 * Every case renders through WordPress's main query and the real
 * `the_content` filters, then parses the anchors. Outbound HTTP is refused
 * and any attempt fails the test.
 *
 * @package Outpost\Tests\IntegrationDaymark
 */

declare(strict_types=1);

namespace Outpost\Tests\IntegrationDaymark;

use Daymark_Plugin_Copies;
use Daymark_Syndication_Links;
use Outpost_Receipt_Renderer_Choice;
use Outpost_Syndication_Links_Renderer;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

final class ReceiptRendererTest extends WP_UnitTestCase {

	private const TOOT      = 'mastodon.example/@me/111';
	private const TWEET     = 'x:1234567890';
	private const INSTAGRAM = 'instagram.com/p/abc';

	/** Elements with no closing tag. */
	private const VOID = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR' );

	private const OUTPOST_LINKS = array(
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
		array(
			'platform_id' => 'mastodon',
			'url'         => 'https://mastodon.example/@me/111',
			'added_at'    => '2026-12-05T10:02:00+00:00',
			'source'      => 'capture_syndication',
		),
	);

	private int $author = 0;

	/** @var array<int, string> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		Daymark_Syndication_Links::reset();
		// A line an earlier test took stays taken in this static.
		( new \ReflectionProperty( Outpost_Receipt_Renderer_Choice::class, 'taken' ) )->setValue( null, null );
		$this->author   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
		$this->assertSame( array(), $this->requests, 'No request leaves the test process.' );
		parent::tear_down();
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

	public function test_plugins_loaded(): void {
		$this->assertSame( '0.23.0', DAYMARK_VERSION );
		$this->assertSame( 20, $this->priority_of( Daymark_Syndication_Links::class, 'append_links' ) );
		$this->assertSame( 99, $this->priority_of( 'Outpost_Syndication_Links_Renderer', 'append_links' ) );
		$this->assertSame( 19, $this->priority_of( Outpost_Receipt_Renderer_Choice::class, 'sync_daymark_line' ) );
		$this->assertSame( 'separate', Outpost_Receipt_Renderer_Choice::mode() );
	}

	public function test_separate_keeps_both_lines_as_before(): void {
		$post_id = $this->make_post();
		$out     = $this->render_single( $post_id );

		$this->assertSame( 1, $out['daymark_lines'] );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame(
			array(
				self::INSTAGRAM => 1,
				self::TOOT      => 2,
				self::TWEET     => 2,
			),
			$out['keys'],
			'Each plugin prints its own copies, so a copy both recorded is linked twice.'
		);
		$this->assertSame( array( null, null, null ), array_column( $out['outpost'], 'sources' ) );
		$this->assertSame( 1, $out['outpost_hidden'], "Outpost's own list stays hidden, as on main." );
		$this->assertStringEndsWith( Outpost_Syndication_Links_Renderer::render_for_post( $post_id ), $out['html'] );
	}

	public function test_outpost_choice_prints_each_copy_once_with_its_sources(): void {
		$post_id = $this->make_post();
		$this->choose( 'outpost' );
		$out = $this->render_single( $post_id );

		$this->assertSame( 0, $out['daymark_lines'], 'Daymark\'s line is off.' );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertSame(
			array(
				'https://www.instagram.com/p/abc'          => 'outpost',
				'https://twitter.com/me/status/1234567890' => 'outpost daymark:xposter',
				'https://mastodon.example/@me/111'         => 'outpost daymark daymark:share-on-mastodon',
			),
			array_column( $out['outpost'], 'sources', 'href' )
		);
	}

	/**
	 * Under `outpost`, Daymark's "Also on" line is off, so the list that
	 * carries its links must be one readers see.
	 */
	public function test_outpost_choice_shows_its_list_when_it_holds_daymarks_links(): void {
		$post_id = $this->make_post();
		$this->choose( 'outpost' );
		$out = $this->render_single( $post_id );

		$this->assertSame( 0, $out['daymark_lines'] );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame(
			0,
			$out['outpost_hidden'],
			'No hidden attribute, hiding class or display:none on the list that carries Daymark\'s links, or on any element around it.'
		);

		$daymark = array();
		foreach ( Daymark_Syndication_Links::links( $post_id ) as $link ) {
			$daymark[] = Daymark_Plugin_Copies::url_key( $link['url'] );
		}
		sort( $daymark );
		$this->assertSame( array( self::TOOT, self::TWEET ), $daymark, 'Daymark would print 2 copies.' );

		$printed = array();
		foreach ( $out['outpost'] as $anchor ) {
			$key             = Daymark_Plugin_Copies::url_key( $anchor['href'] );
			$printed[ $key ] = ( $printed[ $key ] ?? 0 ) + 1;
		}
		foreach ( $daymark as $key ) {
			$this->assertSame( 1, $printed[ $key ] ?? 0, "Outpost's visible list links {$key} once." );
		}
	}

	public function test_daymark_choice_prints_each_copy_once_in_daymarks_line(): void {
		$post_id = $this->make_post();
		$this->choose( 'daymark' );
		$out = $this->render_single( $post_id );

		$this->assertSame( 1, $out['daymark_lines'] );
		$this->assertSame( 0, $out['outpost_lists'], 'Daymark prints every Outpost link, so Outpost prints none.' );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertContains( 'https://www.instagram.com/p/abc', array_column( $out['daymark'], 'href' ) );

		$outpost_copies = array_values(
			array_filter(
				Daymark_Plugin_Copies::for_post( $post_id ),
				static fn ( array $copy ): bool => 'outpost' === $copy['plugin']
			)
		);
		$this->assertSame(
			array(
				array(
					'service'      => 'instagram-feed',
					'label'        => 'Instagram',
					'url'          => 'https://www.instagram.com/p/abc',
					'plugin'       => 'outpost',
					'plugin_label' => 'Outpost',
				),
			),
			$outpost_copies,
			'Daymark keeps Outpost as the source of the copy only Outpost recorded.'
		);
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_unrecorded_destinations_print_nothing( string $choice ): void {
		$post_id = $this->make_post();
		$this->choose( $choice );
		$out = $this->render_single( $post_id );

		$this->assertSame( array( self::INSTAGRAM, self::TOOT, self::TWEET ), array_keys( $out['keys'] ) );
		foreach ( array_merge( $out['outpost'], $out['daymark'] ) as $anchor ) {
			$this->assertNotSame( '', $anchor['href'] );
			$this->assertStringNotContainsString( 'bsky', $anchor['href'] );
		}
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_receipts_follow_password_access( string $choice ): void {
		$password = wp_generate_password( 16, false );
		$post_id  = $this->make_post( array( 'post_password' => $password ) );
		$this->choose( $choice );
		wp_set_current_user( 0 );
		$locked = $this->render_single( $post_id );
		$this->assertStringContainsString( 'name="post_password"', $locked['html'] );
		$this->assertSame( array(), $locked['keys'] );
		$this->assertSame( array(), Outpost_Receipt_Renderer_Choice::add_outpost_copies( array(), $post_id ) );

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$cookie = 'wp-postpass_' . COOKIEHASH;
		try {
			$_COOKIE[ $cookie ] = ( new \PasswordHash( 8, true ) )->HashPassword( $password );
			$this->assertFalse( post_password_required( $post_id ) );
			$open = $this->render_single( $post_id );
			$this->assertArrayHasKey( self::INSTAGRAM, $open['keys'] );
			$this->assertArrayHasKey( self::TOOT, $open['keys'] );
			$this->assertSame( self::OUTPOST_LINKS, get_post_meta( $post_id, 'outpost_syndication_links', true ) );
		} finally {
			unset( $_COOKIE[ $cookie ] );
		}
		$this->assertSame( array(), $this->render_single( $post_id )['keys'] );
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_private_post_hides_every_link_from_visitors_and_keeps_outposts_for_its_author( string $choice ): void {
		$post_id = $this->make_post( array( 'post_status' => 'private' ) );
		$this->choose( $choice );

		wp_set_current_user( 0 );
		$anonymous = $this->render_single( $post_id );
		$this->assertTrue( is_404(), 'A visitor gets a 404 for a private post.' );
		$this->assertSame( array(), $anonymous['keys'] );

		wp_set_current_user( $this->author );
		$author = $this->render_single( $post_id );
		$this->assertTrue( is_singular(), 'The author sees the private post.' );
		foreach ( array( self::INSTAGRAM, self::TOOT, self::TWEET ) as $key ) {
			$this->assertGreaterThanOrEqual( 1, $author['keys'][ $key ] ?? 0, "Outpost's {$key} still prints for the author." );
		}
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_ordinary_post_prints_outposts_links_as_before( string $choice ): void {
		$post_id = $this->make_post( array(), false );
		$this->choose( $choice );
		$out = $this->render_single( $post_id );

		$this->assertSame( 0, $out['daymark_lines'], 'Daymark prints its line on Marks only.' );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertSame( array( null, null, null ), array_column( $out['outpost'], 'sources' ) );
		$this->assertSame( 1, $out['outpost_hidden'] );
		$this->assertStringEndsWith( Outpost_Syndication_Links_Renderer::render_for_post( $post_id ), $out['html'] );
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_archive_prints_outposts_own_links( string $choice ): void {
		$post_id = $this->make_post();
		$this->choose( $choice );

		$this->go_to( home_url( '/' ) );
		$this->assertFalse( is_singular() );
		$html = '';
		while ( have_posts() ) {
			the_post();
			if ( get_the_ID() === $post_id ) {
				$html .= (string) apply_filters( 'the_content', get_the_content() );
			}
		}
		$out = $this->parse( $html );

		$this->assertSame( 0, $out['daymark_lines'], 'Daymark prints nothing on an archive.' );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertSame( array( null, null, null ), array_column( $out['outpost'], 'sources' ) );
		$this->assertSame( 1, $out['outpost_hidden'] );
	}

	public function test_switching_choices_keeps_receipts_and_every_copy_prints(): void {
		$post_id = $this->make_post();
		$before  = get_post_meta( $post_id );

		foreach ( array( 'separate', 'outpost', 'daymark', 'outpost', 'separate', 'daymark', 'separate' ) as $choice ) {
			$this->choose( $choice );
			$out = $this->render_single( $post_id );
			if ( 'separate' === $choice ) {
				$this->assertSame( array( self::INSTAGRAM, self::TOOT, self::TWEET ), array_keys( $out['keys'] ), "After switching to {$choice}" );
			} else {
				$this->assertSame( $this->each_once(), $out['keys'], "After switching to {$choice}" );
			}
		}

		$this->assertSame( $before, get_post_meta( $post_id ), 'Switching writes no receipt.' );
	}

	public function test_outpost_choice_takes_daymarks_line_again_when_it_is_put_back(): void {
		global $wp_filter;
		$post_id = $this->make_post();
		$this->choose( 'outpost' );
		$daymark = null;
		foreach ( $wp_filter['the_content']->callbacks[20] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Daymark_Syndication_Links ) {
				$daymark = $callback['function'];
			}
		}
		$this->assertNotNull( $daymark, "Daymark's line is hooked at 20." );

		$this->assertSame( $this->each_once(), $this->render_single( $post_id )['keys'] );
		// Another plugin, or a later bootstrap step, hooks the line again.
		add_filter( 'the_content', $daymark, 20 );
		$again = $this->render_single( $post_id );

		$this->assertSame( 0, $again['daymark_lines'] );
		$this->assertSame( $this->each_once(), $again['keys'] );
	}

	/**
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_syndication_links_plugin_leaves_outpost_printing_its_own( string $choice ): void {
		add_filter( 'daymark_syndication_links_plugin_active', '__return_true' );
		$post_id = $this->make_post();
		$this->choose( $choice );
		$out = $this->render_single( $post_id );
		remove_filter( 'daymark_syndication_links_plugin_active', '__return_true' );

		$this->assertSame( 0, $out['daymark_lines'], 'Daymark hands its copies to Syndication Links instead.' );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertSame( array( null, null, null ), array_column( $out['outpost'], 'sources' ) );
		$this->assertSame( 1, $out['outpost_hidden'] );
	}

	/**
	 * A site that turns Outpost's list off keeps Daymark's line under
	 * `outpost`, the same as under `separate`, and Outpost takes the line
	 * again once its list is back.
	 *
	 * @dataProvider outpost_list_off
	 *
	 * @param string $how How the site turns Outpost's list off.
	 */
	public function test_outpost_choice_leaves_daymarks_line_when_outposts_list_is_off( string $how ): void {
		$post_id  = $this->make_post();
		$renderer = array( 'Outpost_Syndication_Links_Renderer', 'append_links' );
		if ( 'filter' === $how ) {
			add_filter( 'outpost_render_syndication_links', '__return_false' );
		} else {
			$this->assertTrue( remove_filter( 'the_content', $renderer, 99 ) );
		}

		$this->choose( 'separate' );
		$separate = $this->render_single( $post_id );
		$this->choose( 'outpost' );
		$outpost = $this->render_single( $post_id );

		$this->assertSame( 1, $separate['daymark_lines'] );
		$this->assertSame( 0, $separate['outpost_lists'] );
		$this->assertSame(
			array(
				self::TOOT  => 1,
				self::TWEET => 1,
			),
			$separate['keys']
		);
		$this->assertSame( $separate, $outpost, "With Outpost's list off, the post shows Daymark's line as under separate." );

		if ( 'filter' === $how ) {
			remove_filter( 'outpost_render_syndication_links', '__return_false' );
		} else {
			add_filter( 'the_content', $renderer, 99 );
		}
		$back = $this->render_single( $post_id );
		$this->assertSame( 0, $back['daymark_lines'] );
		$this->assertSame( $this->each_once(), $back['keys'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function outpost_list_off(): array {
		return array(
			'filter returns false'   => array( 'filter' ),
			'theme removes renderer' => array( 'renderer' ),
		);
	}

	/**
	 * "The reader disabled", read as Daymark active with its own line
	 * turned off: Outpost prints its own list in every choice.
	 *
	 * @dataProvider choices
	 *
	 * @param string $choice Renderer choice.
	 */
	public function test_daymarks_line_turned_off_leaves_outpost_printing_its_own( string $choice ): void {
		global $wp_filter;
		$post_id = $this->make_post();
		$daymark = null;
		foreach ( $wp_filter['the_content']->callbacks[20] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Daymark_Syndication_Links ) {
				$daymark = $callback['function'];
			}
		}
		$this->assertNotNull( $daymark, "Daymark's line is hooked at 20." );
		$this->assertTrue( remove_filter( 'the_content', $daymark, 20 ) );
		$this->choose( $choice );
		$out = $this->render_single( $post_id );

		$this->assertSame( 0, $out['daymark_lines'] );
		$this->assertSame( 1, $out['outpost_lists'] );
		$this->assertSame( $this->each_once(), $out['keys'] );
		$this->assertSame( array( null, null, null ), array_column( $out['outpost'], 'sources' ) );
		$this->assertSame( 1, $out['outpost_hidden'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function choices(): array {
		return array(
			'separate' => array( 'separate' ),
			'outpost'  => array( 'outpost' ),
			'daymark'  => array( 'daymark' ),
		);
	}

	/**
	 * @return array<string, int>
	 */
	private function each_once(): array {
		return array(
			self::INSTAGRAM => 1,
			self::TOOT      => 1,
			self::TWEET     => 1,
		);
	}

	private function choose( string $choice ): void {
		update_option( Outpost_Receipt_Renderer_Choice::OPTION, $choice );
		$this->assertSame( $choice, Outpost_Receipt_Renderer_Choice::mode() );
	}

	/**
	 * A post with both receipt sources.
	 *
	 * @param array<string, mixed> $args Post args.
	 * @param bool                 $mark Whether Daymark made it a Mark.
	 */
	private function make_post( array $args = array(), bool $mark = true ): int {
		$post_id = self::factory()->post->create(
			array_merge(
				array(
					'post_author'  => $this->author,
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p>A Mark with copies.</p><!-- /wp:paragraph -->',
				),
				$args
			)
		);
		if ( $mark ) {
			update_post_meta( $post_id, '_daymark_is_mark', '1' );
		}
		// Daymark's own connector result.
		update_post_meta(
			$post_id,
			'_daymark_external_posts',
			wp_slash(
				wp_json_encode(
					array(
						array(
							'external_url' => 'https://mastodon.example/@me/111',
							'label'        => 'Mastodon',
						),
					)
				)
			)
		);
		// Copies Daymark reads from publishing plugins.
		update_post_meta( $post_id, '_share_on_mastodon_url', 'https://mastodon.example/@me/111/' );
		update_post_meta( $post_id, '_wpt_tweet_id', '1234567890' );
		update_post_meta( $post_id, '_wpt_bluesky_id', 'bafyreihash' );
		update_post_meta( $post_id, 'activitypub_status', 'federated' );
		// Outpost's receipts, and a POSSE target with none.
		update_post_meta( $post_id, 'outpost_syndication_links', self::OUTPOST_LINKS );
		update_post_meta( $post_id, '_outpost_posse_targets', array( 'bluesky' ) );
		return $post_id;
	}

	/**
	 * Render a single post through the main query and `the_content`.
	 *
	 * @param int $post_id Post id.
	 * @return array{daymark_lines: int, outpost_lists: int, outpost_hidden: int, keys: array<string, int>, outpost: array<int, array{href: string, sources: ?string}>, daymark: array<int, array{href: string, sources: ?string}>, html: string}
	 */
	private function render_single( int $post_id ): array {
		$this->go_to( home_url( '/?p=' . $post_id ) );
		$html = '';
		while ( have_posts() ) {
			the_post();
			$this->assertSame( $post_id, get_the_ID() );
			$html .= (string) apply_filters( 'the_content', get_the_content() );
		}
		return $this->parse( $html );
	}

	/**
	 * @param string $html Rendered content.
	 * @return array{daymark_lines: int, outpost_lists: int, outpost_hidden: int, keys: array<string, int>, outpost: array<int, array{href: string, sources: ?string}>, daymark: array<int, array{href: string, sources: ?string}>, html: string}
	 */
	private function parse( string $html ): array {
		$out  = array(
			'daymark_lines'  => 0,
			'outpost_lists'  => 0,
			'outpost_hidden' => 0,
			'keys'           => array(),
			'outpost'        => array(),
			'daymark'        => array(),
			'html'           => $html,
		);
		$tags = new WP_HTML_Tag_Processor( $html );
		// Open elements, each with whether it hides what it holds.
		$open = array();
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( $tags->is_tag_closer() ) {
				for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
					if ( $tag === $open[ $i ]['tag'] ) {
						$open = array_slice( $open, 0, $i );
						break;
					}
				}
				continue;
			}
			$hides = $this->hides( $tags );
			if ( 'DIV' === $tag && $tags->has_class( 'outpost-syndication-links' ) ) {
				++$out['outpost_lists'];
				if ( $hides || in_array( true, array_column( $open, 'hides' ), true ) ) {
					++$out['outpost_hidden'];
				}
			}
			if ( ! in_array( $tag, self::VOID, true ) ) {
				$open[] = array(
					'tag'   => $tag,
					'hides' => $hides,
				);
			}
			if ( 'P' === $tag && $tags->has_class( 'daymark-syndication-links' ) ) {
				++$out['daymark_lines'];
			}
			if ( 'A' !== $tags->get_tag() || ! $tags->has_class( 'u-syndication' ) ) {
				continue;
			}
			$href    = (string) $tags->get_attribute( 'href' );
			$sources = $tags->get_attribute( 'data-outpost-sources' );
			$by      = $tags->has_class( 'outpost-u-syndication-link' ) ? 'outpost' : 'daymark';

			$out[ $by ][]        = array(
				'href'    => $href,
				'sources' => is_string( $sources ) ? $sources : null,
			);
			$key                 = Daymark_Plugin_Copies::url_key( $href );
			$out['keys'][ $key ] = ( $out['keys'][ $key ] ?? 0 ) + 1;
		}
		ksort( $out['keys'] );
		return $out;
	}

	/**
	 * Whether an element hides itself and what it holds from readers.
	 *
	 * @param WP_HTML_Tag_Processor $tags Processor on an opening tag.
	 */
	private function hides( WP_HTML_Tag_Processor $tags ): bool {
		$style = strtolower( str_replace( ' ', '', (string) $tags->get_attribute( 'style' ) ) );
		return null !== $tags->get_attribute( 'hidden' )
			|| false !== strpos( $style, 'display:none' )
			|| false !== strpos( $style, 'visibility:hidden' )
			|| (bool) $tags->has_class( 'hidden' )
			|| (bool) $tags->has_class( 'screen-reader-text' )
			|| (bool) $tags->has_class( 'visually-hidden' )
			|| (bool) $tags->has_class( 'sr-only' );
	}

	private function priority_of( string $class_name, string $method ): ?int {
		global $wp_filter;
		foreach ( $wp_filter['the_content']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_a( $function[0], $class_name, true ) && $method === $function[1] ) {
					return (int) $priority;
				}
			}
		}
		return null;
	}
}
