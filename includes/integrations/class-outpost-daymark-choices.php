<?php
/**
 * Outpost and Daymark on one site: entry points and senders.
 *
 * Daymark 0.23.0 runs its own app at /daymark (or /daymark-app), with its
 * own manifest, share target and admin bar launcher, and turns publishing
 * helpers such as ATmosphere (Bluesky) and Share on Mastodon on or off per
 * Mark. Outpost's Bridgy Publish chips reach the same networks. This class
 * lets the site owner choose, from Outpost's settings, which app each entry
 * point opens, and which sender posts when one post would reach a network
 * through both.
 *
 * Every choice starts unset, which keeps today's behavior, and every
 * callback returns early unless Daymark is loaded. Nothing here reads or
 * copies Daymark or helper credentials: account names come from Daymark's
 * public helper list and are shown, never stored.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Daymark_Choices {

	public const TAB = 'daymark_choices';

	/**
	 * Post meta naming the helpers held for a post Outpost published while
	 * the site gave that network to Outpost or held it. JSON list of
	 * Daymark helper ids.
	 */
	public const HELD_META = '_outpost_daymark_held_helpers';

	public const ENTRY_POINTS = array( 'launcher', 'install', 'share_target' );

	private const ENTRY_VALUES = array( 'both', 'outpost', 'daymark' );

	private const SENDER_VALUES = array( 'outpost', 'daymark', 'hold' );

	/**
	 * Helpers with a supported per-post pre-send control: ATmosphere's
	 * `atmosphere_disabled` opt-out meta and Share on Mastodon's
	 * `share_on_mastodon_enabled` filter, the same controls Daymark 0.23.0
	 * drives (Daymark_Publish_Helpers::adapters()).
	 */
	private const HOLDABLE = array( 'atmosphere', 'share-on-mastodon' );

	private static bool $registered = false;

	/**
	 * Helper ids to hold for the post the current Micropub request creates.
	 *
	 * @var array<int, string>
	 */
	private static array $pending = array();

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_filter( 'outpost_settings_tabs', array( self::class, 'add_tab' ) );
		add_filter( 'outpost_settings_fields_' . self::TAB, array( self::class, 'fields' ) );
		add_filter( 'outpost_pwa_manifest', array( self::class, 'filter_manifest' ) );
		add_filter( 'outpost_pwa_installable', array( self::class, 'filter_installable' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 101 );
		add_filter( 'outpost_bridgy_publish_silo_offered', array( self::class, 'filter_silo_offered' ), 10, 2 );
		add_filter( 'before_micropub', array( self::class, 'filter_micropub_input' ), 20 );
		add_action( 'after_micropub', array( self::class, 'clear_pending' ), 99, 0 );
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 1, 3 );
		add_filter( 'share_on_mastodon_enabled', array( self::class, 'filter_share_on_mastodon' ), 20, 2 );
	}

	public static function daymark_active(): bool {
		return class_exists( 'Daymark_Publish_Helpers' ) && class_exists( 'Daymark_Routes' );
	}

	/**
	 * The stored choice for an entry point: '', 'both', 'outpost' or 'daymark'.
	 * Anything else reads as unset.
	 */
	public static function entry_choice( string $point ): string {
		$value = (string) ( self::stored()[ $point ] ?? '' );
		return in_array( $value, self::ENTRY_VALUES, true ) ? $value : '';
	}

	/**
	 * The stored sender for an overlap: '' when unset, else 'outpost',
	 * 'daymark' or 'hold'. A value outside those reads as 'hold', so a
	 * damaged setting sends nothing rather than twice.
	 */
	public static function sender_choice( string $key ): string {
		$value = (string) ( self::stored()[ 'sender_' . $key ] ?? '' );
		if ( '' === $value ) {
			return '';
		}
		return in_array( $value, self::SENDER_VALUES, true ) ? $value : 'hold';
	}

	/**
	 * Networks both apps can post to: each active Daymark helper whose
	 * network matches an enabled Bridgy Publish silo. Keyed by
	 * `<network>_<helper id>`.
	 *
	 * @return array<string, array{network: string, helper: string, label: string, account: string, targets: array<int, string>}>
	 */
	public static function overlaps(): array {
		if ( ! self::daymark_active() || ! class_exists( 'Outpost_Bridgy_Publish_Silo_Registry' ) ) {
			return array();
		}

		$targets = array();
		foreach ( Outpost_Bridgy_Publish_Silo_Registry::all_silos() as $silo ) {
			if ( Outpost_Bridgy_Publish_Settings::is_enabled( $silo->id() ) ) {
				$network               = strtolower( $silo->silo_id() );
				$targets[ $network ][] = $silo->bridgy_url();
				$targets[ $network ][] = $silo->id();
			}
		}

		// Daymark is optional, so its helper list is reached by name.
		$controllable = array( 'Daymark_Publish_Helpers', 'controllable' );
		$helpers      = is_callable( $controllable ) ? call_user_func( $controllable ) : array();

		$out = array();
		foreach ( is_array( $helpers ) ? $helpers : array() as $helper ) {
			if ( ! is_array( $helper ) ) {
				continue;
			}
			$network = strtolower( (string) ( $helper['network'] ?? '' ) );
			if ( '' === $network || empty( $targets[ $network ] ) ) {
				continue;
			}
			$id = (string) ( $helper['id'] ?? '' );

			$out[ sanitize_key( $network . '_' . $id ) ] = array(
				'network' => $network,
				'helper'  => $id,
				'label'   => (string) ( $helper['label'] ?? $id ),
				'account' => (string) ( $helper['account'] ?? '' ),
				'targets' => $targets[ $network ],
			);
		}
		return $out;
	}

	/**
	 * Configurations the released Daymark can't guarantee, for the settings
	 * tab. Each entry is one sentence.
	 *
	 * @return array<int, string>
	 */
	public static function limits(): array {
		if ( ! self::daymark_active() ) {
			return array();
		}

		$limits = array();
		if ( 'outpost' === self::entry_choice( 'install' ) || 'outpost' === self::entry_choice( 'share_target' ) ) {
			$limits[] = __( 'Daymark 0.23.0 has no setting or filter for its own manifest, so Daymark stays installable and keeps its share target.', 'outpost-mobile-publishing' );
		}
		if ( 'daymark' === self::entry_choice( 'install' ) && 'daymark' !== self::entry_choice( 'share_target' ) ) {
			$limits[] = __( 'Outpost stays installable: its share target needs its manifest. Choose Daymark for the share target too to stop offering Outpost as an app.', 'outpost-mobile-publishing' );
		}

		$any_sender = false;
		foreach ( self::overlaps() as $key => $overlap ) {
			$choice = self::sender_choice( $key );
			if ( '' === $choice ) {
				continue;
			}
			$any_sender = true;
			if ( 'daymark' !== $choice && ! in_array( $overlap['helper'], self::HOLDABLE, true ) ) {
				$limits[] = sprintf(
					/* translators: %s: a publishing helper, such as "Bluesky via ATmosphere". */
					__( 'Outpost knows no pre-send control for %s, so it may still post.', 'outpost-mobile-publishing' ),
					$overlap['label']
				);
			}
		}
		if ( $any_sender ) {
			$limits[] = __( 'Sender choices apply to every post published from Outpost. A post written in Daymark keeps the helpers picked for it there, and Daymark 0.23.0 offers no filter on its own syndication targets.', 'outpost-mobile-publishing' );
		}
		return $limits;
	}

	/**
	 * @param mixed $tabs Registered settings tabs.
	 * @return mixed
	 */
	public static function add_tab( $tabs ) {
		if ( ! is_array( $tabs ) || ! self::daymark_active() ) {
			return $tabs;
		}
		$tabs[ self::TAB ] = array(
			'label'      => __( 'Daymark', 'outpost-mobile-publishing' ),
			'callback'   => array( self::class, 'render_tab' ),
			'capability' => 'manage_options',
		);
		return $tabs;
	}

	/**
	 * @param mixed $fields Registered fields for the tab.
	 * @return mixed
	 */
	public static function fields( $fields ) {
		if ( ! is_array( $fields ) || ! self::daymark_active() ) {
			return $fields;
		}

		$entry_options = array(
			''        => __( 'Not chosen (both apps, as today)', 'outpost-mobile-publishing' ),
			'both'    => __( 'Both', 'outpost-mobile-publishing' ),
			'outpost' => __( 'Outpost', 'outpost-mobile-publishing' ),
			'daymark' => __( 'Daymark', 'outpost-mobile-publishing' ),
		);
		$labels        = array(
			'launcher'     => __( 'Admin bar launcher', 'outpost-mobile-publishing' ),
			'install'      => __( 'Installed app', 'outpost-mobile-publishing' ),
			'share_target' => __( 'Share target', 'outpost-mobile-publishing' ),
		);
		foreach ( self::ENTRY_POINTS as $point ) {
			$fields[ $point ] = array(
				'label'   => $labels[ $point ],
				'type'    => 'select',
				'options' => $entry_options,
			);
		}

		foreach ( self::overlaps() as $key => $overlap ) {
			$fields[ 'sender_' . $key ] = array(
				'label'       => sprintf(
					/* translators: %s: a publishing helper, such as "Bluesky via ATmosphere". */
					__( 'Sender for %s', 'outpost-mobile-publishing' ),
					$overlap['label']
				),
				'type'        => 'select',
				'options'     => array(
					''        => __( 'Not chosen (both may post)', 'outpost-mobile-publishing' ),
					'outpost' => __( 'Outpost, through Bridgy Publish', 'outpost-mobile-publishing' ),
					'daymark' => __( 'The helper Daymark manages', 'outpost-mobile-publishing' ),
					'hold'    => __( 'Hold: neither posts automatically', 'outpost-mobile-publishing' ),
				),
				'description' => '' !== $overlap['account']
					? sprintf(
						/* translators: %s: the account the helper posts as. */
						__( 'The helper posts as %s.', 'outpost-mobile-publishing' ),
						$overlap['account']
					)
					: '',
			);
		}
		return $fields;
	}

	public static function render_tab( string $tab_id ): void {
		foreach ( self::limits() as $limit ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $limit ) . '</p></div>';
		}
		Outpost_Settings_Page::render_tab_form(
			$tab_id,
			Outpost_Settings_Registry::get_fields( $tab_id ),
			__( 'Choose which app each entry point opens, and which sender posts when one post would reach a network through both Outpost and a helper Daymark manages.', 'outpost-mobile-publishing' )
		);
	}

	/**
	 * Drop Outpost's share target when the site picks Daymark's.
	 *
	 * @param mixed $manifest Outpost's PWA manifest.
	 * @return mixed
	 */
	public static function filter_manifest( $manifest ) {
		if ( ! is_array( $manifest ) || ! self::daymark_active() ) {
			return $manifest;
		}
		if ( 'daymark' === self::entry_choice( 'share_target' ) ) {
			unset( $manifest['share_target'] );
		}
		return $manifest;
	}

	/**
	 * Stop offering Outpost as an installable app when the site picks
	 * Daymark for both the install and the share target. The manifest URL
	 * still answers, so an installed copy keeps working.
	 *
	 * @param mixed $installable Whether the shell links its manifest.
	 */
	public static function filter_installable( $installable ): bool {
		if ( ! self::daymark_active() ) {
			return (bool) $installable;
		}
		if ( 'daymark' === self::entry_choice( 'install' ) && 'daymark' === self::entry_choice( 'share_target' ) ) {
			return false;
		}
		return (bool) $installable;
	}

	/**
	 * @param mixed $bar Core admin bar.
	 */
	public static function admin_bar( $bar ): void {
		if ( ! $bar instanceof WP_Admin_Bar || ! self::daymark_active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$choice = self::entry_choice( 'launcher' );
		if ( 'outpost' !== $choice && 'both' !== $choice ) {
			return;
		}
		if ( 'outpost' === $choice ) {
			$bar->remove_node( 'daymark-open' );
			$bar->remove_node( 'new-daymark' );
		}
		if ( $bar->get_node( 'site-name' ) ) {
			$bar->add_node(
				array(
					'id'     => 'outpost-open',
					'parent' => 'site-name',
					'title'  => __( 'Open Outpost', 'outpost-mobile-publishing' ),
					'href'   => esc_url( home_url( '/post/' ) ),
				)
			);
		}
		if ( $bar->get_node( 'new-content' ) ) {
			$bar->add_node(
				array(
					'id'     => 'new-outpost',
					'parent' => 'new-content',
					'title'  => __( 'Outpost', 'outpost-mobile-publishing' ),
					'href'   => esc_url( home_url( '/post/' ) ),
				)
			);
		}
	}

	/**
	 * Hide a Bridgy chip whose network the site gave to Daymark or held.
	 *
	 * @param mixed  $offered Whether the chip is offered.
	 * @param string $silo_id Bridgy silo id, such as `mastodon`.
	 */
	public static function filter_silo_offered( $offered, $silo_id = '' ): bool {
		if ( ! $offered || ! self::daymark_active() ) {
			return (bool) $offered;
		}
		foreach ( self::overlaps() as $key => $overlap ) {
			if ( strtolower( (string) $silo_id ) === $overlap['network'] && in_array( self::sender_choice( $key ), array( 'daymark', 'hold' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Apply sender choices to a Micropub request before the Micropub plugin
	 * checks and stores it. A Bridgy target for a network the site gave to
	 * Daymark or held is stripped. On a create, the helper for a network
	 * the site gave to Outpost or held is remembered for the post, whether
	 * or not the request names a Bridgy target: under Hold the composer
	 * isn't offered one, and under Outpost the writer may leave it unticked.
	 *
	 * @param mixed $input Parsed Micropub request.
	 * @return mixed
	 */
	public static function filter_micropub_input( $input ) {
		self::$pending = array();
		if ( ! is_array( $input ) || ! isset( $input['properties'] ) || ! is_array( $input['properties'] ) || ! self::daymark_active() ) {
			return $input;
		}

		$has_targets = isset( $input['properties']['mp-syndicate-to'] );
		$requested   = $has_targets ? array_map( 'strval', (array) $input['properties']['mp-syndicate-to'] ) : array();
		$kept        = $requested;
		$is_create   = ! isset( $input['action'] ) || 'create' === $input['action'];
		foreach ( self::overlaps() as $key => $overlap ) {
			$choice = self::sender_choice( $key );
			if ( '' === $choice ) {
				continue;
			}
			if ( 'outpost' !== $choice ) {
				$kept = array_filter(
					$kept,
					static function ( string $target ) use ( $overlap ): bool {
						return ! self::is_bridgy_target( $target, $overlap );
					}
				);
			}
			if ( $is_create && 'daymark' !== $choice && in_array( $overlap['helper'], self::HOLDABLE, true ) ) {
				self::$pending[] = $overlap['helper'];
			}
		}

		if ( $has_targets ) {
			$input['properties']['mp-syndicate-to'] = array_values( $kept );
		}
		return $input;
	}

	/**
	 * Whether a syndication uid publishes to an overlap's network through
	 * Bridgy: Outpost's own chip id or brid.gy URL, or another target that
	 * names Bridgy and the network, as the composer's Bridgy suggestion
	 * matches them. Syndication Links advertises `micropub-<network>-bridgy`
	 * and `webmention-<network>-bridgy`.
	 *
	 * @param array{network: string, targets: array<int, string>} $overlap Overlap from overlaps().
	 */
	private static function is_bridgy_target( string $target, array $overlap ): bool {
		if ( in_array( $target, $overlap['targets'], true ) ) {
			return true;
		}
		$uid = strtolower( $target );
		return false !== strpos( $uid, 'bridgy' ) && false !== strpos( $uid, $overlap['network'] );
	}

	public static function clear_pending(): void {
		self::$pending = array();
	}

	/**
	 * Record the held helpers on the post the Micropub request creates, then
	 * apply ATmosphere's opt-out as that post goes live. Runs at priority 1,
	 * ahead of Daymark's own handlers (5) and the helpers' publish handlers.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'attachment' === $post->post_type ) {
			return;
		}
		if ( array() !== self::$pending && 'new' === $old_status ) {
			update_post_meta( $post->ID, self::HELD_META, wp_json_encode( array_values( array_unique( self::$pending ) ) ) );
			self::$pending = array();
		}
		if ( 'publish' === $new_status && in_array( 'atmosphere', self::held_helpers( $post->ID ), true ) ) {
			update_post_meta( $post->ID, 'atmosphere_disabled', '1' );
		}
	}

	/**
	 * @param mixed $enabled Share on Mastodon's decision.
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public static function filter_share_on_mastodon( $enabled, $post_id = 0 ) {
		if ( in_array( 'share-on-mastodon', self::held_helpers( (int) $post_id ), true ) ) {
			return false;
		}
		return $enabled;
	}

	/**
	 * @return array<int, string>
	 */
	public static function held_helpers( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		$held = json_decode( (string) get_post_meta( $post_id, self::HELD_META, true ), true );
		return is_array( $held ) ? array_values( array_filter( $held, 'is_string' ) ) : array();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( Outpost_Settings_Registry::option_name_for_tab( self::TAB ), array() );
		return is_array( $stored ) ? $stored : array();
	}
}
