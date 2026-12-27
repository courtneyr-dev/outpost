<?php
/**
 * A cover's YouTube or Vimeo background keeps its address in the HTML sent to
 * Kit and Beehiiv. WordPress 7.2 drops it when it renders the block.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_POSSE_Content_Transformer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_HTML_Tag_Processor;

final class CoverVideoSrcTest extends TestCase {

	private const YOUTUBE = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
	private const VIMEO   = 'https://vimeo.com/76979871';

	private int $post_id = 0;

	protected function setUp(): void {
		parent::setUp();
		add_filter( 'pre_oembed_result', array( $this, 'embed' ), 10, 2 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_oembed_result', array( $this, 'embed' ), 10 );
		if ( $this->post_id > 0 ) {
			wp_delete_post( $this->post_id, true );
		}
		parent::tearDown();
	}

	/** Answers for the video sites, so nothing leaves the test. */
	public function embed( $result, string $url ): string {
		return self::VIMEO === $url
			? '<iframe src="https://player.vimeo.com/video/76979871?dnt=1"></iframe>'
			: '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ?feature=oembed"></iframe>';
	}

	private static function cover( string $url, string $inner = '<p>Words</p>' ): string {
		return '<!-- wp:cover {"url":"' . $url . '","backgroundType":"embed-video"} --><div class="wp-block-cover">'
			. '<figure class="wp-block-embed is-type-video wp-block-cover__video-background wp-block-cover__embed-background"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>'
			. '<div class="wp-block-cover__inner-container">' . $inner . '</div></div><!-- /wp:cover -->';
	}

	private function syndicated_html( string $content ): string {
		$this->post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'A cover',
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
			)
		);
		return Outpost_POSSE_Content_Transformer::to_html_with_canonical( $this->post_id );
	}

	/** @return string[] Each iframe's address without its query string. */
	private static function iframe_addresses( string $html ): array {
		$tags      = new WP_HTML_Tag_Processor( $html );
		$addresses = array();
		while ( $tags->next_tag( 'IFRAME' ) ) {
			$addresses[] = strtok( (string) $tags->get_attribute( 'src' ), '?' );
		}
		return $addresses;
	}

	/**
	 * The cover block has had YouTube and Vimeo backgrounds since WordPress 7.0.
	 * Older versions print no iframe for one. Ask the version, not the HTML:
	 * from 7.0 on, a missing iframe or address has to fail.
	 *
	 * @return string[]
	 */
	private static function since_wordpress_7( string ...$addresses ): array {
		return version_compare( get_bloginfo( 'version' ), '7.0', '>=' ) ? $addresses : array();
	}

	public function test_a_video_cover_keeps_its_address(): void {
		$this->assertSame(
			self::since_wordpress_7( 'https://www.youtube.com/embed/dQw4w9WgXcQ' ),
			self::iframe_addresses( $this->syndicated_html( self::cover( self::YOUTUBE ) ) )
		);
	}

	public function test_a_video_cover_inside_another_keeps_both_addresses(): void {
		$this->assertSame(
			self::since_wordpress_7( 'https://www.youtube.com/embed/dQw4w9WgXcQ', 'https://player.vimeo.com/video/76979871' ),
			self::iframe_addresses( $this->syndicated_html( self::cover( self::YOUTUBE, self::cover( self::VIMEO ) ) ) )
		);
	}

	public function test_covers_rendered_elsewhere_are_left_alone(): void {
		$before = do_blocks( self::cover( self::YOUTUBE ) );
		$throw  = static function (): void {
			throw new RuntimeException( 'A block failed to render.' );
		};
		add_filter( 'render_block_core/paragraph', $throw );
		try {
			$this->syndicated_html( '<!-- wp:paragraph --><p>Words</p><!-- /wp:paragraph -->' );
			$this->fail( 'The paragraph should have thrown.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'A block failed to render.', $error->getMessage() );
		} finally {
			remove_filter( 'render_block_core/paragraph', $throw );
		}

		$this->assertFalse( has_filter( 'render_block_core/cover' ) );
		$this->assertSame( $before, do_blocks( self::cover( self::YOUTUBE ) ) );
	}
}
