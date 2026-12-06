<?php
/**
 * Outpost's Daymark choices against real Daymark 0.23.0.
 *
 * Entry points: Outpost's manifest, shell and service worker, and the admin
 * bar nodes Daymark and Outpost add. Senders: a post published from Outpost
 * replays the Micropub plugin's (2.5.4) hook order, `before_micropub` in
 * `load_input()`, then the insert, then `after_micropub` and, when targets
 * remain, `micropub_syndication`. Stand-ins for ATmosphere, Share on
 * Mastodon, Autopost for X and a Bridgy webmention sender send through
 * `wp_remote_post()` from the controls each real plugin reads, and a
 * `pre_http_request` recorder answers every request, so none leaves the
 * test process.
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\IntegrationDaymark;

use Outpost_Bridgy_Publish_Adapter;
use Outpost_Bridgy_Publish_Settings;
use Outpost_Daymark_Choices;
use Outpost_PWA_Shell;
use Outpost_Settings_Registry;
use PHPUnit\Framework\TestCase;

final class DaymarkChoicesTest extends TestCase {

	private const OPTION = 'outpost_settings_daymark_choices';

	private const MASTODON = 'mastodon_share-on-mastodon';

	private const BLUESKY = 'bluesky_atmosphere';

	private int $user_id = 0;

	/** @var array<int, string> */
	private array $urls = array();

	/** @var array<int, array{0: string, 1: callable, 2: int, 3: int}> */
	private array $hooks = array();

	protected function setUp(): void {
		parent::setUp();
		$this->user_id = (int) wp_insert_user(
			array(
				'user_login' => 'dmc_' . uniqid(),
				'user_pass'  => wp_generate_password( 24, true ),
				'user_email' => 'dmc_' . uniqid() . '@example.test',
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $this->user_id );
		delete_option( self::OPTION );
		foreach ( array( 'bridgy-mastodon', 'bridgy-bluesky', 'bridgy-flickr' ) as $silo ) {
			Outpost_Bridgy_Publish_Settings::set_enabled( $silo, true );
		}

		$this->hook(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->urls[] = (string) $url;
				return array(
					'headers'  => array(),
					'body'     => '{}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			0,
			3
		);
		// ATmosphere posts unless the post carries its opt-out meta.
		$this->hook(
			'transition_post_status',
			static function ( $new, $old, $post ) {
				if ( self::goes_live( $new, $old, $post ) && '1' !== (string) get_post_meta( $post->ID, 'atmosphere_disabled', true ) ) {
					wp_remote_post( 'https://pds.example.test/xrpc/com.atproto.repo.createRecord' );
				}
			},
			10,
			3
		);
		// Share on Mastodon posts when its filter says so.
		$this->hook(
			'transition_post_status',
			static function ( $new, $old, $post ) {
				if ( self::goes_live( $new, $old, $post ) && apply_filters( 'share_on_mastodon_enabled', true, $post->ID ) ) {
					wp_remote_post( 'https://social.example.test/api/v1/statuses' );
				}
			},
			10,
			3
		);
		// Autopost for X: a helper on a network no Bridgy chip reaches.
		$this->hook(
			'transition_post_status',
			static function ( $new, $old, $post ) {
				if ( self::goes_live( $new, $old, $post ) && apply_filters( 'autoshare_for_twitter_enabled_default', true, $post->post_type, $post->ID ) ) {
					wp_remote_post( 'https://x.example.test/2/tweets' );
				}
			},
			10,
			3
		);
		// A webmention sender: one request per Bridgy target, named by its
		// brid.gy URL, Outpost's chip id or a Syndication Links uid.
		$this->hook(
			'micropub_syndication',
			static function ( $post_id, $targets ) {
				foreach ( (array) $targets as $target ) {
					$url = self::bridgy_url_for( (string) $target );
					if ( '' !== $url ) {
						wp_remote_post( $url );
					}
				}
			},
			10,
			2
		);
	}

	protected function tearDown(): void {
		foreach ( $this->hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		delete_option( self::OPTION );
		delete_option( 'share_on_mastodon_settings' );
		Outpost_Bridgy_Publish_Settings::clear_for_tests();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->user_id );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function hook( string $name, callable $callback, int $priority, int $args ): void {
		add_filter( $name, $callback, $priority, $args );
		$this->hooks[] = array( $name, $callback, $priority, $args );
	}

	/**
	 * @param mixed $new  New status.
	 * @param mixed $old  Old status.
	 * @param mixed $post Post.
	 */
	private static function goes_live( $new, $old, $post ): bool {
		return 'publish' === $new && 'publish' !== $old && $post instanceof \WP_Post && 'post' === $post->post_type;
	}

	/** @param array<string, string> $choices */
	private static function choose( array $choices ): void {
		update_option( self::OPTION, $choices, false );
	}

	private static function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private static function manifest(): array {
		$manifest = json_decode( self::capture( array( Outpost_PWA_Shell::class, 'render_manifest' ) ), true );
		return is_array( $manifest ) ? $manifest : array();
	}

	private static function links_manifest(): bool {
		return false !== strpos( self::capture( array( Outpost_PWA_Shell::class, 'render_shell' ) ), '<link rel="manifest" href="/post/manifest.json">' );
	}

	private static function service_worker(): string {
		return self::capture( array( Outpost_PWA_Shell::class, 'render_service_worker' ) );
	}

	/** @return array<int, string> */
	private static function admin_bar_ids(): array {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new \WP_Admin_Bar();
		$bar->add_node(
			array(
				'id'    => 'site-name',
				'title' => 'Site',
			)
		);
		$bar->add_node(
			array(
				'id'    => 'new-content',
				'title' => 'New',
			)
		);
		do_action( 'admin_bar_menu', $bar );
		$ids = array_values( array_intersect( array_keys( (array) $bar->get_nodes() ), array( 'daymark-open', 'new-daymark', 'outpost-open', 'new-outpost' ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Publish a post from Outpost in the Micropub plugin's hook order.
	 *
	 * @param array<int, string> $targets `mp-syndicate-to` values.
	 */
	private static function publish_from_outpost( array $targets ): int {
		$input = apply_filters(
			'before_micropub',
			array(
				'type'       => array( 'h-entry' ),
				'properties' => array(
					'content'         => array( 'Synthetic post for the Daymark sender check.' ),
					'mp-syndicate-to' => $targets,
				),
			)
		);
		$post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Daymark sender check',
				'post_content' => 'Synthetic post for the Daymark sender check.',
				'post_status'  => 'publish',
			)
		);
		do_action( 'after_micropub', $input, array( 'ID' => $post_id ) );
		$kept = (array) ( $input['properties']['mp-syndicate-to'] ?? array() );
		if ( array() !== $kept ) {
			do_action( 'micropub_syndication', $post_id, $kept );
		}
		return $post_id;
	}

	/**
	 * Publish a Mark the way Daymark stores one: draft, Mark meta, publish.
	 *
	 * @param array<int, string> $helpers Helper ids picked in Daymark.
	 */
	private static function publish_mark( array $helpers ): int {
		$post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Daymark Mark',
				'post_content' => 'Synthetic Mark.',
				'post_status'  => 'draft',
			)
		);
		update_post_meta( $post_id, '_daymark_is_mark', '1' );
		update_post_meta( $post_id, \Daymark_Publish_Helpers::CONTROL_META, wp_json_encode( $helpers ) );
		wp_publish_post( $post_id );
		return $post_id;
	}

	/**
	 * Requests per sender, by the URL each stand-in posts to.
	 *
	 * @return array<string, int>
	 */
	private function sends(): array {
		$routes = array(
			'bridgy-mastodon'   => 'https://brid.gy/publish/mastodon',
			'helper-mastodon'   => 'https://social.example.test/api/v1/statuses',
			'bridgy-bluesky'    => 'https://brid.gy/publish/bluesky',
			'helper-bluesky'    => 'https://pds.example.test/xrpc/com.atproto.repo.createRecord',
			'bridgy-flickr'     => 'https://brid.gy/publish/flickr',
			'helper-x'          => 'https://x.example.test/2/tweets',
		);
		$counts = array();
		foreach ( $routes as $name => $url ) {
			$counts[ $name ] = count( array_keys( $this->urls, $url, true ) );
		}
		return $counts;
	}

	/**
	 * The brid.gy URL a syndication uid publishes to, or ''. Outpost's chips
	 * are `bridgy-<silo>`; Syndication Links (6967bce) advertises
	 * `micropub-<silo>-bridgy` and `webmention-<silo>-bridgy`.
	 */
	private static function bridgy_url_for( string $target ): string {
		if ( 0 === strpos( $target, 'https://brid.gy/publish/' ) ) {
			return $target;
		}
		if ( 1 === preg_match( '/^(?:bridgy-([a-z]+)|(?:micropub|webmention)-([a-z]+)-bridgy)$/', $target, $m ) ) {
			return 'https://brid.gy/publish/' . ( '' !== $m[1] ? $m[1] : $m[2] );
		}
		return '';
	}

	/**
	 * Targets a client that ignores the offered list could name: the brid.gy
	 * URLs of every enabled silo, hidden or not.
	 *
	 * @return array<int, string>
	 */
	private static function every_target(): array {
		return array( 'https://brid.gy/publish/mastodon', 'https://brid.gy/publish/bluesky', 'https://brid.gy/publish/flickr' );
	}

	/**
	 * What the composer can send: the chips offered under the current
	 * choices. The Micropub plugin answers 400 to a uid it didn't advertise.
	 *
	 * @return array<int, string>
	 */
	private static function chip_ids(): array {
		return array_column( ( new Outpost_Bridgy_Publish_Adapter() )->platform_chips(), 'id' );
	}

	public function test_daymark_is_the_released_version_with_both_helpers_overlapping(): void {
		$this->assertSame( '0.23.0', DAYMARK_VERSION );
		$overlaps = Outpost_Daymark_Choices::overlaps();
		$this->assertSame( array( self::BLUESKY, self::MASTODON ), array_keys( $overlaps ), 'ATmosphere and Share on Mastodon overlap; Autopost for X has no Bridgy chip.' );
		$this->assertSame( '@writer.example.test', $overlaps[ self::BLUESKY ]['account'], 'The account comes from Daymark\'s helper list.' );
	}

	public function test_both_senders_post_when_nothing_is_chosen(): void {
		self::publish_from_outpost( self::chip_ids() );

		$this->assertSame(
			array(
				'bridgy-mastodon' => 1,
				'helper-mastodon' => 1,
				'bridgy-bluesky'  => 1,
				'helper-bluesky'  => 1,
				'bridgy-flickr'   => 1,
				'helper-x'        => 1,
			),
			$this->sends(),
			'Control: with no choice, each overlapping network gets two posts.'
		);
	}

	public function test_each_network_gets_one_post_from_the_sender_chosen_for_it(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'outpost',
				'sender_' . self::BLUESKY  => 'daymark',
			)
		);
		self::publish_from_outpost( self::chip_ids() );

		$this->assertSame(
			array(
				'bridgy-mastodon' => 1,
				'helper-mastodon' => 0,
				'bridgy-bluesky'  => 0,
				'helper-bluesky'  => 1,
				'bridgy-flickr'   => 1,
				'helper-x'        => 1,
			),
			$this->sends()
		);
	}

	public function test_the_inverse_assignment_swaps_the_senders(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'daymark',
				'sender_' . self::BLUESKY  => 'outpost',
			)
		);
		$post_id = self::publish_from_outpost( self::chip_ids() );

		$this->assertSame(
			array(
				'bridgy-mastodon' => 0,
				'helper-mastodon' => 1,
				'bridgy-bluesky'  => 1,
				'helper-bluesky'  => 0,
				'bridgy-flickr'   => 1,
				'helper-x'        => 1,
			),
			$this->sends()
		);
		$this->assertSame( '1', get_post_meta( $post_id, 'atmosphere_disabled', true ), 'ATmosphere is held through its own opt-out meta.' );
	}

	public function test_hold_sends_nothing_to_either_network_and_leaves_other_senders(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'hold',
				'sender_' . self::BLUESKY  => 'hold',
			)
		);
		$this->assertSame( array( 'bridgy-flickr' ), self::chip_ids(), 'Hold hides both Bridgy chips.' );

		foreach ( array(
			'the chips the composer offers' => self::chip_ids(),
			'hidden brid.gy targets'        => self::every_target(),
		) as $shape => $targets ) {
			$this->urls = array();
			self::publish_from_outpost( $targets );

			$this->assertSame(
				array(
					'bridgy-mastodon' => 0,
					'helper-mastodon' => 0,
					'bridgy-bluesky'  => 0,
					'helper-bluesky'  => 0,
					'bridgy-flickr'   => 1,
					'helper-x'        => 1,
				),
				$this->sends(),
				"Hold, request naming {$shape}."
			);
		}
	}

	public function test_outpost_as_sender_keeps_the_helper_off_when_the_bridgy_chip_is_unticked(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'outpost',
				'sender_' . self::BLUESKY  => 'outpost',
			)
		);
		$this->assertSame( array( 'bridgy-mastodon', 'bridgy-bluesky', 'bridgy-flickr' ), self::chip_ids(), 'Outpost as sender keeps every chip on offer.' );
		$post_id = self::publish_from_outpost( array( 'bridgy-flickr' ) );

		$this->assertSame(
			array(
				'bridgy-mastodon' => 0,
				'helper-mastodon' => 0,
				'bridgy-bluesky'  => 0,
				'helper-bluesky'  => 0,
				'bridgy-flickr'   => 1,
				'helper-x'        => 1,
			),
			$this->sends(),
			'Outpost is the one sender for both networks; the writer chose not to send there.'
		);
		$this->assertSame( array( 'atmosphere', 'share-on-mastodon' ), Outpost_Daymark_Choices::held_helpers( $post_id ) );
	}

	public function test_an_unknown_stored_sender_holds(): void {
		self::choose( array( 'sender_' . self::MASTODON => 'both' ) );
		self::publish_from_outpost( array( 'https://brid.gy/publish/mastodon' ) );

		$sends = $this->sends();
		$this->assertSame( 0, $sends['bridgy-mastodon'] + $sends['helper-mastodon'], 'A damaged choice sends nothing rather than twice.' );
	}

	public function test_hold_holds_the_helper_on_a_post_that_names_no_bridgy_target(): void {
		self::choose( array( 'sender_' . self::MASTODON => 'hold' ) );
		self::publish_from_outpost( self::chip_ids() );

		$sends = $this->sends();
		$this->assertSame( 0, $sends['helper-mastodon'] + $sends['bridgy-mastodon'], 'Hold for Mastodon sends nothing there.' );
		$this->assertSame( 1, $sends['helper-bluesky'], 'Bluesky is unchosen, so ATmosphere keeps its own decision.' );
		$this->assertSame( 1, $sends['bridgy-bluesky'] );
		$this->assertSame( 1, $sends['bridgy-flickr'] );

		// A create with no mp-syndicate-to property at all.
		$this->urls = array();
		$input      = apply_filters(
			'before_micropub',
			array(
				'type'       => array( 'h-entry' ),
				'properties' => array( 'content' => array( 'Synthetic post with no targets.' ) ),
			)
		);
		$post_id    = (int) wp_insert_post(
			array(
				'post_title'   => 'No targets',
				'post_content' => 'Synthetic post with no targets.',
				'post_status'  => 'publish',
			)
		);
		do_action( 'after_micropub', $input, array( 'ID' => $post_id ) );
		$this->assertSame( 0, $this->sends()['helper-mastodon'] );
		$this->assertArrayNotHasKey( 'mp-syndicate-to', $input['properties'], 'A request without targets gains none.' );
	}

	public function test_a_syndication_links_bridgy_target_counts_as_the_same_network(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'daymark',
				'sender_' . self::BLUESKY  => 'hold',
			)
		);
		$targets = array_merge( self::chip_ids(), array( 'micropub-mastodon-bridgy', 'webmention-bluesky-bridgy' ) );
		$input   = apply_filters(
			'before_micropub',
			array(
				'type'       => array( 'h-entry' ),
				'properties' => array( 'mp-syndicate-to' => $targets ),
			)
		);
		$this->assertSame( array( 'bridgy-flickr' ), $input['properties']['mp-syndicate-to'], 'Both Syndication Links Bridgy targets are stripped.' );
		do_action( 'after_micropub', $input, array( 'ID' => 0 ) );

		self::publish_from_outpost( $targets );
		$this->assertSame(
			array(
				'bridgy-mastodon' => 0,
				'helper-mastodon' => 1,
				'bridgy-bluesky'  => 0,
				'helper-bluesky'  => 0,
				'bridgy-flickr'   => 1,
				'helper-x'        => 1,
			),
			$this->sends()
		);

		// Outpost as sender keeps a Syndication Links Bridgy target: it is Bridgy.
		$this->urls = array();
		self::choose( array( 'sender_' . self::MASTODON => 'outpost' ) );
		self::publish_from_outpost( array( 'micropub-mastodon-bridgy' ) );
		$sends = $this->sends();
		$this->assertSame( 1, $sends['bridgy-mastodon'] );
		$this->assertSame( 0, $sends['helper-mastodon'] );
	}

	public function test_a_mark_keeps_the_helpers_picked_for_it_in_daymark(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'hold',
				'sender_' . self::BLUESKY  => 'hold',
			)
		);
		self::publish_mark( array( 'atmosphere', 'share-on-mastodon' ) );
		$sends = $this->sends();
		$this->assertSame( 1, $sends['helper-mastodon'] );
		$this->assertSame( 1, $sends['helper-bluesky'] );

		$this->urls = array();
		self::publish_mark( array() );
		$sends = $this->sends();
		$this->assertSame( 0, $sends['helper-mastodon'] + $sends['helper-bluesky'], 'Daymark\'s own selection still governs a Mark.' );
	}

	public function test_a_scheduled_post_is_held_when_it_goes_live(): void {
		self::choose(
			array(
				'sender_' . self::MASTODON => 'hold',
				'sender_' . self::BLUESKY  => 'hold',
			)
		);
		$input   = apply_filters(
			'before_micropub',
			array(
				'type'       => array( 'h-entry' ),
				'properties' => array( 'mp-syndicate-to' => self::chip_ids() ),
			)
		);
		$post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Scheduled sender check',
				'post_content' => 'Synthetic scheduled post.',
				'post_status'  => 'future',
				'post_date'    => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		do_action( 'after_micropub', $input, array( 'ID' => $post_id ) );
		$this->assertSame( array( 'bridgy-flickr' ), $input['properties']['mp-syndicate-to'] );

		wp_publish_post( $post_id );
		$sends = $this->sends();
		$this->assertSame( 0, $sends['helper-mastodon'] + $sends['helper-bluesky'], 'The hold recorded at insert applies when the post goes live a day later.' );
		$this->assertSame( 1, $sends['helper-x'] );
	}

	public function test_a_hold_from_one_request_does_not_reach_the_next_post(): void {
		self::choose( array( 'sender_' . self::MASTODON => 'hold' ) );
		// An update request: Micropub runs before_micropub and after_micropub but inserts nothing.
		$input = apply_filters(
			'before_micropub',
			array(
				'action'     => 'update',
				'properties' => array( 'mp-syndicate-to' => array( 'https://brid.gy/publish/mastodon' ) ),
			)
		);
		do_action( 'after_micropub', $input, array( 'ID' => 0 ) );

		$post_id = (int) wp_insert_post(
			array(
				'post_title'   => 'Block editor post',
				'post_content' => 'Synthetic post from another editor.',
				'post_status'  => 'publish',
			)
		);
		$this->assertSame( array(), Outpost_Daymark_Choices::held_helpers( $post_id ) );
		$this->assertSame( 1, $this->sends()['helper-mastodon'] );
	}

	public function test_the_settings_tab_renders_its_choices_and_limits(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		self::choose( array( 'share_target' => 'outpost' ) );
		$html = self::capture(
			static function () {
				Outpost_Daymark_Choices::render_tab( Outpost_Daymark_Choices::TAB );
			}
		);

		foreach ( array( 'launcher', 'install', 'share_target', 'sender_' . self::BLUESKY, 'sender_' . self::MASTODON ) as $field ) {
			$this->assertSame( 1, substr_count( $html, '<select id="outpost-settings-' . $field . '" name="outpost_settings[' . $field . ']">' ), "One select for {$field}." );
		}
		$this->assertStringContainsString( 'value="outpost" selected', $html );
		$this->assertStringContainsString( 'Daymark 0.23.0 has no setting or filter for its own manifest', $html );
		$this->assertStringContainsString( 'outpost_save_settings_daymark_choices', $html );
	}

	public function test_a_chip_given_to_daymark_or_held_is_not_offered(): void {
		$this->assertContains( 'bridgy-mastodon', self::chip_ids() );
		self::choose(
			array(
				'sender_' . self::MASTODON => 'daymark',
				'sender_' . self::BLUESKY  => 'outpost',
			)
		);
		$this->assertNotContains( 'bridgy-mastodon', self::chip_ids() );
		$this->assertContains( 'bridgy-bluesky', self::chip_ids() );
		self::choose( array( 'sender_' . self::BLUESKY => 'hold' ) );
		$this->assertNotContains( 'bridgy-bluesky', self::chip_ids() );
		$this->assertContains( 'bridgy-flickr', self::chip_ids() );
	}

	public function test_choices_are_edited_from_outpost_without_any_credential(): void {
		update_option(
			'share_on_mastodon_settings',
			array(
				'mastodon_host'         => 'https://social.example.test',
				'mastodon_username'     => 'writer',
				'mastodon_access_token' => 'synthetic-token-not-for-outpost',
			)
		);
		$this->assertArrayHasKey( Outpost_Daymark_Choices::TAB, Outpost_Settings_Registry::get_tabs() );
		$fields = Outpost_Settings_Registry::get_fields( Outpost_Daymark_Choices::TAB );

		$this->assertSame(
			array( 'launcher', 'install', 'share_target', 'sender_' . self::BLUESKY, 'sender_' . self::MASTODON ),
			array_keys( $fields )
		);
		$this->assertSame( array( 'select' ), array_values( array_unique( array_column( $fields, 'type' ) ) ), 'Every field is a choice, none a secret.' );
		$this->assertSame( 'The helper posts as @writer@social.example.test.', $fields[ 'sender_' . self::MASTODON ]['description'] );
		$this->assertStringNotContainsString( 'synthetic-token', (string) wp_json_encode( $fields ) );

		self::choose( array( 'sender_' . self::MASTODON => 'outpost' ) );
		self::publish_from_outpost( self::chip_ids() );
		$this->assertSame( array( 'sender_' . self::MASTODON => 'outpost' ), get_option( self::OPTION ), 'Publishing stores nothing in the choices.' );
	}

	public function test_share_target_choice_moves_only_the_share_target(): void {
		$baseline = self::manifest();
		$worker   = self::service_worker();
		$this->assertArrayHasKey( 'share_target', $baseline );

		self::choose( array( 'share_target' => 'daymark' ) );
		$manifest = self::manifest();

		$this->assertArrayNotHasKey( 'share_target', $manifest );
		unset( $baseline['share_target'] );
		$this->assertSame( $baseline, $manifest, 'Every other manifest field, scope and start URL included, is unchanged.' );
		$this->assertSame( $worker, self::service_worker(), 'The service worker is unchanged.' );
		$this->assertTrue( self::links_manifest(), 'Outpost stays installable.' );
		$this->assertArrayHasKey( 'share_target', \Daymark_Routes::build_manifest(), 'Daymark keeps its share target.' );
	}

	public function test_install_choice_keeps_the_manifest_link_while_outpost_owns_the_share_target(): void {
		self::choose( array( 'install' => 'daymark' ) );

		$this->assertTrue( self::links_manifest() );
		$this->assertArrayHasKey( 'share_target', self::manifest() );
		$this->assertContains(
			'Outpost stays installable: its share target needs its manifest. Choose Daymark for the share target too to stop offering Outpost as an app.',
			Outpost_Daymark_Choices::limits()
		);
	}

	public function test_daymark_for_install_and_share_target_unlinks_the_manifest_but_keeps_its_url(): void {
		$worker = self::service_worker();
		self::choose(
			array(
				'install'      => 'daymark',
				'share_target' => 'daymark',
			)
		);

		$this->assertFalse( self::links_manifest() );
		$this->assertSame( '/post/', self::manifest()['scope'] ?? null, 'An installed copy still reads its manifest.' );
		$this->assertSame( $worker, self::service_worker() );
	}

	public function test_choosing_outpost_reports_what_daymark_cannot_turn_off(): void {
		self::choose( array( 'share_target' => 'outpost' ) );

		$this->assertContains(
			'Daymark 0.23.0 has no setting or filter for its own manifest, so Daymark stays installable and keeps its share target.',
			Outpost_Daymark_Choices::limits()
		);
		$this->assertArrayHasKey( 'share_target', self::manifest() );
	}

	public function test_launcher_choices(): void {
		$this->assertSame( array( 'daymark-open', 'new-daymark' ), self::admin_bar_ids() );

		self::choose( array( 'launcher' => 'outpost' ) );
		$this->assertSame( array( 'new-outpost', 'outpost-open' ), self::admin_bar_ids() );

		self::choose( array( 'launcher' => 'both' ) );
		$this->assertSame( array( 'daymark-open', 'new-daymark', 'new-outpost', 'outpost-open' ), self::admin_bar_ids() );

		self::choose( array( 'launcher' => 'daymark' ) );
		$this->assertSame( array( 'daymark-open', 'new-daymark' ), self::admin_bar_ids() );
	}

	public function test_the_two_apps_scopes_do_not_overlap(): void {
		$outpost = (string) ( self::manifest()['scope'] ?? '' );
		$daymark = (string) \Daymark_Routes::build_manifest()['scope'];

		$this->assertSame( '/post/', $outpost );
		$this->assertNotSame( '', $daymark );
		$this->assertStringStartsNotWith( $outpost, trailingslashit( $daymark ) );
		$this->assertStringStartsNotWith( trailingslashit( $daymark ), $outpost );
	}

	public function test_clearing_every_choice_restores_todays_entry_points(): void {
		$manifest = self::manifest();
		$worker   = self::service_worker();
		$bar      = self::admin_bar_ids();
		$chips    = self::chip_ids();

		self::choose(
			array(
				'launcher'                 => 'outpost',
				'install'                  => 'daymark',
				'share_target'             => 'daymark',
				'sender_' . self::MASTODON => 'hold',
			)
		);
		$this->assertNotSame( $manifest, self::manifest() );
		delete_option( self::OPTION );

		$this->assertSame( $manifest, self::manifest() );
		$this->assertSame( $worker, self::service_worker() );
		$this->assertTrue( self::links_manifest() );
		$this->assertSame( $bar, self::admin_bar_ids() );
		$this->assertSame( $chips, self::chip_ids() );
	}
}
