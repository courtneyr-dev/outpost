<?php
/**
 * R-11: a token endpoint's reply is checked by type before it is used.
 *
 * parse_token_response() took any non-empty `access_token`. A reply holding
 * a list or `true` there came back as a success, was stored, and later went
 * out as the request header "Bearer Array" or "Bearer 1". The same held for
 * `refresh_token` and `expires_in`, the two other fields the base class
 * reads back.
 *
 * The tests drive the public calls, exchange_code() and
 * refresh_access_token(), with the token endpoint mocked. Every provider
 * shares the one final parser, so Oura stands for all six.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Credentials_Store;
use Outpost_Encryption_Key_Resolver;
use Outpost_OAuth_Provider_Oura;
use ReflectionClass;
use WP_Error;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class OAuthTokenResponseTypesTest extends TestCase {

	private const USER = 7;

	/** @var string Body the mocked token endpoint answers with. */
	private string $token_body = '';

	public function setUp(): void {
		WP_Mock::setUp();
		Outpost_Encryption_Key_Resolver::reset_for_tests();
		$ref  = new ReflectionClass( \WP_Mock\Filter::class );
		$prop = $ref->getProperty( 'filtersWithAnyArgs' );
		$prop->setValue( null, array() );
		$this->token_body = '';
		$this->stub_meta_store();
		$this->stub_token_endpoint();
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Outpost_Encryption_Key_Resolver::reset_for_tests();
	}

	// ---------- access_token ----------

	/**
	 * @dataProvider access_tokens_of_the_wrong_type
	 *
	 * @param string $body The token endpoint's reply.
	 */
	public function test_exchange_refuses_an_access_token_that_is_not_a_string( string $body ): void {
		$this->token_body = $body;

		$result = ( new Outpost_OAuth_Provider_Oura() )->exchange_code( 'auth-code' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'outpost_oauth_token_missing', $result->get_error_code() );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function access_tokens_of_the_wrong_type(): array {
		return array(
			'a list'     => array( '{"access_token":["a","b"],"refresh_token":"fresh-refresh","expires_in":3600}' ),
			'an object'  => array( '{"access_token":{"value":"fresh-token"},"expires_in":3600}' ),
			'true'       => array( '{"access_token":true,"expires_in":3600}' ),
			'an integer' => array( '{"access_token":12345,"expires_in":3600}' ),
			'a float'    => array( '{"access_token":1.5,"expires_in":3600}' ),
		);
	}

	/**
	 * The refusals that predate R-11 still hold.
	 *
	 * @dataProvider access_tokens_missing
	 *
	 * @param string $body The token endpoint's reply.
	 */
	public function test_exchange_still_refuses_a_missing_or_empty_access_token( string $body ): void {
		$this->token_body = $body;

		$result = ( new Outpost_OAuth_Provider_Oura() )->exchange_code( 'auth-code' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'outpost_oauth_token_missing', $result->get_error_code() );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function access_tokens_missing(): array {
		return array(
			'no access_token' => array( '{"expires_in":3600}' ),
			'null'            => array( '{"access_token":null}' ),
			'an empty string' => array( '{"access_token":""}' ),
			'false'           => array( '{"access_token":false}' ),
			'an empty list'   => array( '{"access_token":[]}' ),
		);
	}

	public function test_exchange_returns_a_well_formed_reply_as_sent(): void {
		$this->token_body = '{"access_token":"fresh-token","refresh_token":"fresh-refresh","expires_in":3600,"scope":"daily workout"}';

		$result = ( new Outpost_OAuth_Provider_Oura() )->exchange_code( 'auth-code' );

		$this->assertSame(
			array(
				'access_token'  => 'fresh-token',
				'refresh_token' => 'fresh-refresh',
				'expires_in'    => 3600,
				'scope'         => 'daily workout',
			),
			$result
		);
	}

	// ---------- refresh_token and expires_in ----------

	/**
	 * @dataProvider optional_fields_of_the_wrong_type
	 *
	 * @param string $field One of the two optional fields the base class reads back.
	 * @param string $json  Its value in the reply, as JSON.
	 */
	public function test_exchange_leaves_out_an_optional_field_of_the_wrong_type( string $field, string $json ): void {
		$this->token_body = '{"access_token":"fresh-token","' . $field . '":' . $json . '}';

		$result = ( new Outpost_OAuth_Provider_Oura() )->exchange_code( 'auth-code' );

		$this->assertSame( array( 'access_token' => 'fresh-token' ), $result );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function optional_fields_of_the_wrong_type(): array {
		return array(
			'refresh_token: null'                 => array( 'refresh_token', 'null' ),
			'refresh_token: a list'               => array( 'refresh_token', '["a","b"]' ),
			'refresh_token: an object'            => array( 'refresh_token', '{"value":"fresh-refresh"}' ),
			'refresh_token: true'                 => array( 'refresh_token', 'true' ),
			'refresh_token: a number'             => array( 'refresh_token', '12345' ),
			'expires_in: null'                    => array( 'expires_in', 'null' ),
			'expires_in: a list'                  => array( 'expires_in', '[3600]' ),
			'expires_in: an object'               => array( 'expires_in', '{"seconds":3600}' ),
			'expires_in: true'                    => array( 'expires_in', 'true' ),
			'expires_in: a word'                  => array( 'expires_in', '"soon"' ),
			'expires_in: float overflow'          => array( 'expires_in', '1e30' ),
			'expires_in: numeric string overflow' => array( 'expires_in', '"1e30"' ),
		);
	}

	/**
	 * @dataProvider expiries_kept
	 *
	 * @param string $json     `expires_in` in the reply, as JSON.
	 * @param mixed  $expected The value exchange_code() returns for it.
	 */
	public function test_exchange_keeps_an_expiry_given_as_a_number_or_numeric_string( string $json, $expected ): void {
		$this->token_body = '{"access_token":"fresh-token","expires_in":' . $json . '}';

		$result = ( new Outpost_OAuth_Provider_Oura() )->exchange_code( 'auth-code' );

		$this->assertSame(
			array(
				'access_token' => 'fresh-token',
				'expires_in'   => $expected,
			),
			$result
		);
	}

	/**
	 * @return array<string,array{0:string,1:mixed}>
	 */
	public static function expiries_kept(): array {
		return array(
			'an integer'       => array( '86400', 86400 ),
			'a numeric string' => array( '"86400"', '86400' ),
			'a whole float'    => array( '86400.0', 86400.0 ),
			'zero'             => array( '0', 0 ),
		);
	}

	// ---------- refresh ----------

	/**
	 * A refresh that sends no usable refresh token keeps the stored one, as
	 * RFC 6749 section 6 allows a provider to leave it out.
	 */
	public function test_refresh_keeps_the_stored_refresh_token_when_the_new_one_is_the_wrong_type(): void {
		$this->store_credentials();
		$this->token_body = '{"access_token":"fresh-token","refresh_token":["a","b"],"expires_in":3600}';

		$result = ( new Outpost_OAuth_Provider_Oura() )->refresh_access_token( self::USER );

		$this->assertIsArray( $result );
		$this->assertSame( 'fresh-token', $result['access_token'] );
		$this->assertSame( 'stored-refresh', $result['refresh_token'] );
		$stored = Outpost_Credentials_Store::get( 'oura', self::USER );
		$this->assertSame( 'fresh-token', $stored['access_token'] ?? null );
		$this->assertSame( 'stored-refresh', $stored['refresh_token'] ?? null, 'The next refresh still has a token to send.' );
	}

	public function test_a_refused_refresh_leaves_the_stored_credentials_alone(): void {
		$this->store_credentials();
		$this->token_body = '{"access_token":["a","b"],"refresh_token":"fresh-refresh","expires_in":3600}';

		$result = ( new Outpost_OAuth_Provider_Oura() )->refresh_access_token( self::USER );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'outpost_oauth_token_missing', $result->get_error_code() );
		$this->assertSame(
			array(
				'access_token'  => 'stored-access',
				'refresh_token' => 'stored-refresh',
			),
			Outpost_Credentials_Store::get( 'oura', self::USER )
		);
	}

	// ---------- Helpers ----------

	private function store_credentials(): void {
		Outpost_Credentials_Store::set(
			'oura',
			array(
				'access_token'  => 'stored-access',
				'refresh_token' => 'stored-refresh',
			),
			self::USER
		);
	}

	/**
	 * Answer every token request with HTTP 200 and $this->token_body.
	 */
	private function stub_token_endpoint(): void {
		WP_Mock::userFunction( 'wp_remote_post' )->andReturnUsing(
			function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $this->token_body,
				);
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturnUsing(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing(
			static function ( $response ) {
				return $response['body'];
			}
		);
	}

	/**
	 * In-memory option and user-meta store, so the encryption key resolver
	 * and the credentials store round-trip through real Sodium.
	 */
	private function stub_meta_store(): void {
		$user_meta = array();
		$option    = array( 'value' => null );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing( static fn( $s ) => $s );
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $fallback = null ) use ( &$option ) {
				if ( 'outpost_encryption_key' === $key ) {
					return $option['value'] ?? false;
				}
				return $fallback;
			}
		);
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			static function ( $key, $value ) use ( &$option ) {
				if ( 'outpost_encryption_key' === $key ) {
					$option['value'] = (string) $value;
				}
				return true;
			}
		);
		WP_Mock::userFunction( 'update_user_meta' )->andReturnUsing(
			static function ( $uid, $key, $value ) use ( &$user_meta ) {
				$user_meta[ $uid . '|' . $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_user_meta' )->andReturnUsing(
			static function ( $uid, $key ) use ( &$user_meta ) {
				return $user_meta[ $uid . '|' . $key ] ?? '';
			}
		);
		WP_Mock::userFunction( 'rest_url' )->andReturnUsing( static fn( $path = '' ) => 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ) );
	}
}
