<?php
/**
 * Outpost_Receipt_Renderer_Choice
 *
 * Picks who prints a post's `u-syndication` links when Daymark is active
 * too (Daymark interoperability, TASK-OUTPOST-RECEIPTS).
 *
 * Daymark 0.23.0 prints an "Also on" line on a single Mark
 * (`Daymark_Syndication_Links::append_links()`, `the_content` priority
 * 20) from its own connector results and the copies publishing plugins
 * recorded (`Daymark_Plugin_Copies::for_post()`, filter
 * `daymark_plugin_copies`). Outpost prints its own hidden list from
 * `outpost_syndication_links` (`the_content` priority 99). A copy both
 * recorded is linked twice.
 *
 * Option `outpost_receipt_renderer`:
 *
 *   - `separate` (default): each plugin prints its own links, as before.
 *   - `outpost`: Outpost's list also carries the copies Daymark would
 *     have printed, each once, and Daymark's line is taken off
 *     `the_content`. Each link names where its copy was recorded. A
 *     list that holds Daymark's links shows to readers in that line's
 *     place. A site that turns Outpost's list off keeps Daymark's line.
 *   - `daymark`: Outpost's links join Daymark's list through
 *     `daymark_plugin_copies` (plugin `outpost`), and Outpost leaves out
 *     the links Daymark prints. Daymark only prints on a single Mark in
 *     the main loop, so everywhere else Outpost prints its own links.
 *
 * Either way a link is only moved, never dropped: Outpost yields a link
 * only where Daymark prints it in the same `the_content` call, and takes
 * Daymark's links only where Daymark would have printed them. Stored
 * receipts are never written. Without Daymark, every choice prints
 * Outpost's own links.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Receipt_Renderer_Choice {

	public const OPTION   = 'outpost_receipt_renderer';
	public const SEPARATE = 'separate';
	public const OUTPOST  = 'outpost';
	public const DAYMARK  = 'daymark';

	private const MODES = array( self::SEPARATE, self::OUTPOST, self::DAYMARK );

	/** Priority of Outpost's check, just ahead of Daymark's line (20). */
	private const YIELD_PRIORITY = 19;

	/**
	 * Daymark's `the_content` callback and its priority, while Outpost
	 * has taken it off the hook for the `outpost` choice.
	 *
	 * @var array{0: callable, 1: int}|null
	 */
	private static $taken = null;

	/**
	 * Called from Outpost's `init` callback.
	 */
	public static function register(): void {
		register_setting(
			'outpost_settings_group',
			self::OPTION,
			array(
				'type'              => 'string',
				'description'       => __( 'Who prints syndication links when Daymark is active.', 'outpost-mobile-publishing' ),
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::SEPARATE,
				'show_in_rest'      => array(
					'schema' => array( 'enum' => self::MODES ),
				),
			)
		);
		add_action( 'admin_init', array( self::class, 'register_settings_field' ), 20 );
		add_filter( 'the_content', array( self::class, 'sync_daymark_line' ), self::YIELD_PRIORITY );
		add_filter( 'daymark_plugin_copies', array( self::class, 'add_outpost_copies' ), 10, 2 );
	}

	/**
	 * The saved choice. A missing or unknown value is `separate`.
	 */
	public static function mode(): string {
		$mode = get_option( self::OPTION, self::SEPARATE );
		return in_array( $mode, self::MODES, true ) ? (string) $mode : self::SEPARATE;
	}

	/**
	 * Keep the stored choice when a submitted value is unknown.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize( $value ): string {
		return in_array( $value, self::MODES, true ) ? (string) $value : self::mode();
	}

	/**
	 * Suppress Daymark's line while the password form is shown, or under the `outpost` choice
	 * when Outpost prints its list in this call, and put it back
	 * otherwise. Runs on every `the_content` call, so a changed choice
	 * applies to the next call.
	 *
	 * @param mixed $content Post content, passed through unchanged.
	 * @return mixed
	 */
	public static function sync_daymark_line( $content ) {
		$post_id = (int) get_the_ID();
		$locked  = $post_id > 0 && self::daymark_prints_here( $post_id ) && post_password_required( $post_id );
		if ( $locked || ( self::OUTPOST === self::mode() && self::outpost_prints( $post_id ) ) ) {
			// Look every time: something may have put Daymark's line back.
			$found = self::daymark_callback();
			if ( null !== $found && $found[1] > self::YIELD_PRIORITY ) {
				remove_filter( 'the_content', $found[0], $found[1] );
				self::$taken = $found;
			} elseif ( null !== $found ) {
				// Hooked where this pass can't take it: Daymark prints.
				self::$taken = null;
			}
		} elseif ( null !== self::$taken ) {
			add_filter( 'the_content', self::$taken[0], self::$taken[1] );
			self::$taken = null;
		}
		return $content;
	}

	/**
	 * The links Outpost prints in this `the_content` call.
	 *
	 * Each entry is `url`, `label`, and `sources`: where the copy was
	 * recorded (`outpost`, `daymark` for Daymark's own connectors, or
	 * `daymark:<plugin>` for a copy Daymark read from another plugin).
	 *
	 * @param int                                                           $post_id Post id.
	 * @param array<int, array{url: string, label: string, sources: string[]}> $own     Outpost's links.
	 * @return array<int, array{url: string, label: string, sources: string[]}>
	 */
	public static function content_entries( int $post_id, array $own ): array {
		$mode = self::mode();
		if ( self::SEPARATE === $mode || ! self::daymark_prints_here( $post_id ) ) {
			return $own;
		}

		if ( self::OUTPOST === $mode ) {
			// Daymark's line is still on the hook, so it prints its own.
			if ( null === self::$taken ) {
				return $own;
			}
			return self::merge( $own, self::daymark_entries( $post_id ) );
		}

		// `daymark`: leave out only what Daymark prints in this call.
		if ( null === self::daymark_callback() ) {
			return $own;
		}
		$printed = array();
		foreach ( Daymark_Syndication_Links::links( $post_id ) as $link ) {
			$printed[ self::key( $link['url'] ) ] = true;
		}
		return array_values(
			array_filter(
				$own,
				static function ( array $entry ) use ( $printed ): bool {
					$key = self::key( $entry['url'] );
					return '' === $key || ! isset( $printed[ $key ] );
				}
			)
		);
	}

	/**
	 * Hand Outpost's links to Daymark under the `daymark` choice.
	 *
	 * @param mixed $copies  Copies Daymark found.
	 * @param mixed $post_id Post id.
	 * @return mixed
	 */
	public static function add_outpost_copies( $copies, $post_id = 0 ) {
		if (
			! is_array( $copies )
			|| self::DAYMARK !== self::mode()
			|| (int) $post_id <= 0
			|| post_password_required( (int) $post_id )
			|| ! class_exists( 'Daymark_Syndication_Links', false )
			|| Daymark_Syndication_Links::syndication_links_plugin_active()
		) {
			return $copies;
		}
		foreach ( Outpost_Manual_Share_Syndication_Writeback::get_links( (int) $post_id ) as $entry ) {
			$platform = (string) $entry['platform_id'];
			$copies[] = array(
				'service'      => sanitize_key( $platform ),
				'label'        => Outpost_Syndication_Links_Renderer::label_for( $platform ),
				'url'          => (string) $entry['url'],
				'plugin'       => 'outpost',
				'plugin_label' => 'Outpost',
			);
		}
		return $copies;
	}

	/**
	 * Whether Daymark prints its line in this `the_content` call: the
	 * same test as `Daymark_Syndication_Links::append_links()` 0.23.0.
	 *
	 * @param int $post_id Post id.
	 */
	private static function daymark_prints_here( int $post_id ): bool {
		return class_exists( 'Daymark_Syndication_Links', false )
			&& class_exists( 'Daymark_Plugin_Copies', false )
			&& is_singular()
			&& in_the_loop()
			&& is_main_query()
			&& (int) get_the_ID() === $post_id
			&& '1' === get_post_meta( $post_id, '_daymark_is_mark', true )
			&& ! Daymark_Syndication_Links::syndication_links_plugin_active();
	}

	/**
	 * Whether Outpost's list prints later in this `the_content` call: its
	 * renderer is hooked after this check, and the
	 * `outpost_render_syndication_links` filter allows it for the post.
	 * A site that turns the list off keeps Daymark's line.
	 *
	 * @param int $post_id Post id, as the renderer reads it.
	 */
	private static function outpost_prints( int $post_id ): bool {
		$priority = has_filter( 'the_content', array( Outpost_Syndication_Links_Renderer::class, 'append_links' ) );
		return $post_id > 0
			&& false !== $priority
			&& $priority > self::YIELD_PRIORITY
			&& (bool) apply_filters(
				'outpost_render_syndication_links',
				true,
				$post_id,
				Outpost_Manual_Share_Syndication_Writeback::get_links( $post_id )
			);
	}

	/**
	 * Daymark's links for a post, each with every place it was recorded:
	 * `daymark` for Daymark's own connector result
	 * (`_daymark_external_posts`, read as Daymark 0.23.0 reads it) and
	 * `daymark:<plugin>` for each publishing plugin's copy.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, array{url: string, label: string, sources: string[]}>
	 */
	private static function daymark_entries( int $post_id ): array {
		$sources  = array();
		$external = json_decode( (string) get_post_meta( $post_id, '_daymark_external_posts', true ), true );
		foreach ( is_array( $external ) ? $external : array() as $reference ) {
			if ( is_array( $reference ) && ! empty( $reference['external_url'] ) ) {
				$sources[ self::key( (string) $reference['external_url'] ) ][] = 'daymark';
			}
		}
		foreach ( Daymark_Plugin_Copies::for_post( $post_id ) as $copy ) {
			if ( '' !== $copy['url'] ) {
				$sources[ self::key( $copy['url'] ) ][] = 'daymark:' . sanitize_key( $copy['plugin'] );
			}
		}
		$entries = array();
		foreach ( Daymark_Syndication_Links::links( $post_id ) as $link ) {
			$key       = self::key( $link['url'] );
			$entries[] = array(
				'url'     => $link['url'],
				'label'   => $link['label'],
				'sources' => array_values( array_unique( $sources[ $key ] ?? array( 'daymark' ) ) ),
			);
		}
		return $entries;
	}

	/**
	 * One entry per copy: a link recorded by both plugins keeps both
	 * sources. An Outpost link whose address can't be read is kept.
	 *
	 * @param array<int, array{url: string, label: string, sources: string[]}> $own     Outpost's links.
	 * @param array<int, array{url: string, label: string, sources: string[]}> $daymark Daymark's links.
	 * @return array<int, array{url: string, label: string, sources: string[]}>
	 */
	private static function merge( array $own, array $daymark ): array {
		$out   = array();
		$index = array();
		foreach ( array_merge( $own, $daymark ) as $entry ) {
			$key = self::key( $entry['url'] );
			if ( '' !== $key && isset( $index[ $key ] ) ) {
				$at = $index[ $key ];
				foreach ( $entry['sources'] as $source ) {
					if ( ! in_array( $source, $out[ $at ]['sources'], true ) ) {
						$out[ $at ]['sources'][] = $source;
					}
				}
				continue;
			}
			if ( '' !== $key ) {
				$index[ $key ] = count( $out );
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Daymark's address key: an X status by ID, a Bluesky post by record
	 * key, anything else by host and path.
	 *
	 * @param string $url Address.
	 */
	private static function key( string $url ): string {
		return Daymark_Plugin_Copies::url_key( $url );
	}

	/**
	 * Daymark's `the_content` callback and priority, found by its class
	 * and method, or null when it isn't hooked.
	 *
	 * @return array{0: callable, 1: int}|null
	 */
	private static function daymark_callback(): ?array {
		global $wp_filter;
		if ( ! class_exists( 'Daymark_Syndication_Links', false ) || ! isset( $wp_filter['the_content'] ) ) {
			return null;
		}
		foreach ( $wp_filter['the_content']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if (
					is_array( $function )
					&& $function[0] instanceof Daymark_Syndication_Links
					&& 'append_links' === $function[1]
				) {
					return array( $function, (int) $priority );
				}
			}
		}
		return null;
	}

	/**
	 * Settings → Outpost: one radio group in its own section.
	 */
	public static function register_settings_field(): void {
		add_settings_section(
			'outpost_settings_receipts',
			__( 'Syndication links', 'outpost-mobile-publishing' ),
			array( self::class, 'render_section_intro' ),
			'outpost-settings'
		);
		add_settings_field(
			self::OPTION,
			__( 'Who prints them', 'outpost-mobile-publishing' ),
			array( self::class, 'render_field' ),
			'outpost-settings',
			'outpost_settings_receipts'
		);
	}

	public static function render_section_intro(): void {
		echo '<p>' . esc_html__( 'Outpost and Daymark each link a post to its copies on other networks. Choose who prints those links when both plugins are active. Saved links stay as they are, whichever you choose.', 'outpost-mobile-publishing' ) . '</p>';
		if ( ! class_exists( 'Daymark_Syndication_Links', false ) ) {
			echo '<p>' . esc_html__( 'Daymark isn\'t active, so Outpost prints its own links whatever you choose.', 'outpost-mobile-publishing' ) . '</p>';
		}
	}

	public static function render_field(): void {
		$choices = array(
			self::SEPARATE => __( 'Each plugin prints its own links. A copy both plugins recorded is linked twice.', 'outpost-mobile-publishing' ),
			self::OUTPOST  => __( 'Outpost prints one "Also on" list with Daymark\'s copies in it, in place of Daymark\'s line. Readers see it when it holds a Daymark copy.', 'outpost-mobile-publishing' ),
			self::DAYMARK  => __( 'Daymark\'s "Also on" line includes Outpost\'s links on a single Mark. Outpost still prints its links everywhere else.', 'outpost-mobile-publishing' ),
		);
		$current = self::mode();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Who prints syndication links', 'outpost-mobile-publishing' ) . '</legend>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<label><input type="radio" name="%1$s" value="%2$s"%3$s> %4$s</label><br>',
				esc_attr( self::OPTION ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
	}
}
