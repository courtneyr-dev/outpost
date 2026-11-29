<?php
/**
 * Pins the ability surface Outpost registers: exact schemas, the role
 * matrix on the PHP and REST channels, and that no stored secret reaches
 * any ability output.
 *
 * - Schema: tests/fixtures/ability-surface.json holds each ability's
 *   input_schema, output_schema, readonly annotation, show_in_rest and
 *   meta.mcp.public. Any added or removed ability, or any byte change in
 *   the wp_json_encode() output, fails. GET /wp-abilities/v1/abilities/{name}
 *   must return the same schemas and metadata.
 * - Role matrix: MATRIX below is the expected result per role. The two
 *   write abilities are switched off by default (`outpost_ability_*`
 *   options, `default => false`), so every role is refused with
 *   `outpost_ability_disabled`; the matrix covers them switched off and
 *   switched on. Writes never run: REST executes a write only for a role
 *   PHP refuses, and for a role PHP allows, the REST run route's permission
 *   callback is called on its own.
 * - Secrets: random canaries go through Outpost's own storage (the
 *   encrypted credentials store, the encrypted settings tabs, the
 *   encryption key option) plus the legacy plaintext user meta, an
 *   Application Password and a session token. No canary may appear in a
 *   schema, description, meta, PHP result or REST response. Canary values
 *   are never printed; failures name the label only.
 *
 * Needs the Abilities API (WordPress 6.9 or later).
 *
 * @package Outpost
 */

declare(strict_types=1);

namespace Outpost\Tests\Integration;

use Outpost_Abilities;
use Outpost_Credentials_Store;
use Outpost_Settings_Handler;
use Outpost_Settings_Registry;
use PHPUnit\Framework\TestCase;
use WP_Application_Passwords;
use WP_Error;
use WP_REST_Abilities_V1_Run_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_Session_Tokens;

final class AbilitySurfaceTest extends TestCase {

	private const SNAPSHOT = __DIR__ . '/../fixtures/ability-surface.json';

	private const ROLES = array( 'anonymous', 'subscriber', 'author', 'editor', 'administrator' );

	/**
	 * Expected result per role, for a published and a private post owned by
	 * the author. Each cell is [PHP check_permissions, REST outcome]. REST is
	 * the HTTP status of /run for a read; for a write the PHP-allowed roles
	 * are `not_run:allowed-write` (permission callback checked, nothing
	 * executed) and the PHP-refused roles get 401/403 from a real POST.
	 * A key with " switch=on|off" sets that write ability's option first.
	 */
	private const MATRIX = array(
		'outpost/get-syndicate-targets'          => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'allow', 200 ),
			'editor'        => array( 'allow', 200 ),
			'administrator' => array( 'allow', 200 ),
		),
		'outpost/get-share-status'               => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'allow', 200 ),
			'editor'        => array( 'allow', 200 ),
			'administrator' => array( 'allow', 200 ),
		),
		'outpost/get-composer-config'            => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'allow', 200 ),
			'editor'        => array( 'allow', 200 ),
			'administrator' => array( 'allow', 200 ),
		),
		'outpost/manual-share switch=off'        => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'deny', 403 ),
			'editor'        => array( 'deny', 403 ),
			'administrator' => array( 'deny', 403 ),
		),
		'outpost/manual-share switch=on'         => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'allow', 'not_run:allowed-write' ),
			'editor'        => array( 'allow', 'not_run:allowed-write' ),
			'administrator' => array( 'allow', 'not_run:allowed-write' ),
		),
		'outpost/capture-syndication switch=off' => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'deny', 403 ),
			'editor'        => array( 'deny', 403 ),
			'administrator' => array( 'deny', 403 ),
		),
		'outpost/capture-syndication switch=on'  => array(
			'anonymous'     => array( 'deny', 401 ),
			'subscriber'    => array( 'deny', 403 ),
			'author'        => array( 'allow', 'not_run:allowed-write' ),
			'editor'        => array( 'allow', 'not_run:allowed-write' ),
			'administrator' => array( 'allow', 'not_run:allowed-write' ),
		),
	);

	/** Option that switches each write ability on. */
	private const SWITCHES = array(
		'outpost/manual-share'        => Outpost_Abilities::OPTION_MANUAL_SHARE,
		'outpost/capture-syndication' => Outpost_Abilities::OPTION_CAPTURE_SYNDICATION,
	);

	/** Providers whose credentials live in user meta (the default scope). */
	private const USER_SCOPE_PROVIDERS = array( 'notion', 'oura', 'polar', 'telegraph' );

	/** Providers switched to site scope (wp_options) for this test. */
	private const SITE_SCOPE_PROVIDERS = array( 'ravelry', 'ridewithgps', 'whoop' );

	/** Credential fields seeded for every provider. */
	private const CREDENTIAL_FIELDS = array( 'access_token', 'refresh_token', 'client_secret', 'api_secret', 'api_token' );

	/** @var array<string, int> Role => user id (anonymous is 0). */
	private static array $users = array();

	/** @var array<string, int> Post status => post id. */
	private static array $posts = array();

	/** @var array<string, string> Canary label => value. Never printed. */
	private array $canaries = array();

	/** @var array<string, mixed> Option name => value before the test (null when absent). */
	private array $saved_options = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'wp_insert_user' ) || ! class_exists( 'Outpost_Abilities' ) ) {
			$this->markTestSkipped( 'Skipped under unit bootstrap.' );
		}
		if ( ! function_exists( 'wp_register_ability' ) || ! class_exists( 'WP_REST_Abilities_V1_Run_Controller' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later; this install has none.' );
		}

		$this->save_options(
			array_merge(
				array_values( self::SWITCHES ),
				array( 'outpost_encryption_key' ),
				array_map( array( Outpost_Settings_Registry::class, 'option_name_for_tab' ), array_keys( Outpost_Settings_Registry::get_tabs() ) ),
				array_map( static fn( string $p ): string => 'outpost_creds_' . $p, self::SITE_SCOPE_PROVIDERS )
			)
		);
		foreach ( self::SITE_SCOPE_PROVIDERS as $provider ) {
			add_filter( 'outpost_credentials_storage_scope_' . $provider, array( self::class, 'site_scope' ) );
		}

		wp_set_current_user( 0 );
		if ( array() === self::$users ) {
			self::create_fixtures();
		}
	}

	/**
	 * One user per role and a published and a private post owned by the
	 * author, shared by every test in the class (users are slow to hash).
	 */
	private static function create_fixtures(): void {
		self::$users = array( 'anonymous' => 0 );
		foreach ( array_slice( self::ROLES, 1 ) as $role ) {
			self::$users[ $role ] = (int) wp_insert_user(
				array(
					'user_login' => 'p45_' . $role . '_' . wp_generate_password( 6, false ),
					'user_pass'  => wp_generate_password( 24 ),
					'user_email' => 'p45-' . $role . '-' . wp_generate_password( 6, false ) . '@example.org',
					'role'       => $role,
				)
			);
		}
		foreach ( array( 'publish', 'private' ) as $status ) {
			self::$posts[ $status ] = (int) wp_insert_post(
				array(
					'post_title'  => 'Ability surface ' . $status,
					'post_status' => $status,
					'post_author' => self::$users['author'],
				)
			);
		}
	}

	public static function tearDownAfterClass(): void {
		if ( array() !== self::$users ) {
			foreach ( self::$posts as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( self::$users as $user_id ) {
				if ( $user_id > 0 ) {
					wp_delete_user( $user_id );
				}
			}
			self::$users = array();
			self::$posts = array();
		}
		parent::tearDownAfterClass();
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		foreach ( self::SITE_SCOPE_PROVIDERS as $provider ) {
			remove_filter( 'outpost_credentials_storage_scope_' . $provider, array( self::class, 'site_scope' ) );
		}
		foreach ( $this->saved_options as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value, false );
			}
		}
		if ( array() !== $this->canaries ) {
			// The canary test seeded user meta, credentials, an Application
			// Password and a session token on the shared users.
			foreach ( array_slice( self::ROLES, 1 ) as $role ) {
				$user_id = self::$users[ $role ];
				foreach ( self::USER_SCOPE_PROVIDERS as $provider ) {
					Outpost_Credentials_Store::delete( $provider, $user_id );
				}
				delete_user_meta( $user_id, 'outpost_telegraph_access_token_user_' . $user_id );
				delete_user_meta( $user_id, 'outpost_ios_shortcut_token' );
				WP_Application_Passwords::delete_all_application_passwords( $user_id );
				WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			}
		}
		$this->canaries = array();
		parent::tearDown();
	}

	public static function site_scope(): string {
		return 'site';
	}

	public function test_registered_abilities_match_the_snapshot(): void {
		$actual   = $this->surface();
		$expected = json_decode( (string) file_get_contents( self::SNAPSHOT ), true );
		$this->assertIsArray( $expected, 'The snapshot must be valid JSON.' );

		$this->assertSame( array_keys( $expected ), array_keys( $actual ), 'Outpost must register exactly the abilities in the snapshot.' );
		foreach ( $actual as $name => $entry ) {
			$this->assertSame(
				wp_json_encode( $expected[ $name ] ),
				wp_json_encode( $entry ),
				"{$name} changed. If intended, update tests/fixtures/ability-surface.json to:\n" . wp_json_encode( $entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			);
		}
		$this->assertSame(
			(string) file_get_contents( self::SNAPSHOT ),
			wp_json_encode( $actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n",
			'The snapshot file must match the registered surface byte for byte.'
		);
	}

	public function test_rest_returns_the_same_schemas_and_metadata(): void {
		wp_set_current_user( self::$users['administrator'] );
		foreach ( $this->surface() as $name => $entry ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) );
			$this->assertSame( 200, $response->get_status(), "GET {$name}" );
			$data = $this->rest_data( $response );

			$this->assertSame( wp_json_encode( $entry['input_schema'] ), wp_json_encode( $this->as_array( $data['input_schema'] ) ), "{$name} input_schema over REST" );
			$this->assertSame( wp_json_encode( $entry['output_schema'] ), wp_json_encode( $this->as_array( $data['output_schema'] ) ), "{$name} output_schema over REST" );
			$this->assertSame( $entry['readonly'], $data['meta']['annotations']['readonly'], "{$name} readonly over REST" );
			$this->assertSame( $entry['show_in_rest'], $data['meta']['show_in_rest'], "{$name} show_in_rest over REST" );
			$this->assertSame( $entry['mcp_public'], $data['meta']['mcp']['public'], "{$name} mcp.public over REST" );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function matrix_cells(): array {
		$cells = array();
		foreach ( array_keys( self::MATRIX ) as $row ) {
			foreach ( self::ROLES as $role ) {
				foreach ( array( 'publish', 'private' ) as $status ) {
					$cells[ "{$row} / {$role} / {$status}" ] = array( $row, $role, $status );
				}
			}
		}
		return $cells;
	}

	/**
	 * @dataProvider matrix_cells
	 */
	public function test_php_permission_matrix( string $row, string $role, string $status ): void {
		$name    = $this->apply_row( $row );
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "{$name} must be registered." );
		wp_set_current_user( self::$users[ $role ] );

		$input = $this->prepare( $ability, $this->php_input( $name, self::$posts[ $status ] ) );
		$this->assertNotInstanceOf( WP_Error::class, $input, "{$row}: the matrix input must be schema-valid." );
		$result = $ability->check_permissions( $input );

		$this->assertSame( self::MATRIX[ $row ][ $role ][0], true === $result ? 'allow' : 'deny', "{$row} PHP for {$role} on a {$status} post" );
		if ( str_ends_with( $row, 'switch=off' ) ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'outpost_ability_disabled', $result->get_error_code() );
		}
	}

	/**
	 * @dataProvider matrix_cells
	 */
	public function test_rest_permission_matrix( string $row, string $role, string $status ): void {
		$name     = $this->apply_row( $row );
		$expected = self::MATRIX[ $row ][ $role ][1];
		$post_id  = self::$posts[ $status ];
		wp_set_current_user( self::$users[ $role ] );
		$meta_before = get_post_meta( $post_id );

		if ( 'not_run:allowed-write' === $expected ) {
			$controller = new WP_REST_Abilities_V1_Run_Controller();
			$this->assertTrue( $controller->check_ability_permissions( $this->run_request( $name, $post_id ) ), "{$row} REST permission for {$role} on a {$status} post" );
		} else {
			$response = rest_do_request( $this->run_request( $name, $post_id ) );
			$this->assertSame( $expected, $response->get_status(), "{$row} REST for {$role} on a {$status} post" );
		}

		$this->assertSame( $meta_before, get_post_meta( $post_id ), "{$row} must not change the post." );
	}

	public function test_no_secret_reaches_any_ability_output(): void {
		$this->seed_canaries();
		update_option( Outpost_Abilities::OPTION_MANUAL_SHARE, true );
		update_option( Outpost_Abilities::OPTION_CAPTURE_SYNDICATION, true );

		$haystacks = array();
		foreach ( $this->outpost_abilities() as $name => $ability ) {
			$haystacks[ "{$name} definition" ] = (string) wp_json_encode(
				array(
					$ability->get_label(),
					$ability->get_description(),
					$ability->get_category(),
					$ability->get_input_schema(),
					$ability->get_output_schema(),
					$ability->get_meta(),
				)
			);
		}

		foreach ( self::ROLES as $role ) {
			wp_set_current_user( self::$users[ $role ] );
			$haystacks[ "REST list as {$role}" ] = $this->rest_blob( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) );
			foreach ( $this->outpost_abilities() as $name => $ability ) {
				$haystacks[ "REST get {$name} as {$role}" ] = $this->rest_blob( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) );
				$readonly                                   = ! empty( $ability->get_meta_item( 'annotations' )['readonly'] );
				$input                                      = $this->php_input( $name, self::$posts['publish'] );
				if ( $readonly ) {
					$haystacks[ "PHP execute {$name} as {$role}" ] = $this->blob( $ability->execute( $input ) );
					$haystacks[ "REST run {$name} as {$role}" ]    = $this->rest_blob( $this->run_request( $name, self::$posts['publish'] ) );
				} elseif ( true !== $ability->check_permissions( $this->prepare( $ability, $input ) ) ) {
					// Refused writes only: an allowed write never runs.
					$haystacks[ "PHP execute {$name} as {$role}" ] = $this->blob( $ability->execute( $input ) );
					$haystacks[ "REST run {$name} as {$role}" ]    = $this->rest_blob( $this->run_request( $name, self::$posts['publish'] ) );
				}
			}
		}

		$this->assertGreaterThanOrEqual( 30, count( $this->canaries ), 'Every secret store must hold a canary.' );
		$leaks = array();
		foreach ( $this->canaries as $label => $value ) {
			foreach ( $haystacks as $where => $haystack ) {
				if ( str_contains( $haystack, $value ) ) {
					$leaks[] = "{$label} in {$where}";
				}
			}
		}
		$this->assertSame( array(), $leaks, 'No seeded secret may appear in an ability output.' );
	}

	/**
	 * The surface the snapshot pins, keyed by ability name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function surface(): array {
		$surface = array();
		foreach ( $this->outpost_abilities() as $name => $ability ) {
			$meta             = $ability->get_meta();
			$surface[ $name ] = array(
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
				'readonly'      => $meta['annotations']['readonly'] ?? null,
				'show_in_rest'  => $meta['show_in_rest'] ?? null,
				'mcp_public'    => $meta['mcp']['public'] ?? null,
			);
		}
		return $surface;
	}

	/**
	 * @return array<string, \WP_Ability>
	 */
	private function outpost_abilities(): array {
		$abilities = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), 'outpost/' ) ) {
				$abilities[ $ability->get_name() ] = $ability;
			}
		}
		ksort( $abilities );
		return $abilities;
	}

	/**
	 * Set the write switch a matrix case names and return the ability name.
	 */
	private function apply_row( string $row ): string {
		$parts = explode( ' switch=', $row );
		if ( isset( $parts[1] ) ) {
			update_option( self::SWITCHES[ $parts[0] ], 'on' === $parts[1] );
		}
		return $parts[0];
	}

	/**
	 * A schema-valid input with PHP types.
	 *
	 * @return array<string, mixed>
	 */
	private function php_input( string $name, int $post_id ): array {
		switch ( $name ) {
			case 'outpost/get-share-status':
				return array( 'post_id' => $post_id );
			case 'outpost/manual-share':
				return array(
					'post_id'     => $post_id,
					'platform_id' => 'mastodon',
					'device'      => 'desktop',
					'dry_run'     => true,
				);
			case 'outpost/capture-syndication':
				return array(
					'post_id'      => $post_id,
					'audit_log_id' => 'ability-surface-audit',
					'silo_url'     => 'https://mastodon.social/@outpost/1',
					'dry_run'      => true,
				);
			default:
				return array();
		}
	}

	/**
	 * Normalize, validate and sanitize input the way core does before it
	 * checks permissions (prepare_input() on 7.2+, normalize_input() before).
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return mixed
	 */
	private function prepare( \WP_Ability $ability, array $input ) {
		if ( method_exists( $ability, 'prepare_input' ) ) {
			return $ability->prepare_input( $input );
		}
		$input = $ability->normalize_input( $input );
		$valid = $ability->validate_input( $input );
		return is_wp_error( $valid ) ? $valid : $input;
	}

	/**
	 * A run request shaped the way an HTTP client sends it: reads as GET
	 * with string query values, writes as a JSON POST.
	 */
	private function run_request( string $name, int $post_id ): WP_REST_Request {
		$route   = '/wp-abilities/v1/abilities/' . $name . '/run';
		$ability = wp_get_ability( $name );
		$input   = $this->php_input( $name, $post_id );
		if ( ! empty( $ability->get_meta_item( 'annotations' )['readonly'] ) ) {
			$request = new WP_REST_Request( 'GET', $route );
			if ( array() !== $input ) {
				$request->set_query_params( array( 'input' => array_map( 'strval', $input ) ) );
			}
		} else {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
		}
		$request->set_url_params( array( 'name' => $name ) );
		return $request;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function rest_data( WP_REST_Response $response ): array {
		$data = rest_get_server()->response_to_data( $response, false );
		return $this->as_array( $data );
	}

	/**
	 * Decode the JSON form of a value, as an HTTP client would see it.
	 *
	 * @param mixed $value Any JSON-encodable value.
	 * @return array<string, mixed>
	 */
	private function as_array( $value ): array {
		$decoded = json_decode( (string) wp_json_encode( $value ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private function rest_blob( WP_REST_Request $request ): string {
		$response = rest_do_request( $request );
		return $response->get_status() . ' ' . wp_json_encode( $response->get_headers() ) . ' ' . wp_json_encode( rest_get_server()->response_to_data( $response, false ) );
	}

	/**
	 * @param mixed $result An ability result or WP_Error.
	 */
	private function blob( $result ): string {
		if ( $result instanceof WP_Error ) {
			return (string) wp_json_encode( array( $result->get_error_codes(), $result->get_error_messages(), $result->get_all_error_data() ) );
		}
		return (string) wp_json_encode( $result );
	}

	/**
	 * Seed a canary into every secret Outpost stores, through its own
	 * storage where it has one, and check each encrypted one decrypts back.
	 */
	private function seed_canaries(): void {
		do {
			$raw_key = random_bytes( 32 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The key option's own storage form.
			$key_b64 = base64_encode( $raw_key );
		} while ( strpbrk( $key_b64, '+/' ) !== false );
		update_option( 'outpost_encryption_key', $key_b64, false );
		$this->canaries['option outpost_encryption_key']  = $key_b64;
		$this->canaries['outpost_encryption_key raw hex'] = bin2hex( $raw_key );

		foreach ( array_keys( Outpost_Settings_Registry::get_tabs() ) as $tab_id ) {
			$submitted = array();
			$secrets   = array();
			foreach ( Outpost_Settings_Registry::get_fields( $tab_id ) as $field_id => $config ) {
				if ( ! empty( $config['sensitive'] ) || 'password' === $config['type'] ) {
					$secrets[ $field_id ]   = $this->canary( "settings {$tab_id}.{$field_id}" );
					$submitted[ $field_id ] = $secrets[ $field_id ];
				} elseif ( 'checkbox' === $config['type'] ) {
					$submitted[ $field_id ] = '1';
				}
			}
			Outpost_Settings_Handler::save_submission( $tab_id, $submitted, array() );
			$read = Outpost_Settings_Handler::read_tab( $tab_id );
			foreach ( $secrets as $field_id => $value ) {
				$this->assertTrue( ( $read[ $field_id ] ?? null ) === $value, "settings {$tab_id}.{$field_id} must decrypt to its canary." );
			}
		}

		foreach ( self::SITE_SCOPE_PROVIDERS as $provider ) {
			$this->store_credentials( $provider, null, 'site' );
		}
		foreach ( array_slice( self::ROLES, 1 ) as $role ) {
			$user_id = self::$users[ $role ];
			foreach ( self::USER_SCOPE_PROVIDERS as $provider ) {
				$this->store_credentials( $provider, $user_id, $role );
			}
			update_user_meta( $user_id, 'outpost_telegraph_access_token_user_' . $user_id, $this->canary( "user_meta outpost_telegraph_access_token_user_<id> {$role}" ) );
			update_user_meta( $user_id, 'outpost_ios_shortcut_token', $this->canary( "user_meta outpost_ios_shortcut_token {$role}" ) );
		}

		foreach ( array( 'administrator', 'author' ) as $role ) {
			$app = WP_Application_Passwords::create_new_application_password( self::$users[ $role ], array( 'name' => 'Ability surface canary' ) );
			$this->assertIsArray( $app, 'An Application Password must be created.' );
			$this->canaries[ "application password {$role}" ]      = $app[0];
			$this->canaries[ "application password hash {$role}" ] = $app[1]['password'];
			$this->canaries[ "session token {$role}" ]             = WP_Session_Tokens::get_instance( self::$users[ $role ] )->create( time() + HOUR_IN_SECONDS );
		}
	}

	private function store_credentials( string $provider, ?int $user_id, string $owner ): void {
		$creds = array();
		foreach ( self::CREDENTIAL_FIELDS as $field ) {
			$creds[ $field ] = $this->canary( "creds {$provider}.{$field} {$owner}" );
		}
		$this->assertTrue( Outpost_Credentials_Store::set( $provider, $creds, $user_id ), "creds {$provider} {$owner} must store." );
		$this->assertTrue( Outpost_Credentials_Store::get( $provider, $user_id ) === $creds, "creds {$provider} {$owner} must decrypt to its canaries." );
	}

	private function canary( string $label ): string {
		$this->canaries[ $label ] = 'cnry' . bin2hex( random_bytes( 16 ) );
		return $this->canaries[ $label ];
	}

	/**
	 * @param string[] $options Option names.
	 */
	private function save_options( array $options ): void {
		foreach ( $options as $option ) {
			$value                          = get_option( $option, null );
			$this->saved_options[ $option ] = $value;
		}
	}
}
