<?php
/**
 * R-11: the Oura, WHOOP and Polar fetch-recent mappers read a provider
 * field of the wrong JSON type as a missing field.
 *
 * Before 1.1.4 each mapper cast whatever json_decode() handed it. An array
 * id became 'oura-workout-Array', an array distance became 1 meter, `true`
 * became the id '1', and "tomorrow" became a workout's date. These tests
 * send those shapes through the public mappers, Polar's transaction call,
 * fetch_items(), the REST primitive and the mappers' Post Kinds cards, and
 * compare each result with the same record minus the field.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use InvalidArgumentException;
use Outpost_Fetch_Recent_Oura;
use Outpost_Fetch_Recent_Polar;
use Outpost_Fetch_Recent_REST;
use Outpost_Fetch_Recent_Whoop;
use ReflectionClass;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class FetchRecentPayloadTypesTest extends TestCase {

	private const USER = 7;

	private const POLAR_BASE = 'https://www.polaraccesslink.com/v3/users/7/exercise-transactions';

	/**
	 * The record from the R-11 review, as JSON: a list for the id, an object
	 * for the activity, and lists for the distance and calories.
	 */
	private const MALFORMED_WORKOUT = '{"id":["a","b"],"activity":{"name":"running"},"distance":[5200],"calories":[478],"start_datetime":"2026-05-04T07:30:00+00:00","end_datetime":"2026-05-04T08:02:00+00:00"}';

	/**
	 * Every field the mappers read, by the kind of value it holds. A dot
	 * reaches into a nested object. A night's bedtime shows in the item only
	 * when the night has no day, so it is checked on a record without one.
	 * A score at the top level is read only when the nested one is missing,
	 * so each is checked on a record of the older shape.
	 */
	private const FIELDS = array(
		'oura workout'                    => array(
			'id'             => 'id',
			'activity'       => 'text',
			'distance'       => 'number',
			'calories'       => 'number',
			'start_datetime' => 'date_time',
			'end_datetime'   => 'date_time',
		),
		'oura sleep'                      => array(
			'id'                   => 'id',
			'day'                  => 'day',
			'total_sleep_duration' => 'number',
			'readiness.score'      => 'number',
		),
		'oura sleep, no day'              => array(
			'bedtime_start' => 'date_time',
		),
		'oura sleep, top-level score'     => array(
			'score' => 'number',
		),
		'whoop cycle'                     => array(
			'id'           => 'id',
			'start'        => 'date_time',
			'score.strain' => 'number',
		),
		'whoop cycle, top-level score'    => array(
			'strain' => 'number',
		),
		'whoop recovery'                  => array(
			'cycle_id'             => 'id',
			'created_at'           => 'date_time',
			'score.recovery_score' => 'number',
		),
		'whoop recovery, top-level score' => array(
			'recovery_score' => 'number',
		),
		'polar exercise'                  => array(
			'id'         => 'id',
			'sport'      => 'text',
			'start-time' => 'date_time',
			'distance'   => 'number',
			'duration'   => 'text',
		),
	);

	/** @var string|null What get_option() returns for the encryption key. */
	private ?string $encryption_key = null;

	public function setUp(): void {
		WP_Mock::setUp();
		$ref  = new ReflectionClass( \WP_Mock\Filter::class );
		$prop = $ref->getProperty( 'filtersWithAnyArgs' );
		$prop->setValue( null, array() );
		\Outpost_Encryption_Key_Resolver::reset_for_tests();
		self::reset_resolvers();
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing( static fn( $s ) => $s );
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing( static fn( $s ) => (string) $s );
		// One get_option() mock per test (WP_Mock gotcha): default site
		// settings, and the encryption key once stub_credentials() sets it.
		$this->encryption_key = null;
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			fn( $name, $fallback = false ) => 'outpost_settings' === $name
				? array()
				: ( $this->encryption_key ?? $fallback )
		);
		// The fallback id of a workout or cycle with no usable id. This
		// stand-in shows what was hashed.
		WP_Mock::userFunction( 'wp_hash' )->andReturnUsing( static fn( $data ) => 'hashed[' . $data . ']' );
	}

	public function tearDown(): void {
		self::reset_resolvers();
		\Outpost_Encryption_Key_Resolver::reset_for_tests();
		WP_Mock::tearDown();
	}

	// ---------- A wrong-typed field maps like a missing one ----------

	/**
	 * @dataProvider wrong_typed_fields
	 *
	 * @param string $mapper Key of self::records().
	 * @param string $field  Field to replace; a dot reaches into a nested object.
	 * @param mixed  $value  A value of the wrong type for that field.
	 */
	public function test_a_wrong_typed_field_maps_like_a_missing_field( string $mapper, string $field, $value ): void {
		$record = self::records()[ $mapper ];

		// An item with no start carries today's UTC date, so both mappings
		// happen inside one reading of that date.
		do {
			$today    = gmdate( 'Y-m-d' );
			$expected = self::map( $mapper, self::without( $record, $field ) );
			$actual   = self::map( $mapper, self::with( $record, $field, $value ) );
		} while ( gmdate( 'Y-m-d' ) !== $today );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Each field of each mapper, with each wrong value for its kind.
	 *
	 * @return array<string,array{0:string,1:string,2:mixed}>
	 */
	public static function wrong_typed_fields(): array {
		$wrong = self::wrong_values();
		$sets  = array();
		foreach ( self::FIELDS as $mapper => $fields ) {
			foreach ( $fields as $field => $kind ) {
				foreach ( $wrong[ $kind ] as $label => $value ) {
					$sets[ "{$mapper} {$field}: {$label}" ] = array( $mapper, $field, $value );
				}
			}
		}
		return $sets;
	}

	/**
	 * Values of the wrong type for each kind of field, by label.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function wrong_values(): array {
		$object = array( 'value' => 'x' );
		$list   = array( 'a', 'b' );
		return array(
			'id'        => array(
				'an object'       => $object,
				'a list'          => $list,
				'true'            => true,
				'false'           => false,
				'an empty string' => '',
				'a fraction'      => 12.5,
			),
			'text'      => array(
				'an object' => $object,
				'a list'    => $list,
				'true'      => true,
				'a number'  => 42,
			),
			'number'    => array(
				'an object'            => $object,
				'a list'               => $list,
				'true'                 => true,
				'a number with a unit' => '5.2km',
			),
			'date_time' => array(
				'an object'         => $object,
				'a list'            => $list,
				'true'              => true,
				'a Unix timestamp'  => 1777879800,
				'the word tomorrow' => 'tomorrow',
				'the 31st of June'  => '2026-06-31T07:30:00+00:00',
			),
			'day'       => array(
				'an object'            => $object,
				'a list'               => $list,
				'true'                 => true,
				'a number'             => 20260504,
				'the 30th of February' => '2026-02-30',
				'a date and time'      => '2026-05-04T22:00:00+00:00',
			),
		);
	}

	// ---------- The corrupted entries from the review ----------

	public function test_oura_workout_with_a_wrong_typed_id_activity_and_distance(): void {
		$item = Outpost_Fetch_Recent_Oura::map_workout_item( json_decode( self::MALFORMED_WORKOUT, true ) );

		$this->assertSame( 'oura-workout-hashed[outpost-fetch-recent|2026-05-04T07:30:00+00:00]', $item['id'], 'The id falls back to the hash of the start, never "Array".' );
		$this->assertSame( 'Workout — Workout', $item['title'] );
		$this->assertSame( '2026-05-04, 32 min', $item['subtitle'], 'No calories are made up.' );
		$this->assertSame(
			array(
				'_outpost_oura_activity'   => '',
				'_outpost_oura_duration_s' => '1920',
				'_outpost_oura_distance_m' => '0',
				'_outpost_oura_calories'   => '0',
			),
			$item['post_payload']['post_meta'],
			'No distance is made up.'
		);
	}

	public function test_whoop_ids_of_the_wrong_type_are_not_used(): void {
		$cycle    = Outpost_Fetch_Recent_Whoop::map_cycle_item(
			array(
				'id'    => array( 93845 ),
				'start' => '2026-05-04T00:00:00.000Z',
				'score' => array( 'strain' => 14.7 ),
			)
		);
		$recovery = Outpost_Fetch_Recent_Whoop::map_recovery_item(
			array(
				'cycle_id'   => array( 93845 ),
				'created_at' => '2026-05-04T07:30:00.000Z',
				'score'      => array( 'recovery_score' => 78.0 ),
			)
		);

		$this->assertSame( 'whoop-cycle-hashed[outpost-fetch-recent|2026-05-04T00:00:00.000Z]', $cycle['id'] );
		$this->assertSame( 'hashed[outpost-fetch-recent|2026-05-04T00:00:00.000Z]', $cycle['post_payload']['post_meta']['_outpost_whoop_cycle_id'] );
		$this->assertSame( 'whoop-recovery-hashed[outpost-fetch-recent|2026-05-04T07:30:00.000Z]', $recovery['id'] );
		$this->assertSame( '', $recovery['post_payload']['post_meta']['_outpost_whoop_cycle_id'] );
	}

	public function test_polar_id_of_the_wrong_type_falls_back_to_the_url_hash(): void {
		$url  = self::POLAR_BASE . '/txn-1/exercises/ex-1';
		$item = Outpost_Fetch_Recent_Polar::map_exercise_item(
			array(
				'id'         => array( 1937529874 ),
				'sport'      => 'RUNNING',
				'start-time' => '2026-05-04T07:30:00.000Z',
				'distance'   => 5200.0,
				'duration'   => 'PT32M0S',
			),
			$url
		);

		$this->assertSame( 'polar-exercise-' . md5( $url ), $item['id'] );
		$this->assertSame( md5( $url ), $item['post_payload']['post_meta']['_outpost_polar_exercise_id'] );
		$this->assertSame( 'Training — Running, 5.2 km', $item['title'], 'The well-formed fields still map.' );
	}

	/**
	 * A score of the wrong type reads as missing, so the older top-level
	 * field is used, as it is when the nested one is absent.
	 */
	public function test_a_wrong_typed_nested_score_gives_way_to_the_top_level_score(): void {
		$cycle    = Outpost_Fetch_Recent_Whoop::map_cycle_item(
			array(
				'id'     => 93845,
				'score'  => array( 'strain' => array( 14.7 ) ),
				'strain' => 18.2,
			)
		);
		$recovery = Outpost_Fetch_Recent_Whoop::map_recovery_item(
			array(
				'cycle_id'       => 93845,
				'created_at'     => '2026-05-04T07:30:00.000Z',
				'score'          => array( 'recovery_score' => true ),
				'recovery_score' => 78,
			)
		);
		$sleep    = Outpost_Fetch_Recent_Oura::map_sleep_item(
			array(
				'id'        => 'sid-1',
				'day'       => '2026-05-04',
				'readiness' => array( 'score' => array( 82 ) ),
				'score'     => 91,
			)
		);

		$this->assertSame( 'Cycle — Strain 18.2/21', $cycle['title'] );
		$this->assertSame( 'Recovery — 2026-05-04, 78%', $recovery['title'] );
		$this->assertSame( 'score: 91', $sleep['subtitle'] );
	}

	// ---------- Polar's transaction id ----------

	/**
	 * @dataProvider transaction_responses
	 *
	 * @param array<string,mixed> $response Polar's reply to the POST.
	 * @param string|null         $expected Transaction id, or null for none.
	 */
	public function test_polar_start_transaction_reads_only_a_usable_id( array $response, ?string $expected ): void {
		Outpost_Fetch_Recent_Polar::set_http_resolver_for_tests(
			static function () use ( $response ) {
				return $response;
			}
		);

		$this->assertSame( $expected, Outpost_Fetch_Recent_Polar::start_transaction( 'fixture-token', self::USER ) );
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:string|null}>
	 */
	public static function transaction_responses(): array {
		return array(
			'an integer id, as AccessLink sends'  => array( array( 'transaction-id' => 122 ), '122' ),
			'a string id'                         => array( array( 'transaction-id' => 'txn-1' ), 'txn-1' ),
			'a nested integer id'                 => array( array( 'transaction' => array( 'id' => 67890 ) ), '67890' ),
			'a list for the id'                   => array( array( 'transaction-id' => array( 122 ) ), null ),
			'true for the id'                     => array( array( 'transaction-id' => true ), null ),
			'an empty string for the id'          => array( array( 'transaction-id' => '' ), null ),
			'a list for the id above a nested id' => array(
				array(
					'transaction-id' => array( 122 ),
					'transaction'    => array( 'id' => 67890 ),
				),
				'67890',
			),
			'a list for the nested id'            => array( array( 'transaction' => array( 'id' => array( 67890 ) ) ), null ),
			'true for the nested id'              => array( array( 'transaction' => array( 'id' => true ) ), null ),
		);
	}

	/**
	 * `true` used to become the id '1', and the next request listed
	 * transaction 1, which Polar never opened for this fetch.
	 */
	public function test_polar_lists_no_transaction_for_a_wrong_typed_transaction_id(): void {
		$this->stub_credentials( 'polar' );
		$requests = array();
		Outpost_Fetch_Recent_Polar::set_http_resolver_for_tests(
			static function ( $method, $url ) use ( &$requests ) {
				$requests[] = $method . ' ' . $url;
				return 'POST' === $method ? array( 'transaction-id' => true ) : array( 'exercises' => array() );
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( self::USER );

		$items = Outpost_Fetch_Recent_Polar::fetch_items( 10 );

		$this->assertSame( array(), $items );
		$this->assertSame( array( 'POST ' . self::POLAR_BASE ), $requests, 'The only request is the one that opens the transaction.' );
	}

	// ---------- A bogus start time neither sorts nor dates an item ----------

	public function test_oura_fetch_items_puts_an_item_with_a_bogus_start_last(): void {
		$this->stub_credentials( 'oura' );
		Outpost_Fetch_Recent_Oura::set_http_resolver_for_tests(
			static function ( $url ) {
				if ( str_contains( $url, '/usercollection/workout' ) ) {
					return array(
						'data' => array(
							array(
								'id'             => 'bogus',
								'activity'       => 'walking',
								'start_datetime' => 'tomorrow',
							),
							array(
								'id'             => 'real',
								'activity'       => 'running',
								'start_datetime' => '2026-05-04T07:30:00+00:00',
							),
						),
					);
				}
				return array(
					'data' => array(
						array(
							'id'            => 'night',
							'day'           => '2026-05-01',
							'bedtime_start' => 'tomorrow',
						),
						array(
							'id'  => 'undated',
							'day' => 'tomorrow',
						),
					),
				);
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( self::USER );

		$before = gmdate( 'Y-m-d' );
		$items  = Outpost_Fetch_Recent_Oura::fetch_items( 10 );
		$after  = gmdate( 'Y-m-d' );

		$this->assertSame(
			array( 'oura-workout-real', 'oura-sleep-night', 'oura-workout-bogus', 'oura-sleep-undated' ),
			array_column( $items, 'id' ),
			'A night sorts by its day when its bedtime is no date, and an item with no usable date sorts last.'
		);
		$this->assertSame( '', $items[2]['subtitle'], 'No date is made up for the workout.' );
		$this->assertContains( $items[2]['fetched_at'], array( $before, $after ), 'With no start, the item carries today (UTC).' );
		$this->assertSame( 'Sleep — recent', $items[3]['title'], 'No day is made up for the night.' );
		$this->assertContains( $items[3]['fetched_at'], array( $before, $after ) );
	}

	public function test_whoop_fetch_items_puts_an_item_with_a_bogus_start_last(): void {
		$this->stub_credentials( 'whoop' );
		Outpost_Fetch_Recent_Whoop::set_http_resolver_for_tests(
			static function ( $url ) {
				if ( str_contains( $url, '/cycle' ) ) {
					return array(
						'records' => array(
							array(
								'id'    => 1,
								'start' => 'tomorrow',
							),
							array(
								'id'    => 2,
								'start' => '2026-05-04T00:00:00.000Z',
							),
						),
					);
				}
				return array(
					'records' => array(
						array(
							'cycle_id'   => 3,
							'created_at' => 'tomorrow',
						),
						array(
							'cycle_id'   => 4,
							'created_at' => '2026-05-03T07:30:00.000Z',
						),
					),
				);
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( self::USER );

		$items = Outpost_Fetch_Recent_Whoop::fetch_items( 10 );

		$this->assertSame(
			array( 'whoop-cycle-2', 'whoop-recovery-4', 'whoop-cycle-1', 'whoop-recovery-3' ),
			array_column( $items, 'id' )
		);
		$this->assertSame( '', $items[2]['subtitle'], 'No date is made up for the cycle.' );
		$this->assertSame( '', $items[3]['subtitle'], 'No date is made up for the recovery.' );
	}

	public function test_polar_fetch_items_puts_an_item_with_a_bogus_start_last(): void {
		$this->stub_credentials( 'polar' );
		Outpost_Fetch_Recent_Polar::set_http_resolver_for_tests(
			static function ( $method, $url ) {
				if ( 'POST' === $method ) {
					return array( 'transaction-id' => 122 );
				}
				if ( str_ends_with( $url, '/exercise-transactions/122' ) ) {
					return array(
						'exercises' => array(
							self::POLAR_BASE . '/122/exercises/a',
							self::POLAR_BASE . '/122/exercises/b',
						),
					);
				}
				if ( str_ends_with( $url, '/exercises/a' ) ) {
					return array(
						'id'         => 'a',
						'sport'      => 'WALKING',
						'start-time' => 'tomorrow',
					);
				}
				return array(
					'id'         => 'b',
					'sport'      => 'RUNNING',
					'start-time' => '2026-05-04T07:30:00.000Z',
				);
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( self::USER );

		$items = Outpost_Fetch_Recent_Polar::fetch_items( 10 );

		$this->assertSame( array( 'polar-exercise-b', 'polar-exercise-a' ), array_column( $items, 'id' ) );
		$this->assertSame( '', $items[1]['subtitle'], 'No date is made up for the exercise.' );
	}

	// ---------- With Post Kinds' cards registered ----------

	/**
	 * With Post Kinds' sleep card registered, the bedtime also picks the
	 * post's date: noon of its night. A bedtime that is not a date and time
	 * picks none, as a missing bedtime picks none. "tomorrow" used to date
	 * the post, and the 31st of June dated it the 30th.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_bogus_bedtime_puts_no_date_on_a_sleep_card_post(): void {
		$this->register_post_kinds_cards();
		$night    = self::records()['oura sleep'];
		$expected = Outpost_Fetch_Recent_Oura::map_sleep_item( self::without( $night, 'bedtime_start' ) )['post_payload'];

		$this->assertSame( 'post-kinds-indieweb/sleep-card', $expected['blocks'][0]['name'], 'The sleep card is registered for this test.' );
		$this->assertArrayNotHasKey( 'date', $expected, 'A night with no bedtime leaves the date to the editor.' );
		$this->assertSame(
			array( 'date' => '2026-05-03T12:00:00' ),
			array_diff_key( Outpost_Fetch_Recent_Oura::map_sleep_item( $night )['post_payload'], $expected ),
			'A real bedtime adds the date and nothing else.'
		);

		$dated = array();
		foreach ( self::wrong_values()['date_time'] as $label => $bedtime ) {
			$payload = Outpost_Fetch_Recent_Oura::map_sleep_item( self::with( $night, 'bedtime_start', $bedtime ) )['post_payload'];
			if ( $payload !== $expected ) {
				$dated[ $label ] = $payload['date'] ?? 'no date';
			}
		}
		$this->assertSame( array(), $dated, 'Each bedtime listed here put this date on the post.' );
	}

	/**
	 * With Post Kinds' exercise card registered, the card holds the activity,
	 * distance and duration. A field of the wrong type adds nothing to it:
	 * `true` for all three used to give the activity "1" and a distance of
	 * 0 km.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wrong_typed_fields_put_nothing_made_up_in_an_exercise_card(): void {
		$this->register_post_kinds_cards();
		$run = self::records()['polar exercise'];

		$this->assertSame(
			array(
				array(
					'name'       => 'post-kinds-indieweb/exercise-card',
					'attributes' => array(
						'activity'     => 'Running',
						'distance'     => 5.2,
						'distanceUnit' => 'km',
						'duration'     => 'PT32M',
					),
				),
			),
			self::map( 'polar exercise', $run )['post_payload']['blocks'],
			'A well-formed exercise fills the card.'
		);

		$malformed = array(
			'true for each'                => array(
				'sport'    => true,
				'distance' => true,
				'duration' => true,
			),
			'an object or a list for each' => array(
				'sport'    => array( 'name' => 'running' ),
				'distance' => array( 5200 ),
				'duration' => array( 'PT32M0S' ),
			),
		);
		foreach ( $malformed as $label => $fields ) {
			$this->assertSame( array(), self::map( 'polar exercise', $fields + $run )['post_payload']['blocks'][0]['attributes'], $label );
		}
	}

	// ---------- What the picker receives ----------

	/**
	 * The whole path a record takes: provider reply, mapper, then the REST
	 * primitive's own normalizing.
	 */
	public function test_the_picker_receives_no_made_up_values_for_a_malformed_record(): void {
		$this->stub_credentials( 'oura' );
		Outpost_Fetch_Recent_Oura::set_http_resolver_for_tests(
			static function ( $url ) {
				if ( str_contains( $url, '/usercollection/workout' ) ) {
					return json_decode( '{"data":[' . self::MALFORMED_WORKOUT . ']}', true );
				}
				return array( 'data' => array() );
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( self::USER );

		$config = Outpost_Fetch_Recent_Oura::add_to_registry( array() )['oura'];
		$items  = Outpost_Fetch_Recent_REST::resolve_items( $config, 10 );

		$this->assertSame(
			array(
				array(
					'id'           => 'oura-workout-hashed[outpost-fetch-recent|2026-05-04T07:30:00+00:00]',
					'title'        => 'Workout — Workout',
					'subtitle'     => '2026-05-04, 32 min',
					'icon_url'     => null,
					'fetched_at'   => '2026-05-04',
					'post_kind'    => 'workout',
					'post_payload' => array(
						'title'                  => 'Workout — Workout',
						'content'                => '<p>Workout — Workout</p>',
						'syndication_source_url' => null,
					),
				),
			),
			$items
		);
	}

	// ---------- Well-formed records map as before ----------

	/**
	 * @dataProvider valid_ids
	 *
	 * @param string $mapper   Key of self::records().
	 * @param string $field    The mapper's id field.
	 * @param mixed  $id       A usable id.
	 * @param string $expected The item id.
	 */
	public function test_a_usable_id_is_kept( string $mapper, string $field, $id, string $expected ): void {
		$record           = self::records()[ $mapper ];
		$record[ $field ] = $id;

		$this->assertSame( $expected, self::map( $mapper, $record )['id'] );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:mixed,3:string}>
	 */
	public static function valid_ids(): array {
		return array(
			'a string'                      => array( 'oura workout', 'id', 'wid-1', 'oura-workout-wid-1' ),
			'a UUID'                        => array( 'oura sleep', 'id', '8f9a5221-639e-4a85-81cb-4065ef23f979', 'oura-sleep-8f9a5221-639e-4a85-81cb-4065ef23f979' ),
			'an integer'                    => array( 'whoop cycle', 'id', 93845, 'whoop-cycle-93845' ),
			'an integer past 2^53'          => array( 'polar exercise', 'id', 9007199254740993, 'polar-exercise-9007199254740993' ),
			'a whole float'                 => array( 'whoop recovery', 'cycle_id', 93845.0, 'whoop-recovery-93845' ),
			'a numeric string past 64 bits' => array( 'oura workout', 'id', '18446744073709551616', 'oura-workout-18446744073709551616' ),
			'a zero-padded numeric string'  => array( 'polar exercise', 'id', '007', 'polar-exercise-007' ),
			'zero'                          => array( 'whoop cycle', 'id', 0, 'whoop-cycle-0' ),
		);
	}

	/**
	 * @dataProvider mapped_records
	 *
	 * @param string              $mapper   Key of self::records().
	 * @param array<string,mixed> $expected The parts of the item this test pins.
	 */
	public function test_a_well_formed_record_maps_as_before( string $mapper, array $expected ): void {
		$item = self::map( $mapper, self::records()[ $mapper ] );

		$this->assertSame(
			$expected,
			array(
				'id'         => $item['id'],
				'title'      => $item['title'],
				'subtitle'   => $item['subtitle'],
				'fetched_at' => $item['fetched_at'],
				'post_title' => $item['post_payload']['title'],
				'post_meta'  => $item['post_payload']['post_meta'],
			)
		);
	}

	/**
	 * @return array<string,array{0:string,1:array<string,mixed>}>
	 */
	public static function mapped_records(): array {
		return array(
			'oura workout'                    => array(
				'oura workout',
				array(
					'id'         => 'oura-workout-wid-1',
					'title'      => 'Workout — Running, 5.2 km',
					'subtitle'   => '2026-05-04, 32 min, 478 kcal',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Workout — Running',
					'post_meta'  => array(
						'_outpost_oura_activity'   => 'running',
						'_outpost_oura_duration_s' => '1920',
						'_outpost_oura_distance_m' => '5200',
						'_outpost_oura_calories'   => '478',
					),
				),
			),
			'oura sleep'                      => array(
				'oura sleep',
				array(
					'id'         => 'oura-sleep-sid-1',
					'title'      => 'Sleep — 2026-05-04',
					'subtitle'   => '7.2 hours, score: 82',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Sleep — 2026-05-04',
					'post_meta'  => array(
						'_outpost_oura_sleep_day'     => '2026-05-04',
						'_outpost_oura_sleep_seconds' => '26040',
						'_outpost_oura_sleep_score'   => '82',
					),
				),
			),
			'oura sleep, no day'              => array(
				'oura sleep, no day',
				array(
					'id'         => 'oura-sleep-sid-2',
					'title'      => 'Sleep — recent',
					'subtitle'   => '7.2 hours',
					'fetched_at' => '2026-05-03',
					'post_title' => 'Sleep — recent',
					'post_meta'  => array(
						'_outpost_oura_sleep_day'     => '',
						'_outpost_oura_sleep_seconds' => '26040',
						'_outpost_oura_sleep_score'   => '0',
					),
				),
			),
			'oura sleep, top-level score'     => array(
				'oura sleep, top-level score',
				array(
					'id'         => 'oura-sleep-sid-3',
					'title'      => 'Sleep — 2026-05-04',
					'subtitle'   => '7.2 hours, score: 91',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Sleep — 2026-05-04',
					'post_meta'  => array(
						'_outpost_oura_sleep_day'     => '2026-05-04',
						'_outpost_oura_sleep_seconds' => '26040',
						'_outpost_oura_sleep_score'   => '91',
					),
				),
			),
			'whoop cycle'                     => array(
				'whoop cycle',
				array(
					'id'         => 'whoop-cycle-93845',
					'title'      => 'Cycle — Strain 14.7/21',
					'subtitle'   => '2026-05-04',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Cycle — Strain 14.7/21',
					'post_meta'  => array(
						'_outpost_whoop_cycle_id' => '93845',
						'_outpost_whoop_strain'   => '14.7',
					),
				),
			),
			'whoop cycle, top-level score'    => array(
				'whoop cycle, top-level score',
				array(
					'id'         => 'whoop-cycle-93845',
					'title'      => 'Cycle — Strain 18.2/21',
					'subtitle'   => '2026-05-04',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Cycle — Strain 18.2/21',
					'post_meta'  => array(
						'_outpost_whoop_cycle_id' => '93845',
						'_outpost_whoop_strain'   => '18.2',
					),
				),
			),
			'whoop recovery'                  => array(
				'whoop recovery',
				array(
					'id'         => 'whoop-recovery-93845',
					'title'      => 'Recovery — 2026-05-04, 78%',
					'subtitle'   => '2026-05-04',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Recovery — 2026-05-04, 78%',
					'post_meta'  => array(
						'_outpost_whoop_recovery_score' => '78',
						'_outpost_whoop_cycle_id'       => '93845',
					),
				),
			),
			'whoop recovery, top-level score' => array(
				'whoop recovery, top-level score',
				array(
					'id'         => 'whoop-recovery-93845',
					'title'      => 'Recovery — 2026-05-04, 61%',
					'subtitle'   => '2026-05-04',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Recovery — 2026-05-04, 61%',
					'post_meta'  => array(
						'_outpost_whoop_recovery_score' => '61',
						'_outpost_whoop_cycle_id'       => '93845',
					),
				),
			),
			'polar exercise'                  => array(
				'polar exercise',
				array(
					'id'         => 'polar-exercise-1937529874',
					'title'      => 'Training — Running, 5.2 km',
					'subtitle'   => '2026-05-04',
					'fetched_at' => '2026-05-04',
					'post_title' => 'Training — Running',
					'post_meta'  => array(
						'_outpost_polar_exercise_id' => '1937529874',
						'_outpost_polar_sport'       => 'Running',
						'_outpost_polar_distance_m'  => '5200',
						'_outpost_polar_duration'    => 'PT32M0S',
					),
				),
			),
		);
	}

	// ---------- Helpers ----------

	/**
	 * One well-formed record per mapper, in the provider's own shape.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function records(): array {
		return array(
			'oura workout'                    => array(
				'id'             => 'wid-1',
				'activity'       => 'running',
				'distance'       => 5200.0,
				'calories'       => 478.0,
				'start_datetime' => '2026-05-04T07:30:00+00:00',
				'end_datetime'   => '2026-05-04T08:02:00+00:00',
			),
			'oura sleep'                      => array(
				'id'                   => 'sid-1',
				'day'                  => '2026-05-04',
				'total_sleep_duration' => 26040,
				'bedtime_start'        => '2026-05-03T22:45:00+00:00',
				'readiness'            => array( 'score' => 82 ),
			),
			'oura sleep, no day'              => array(
				'id'                   => 'sid-2',
				'total_sleep_duration' => 26040,
				'bedtime_start'        => '2026-05-03T22:45:00+00:00',
			),
			'oura sleep, top-level score'     => array(
				'id'                   => 'sid-3',
				'day'                  => '2026-05-04',
				'total_sleep_duration' => 26040,
				'score'                => 91,
			),
			'whoop cycle'                     => array(
				'id'    => 93845,
				'start' => '2026-05-04T00:00:00.000Z',
				'score' => array( 'strain' => 14.7 ),
			),
			'whoop cycle, top-level score'    => array(
				'id'     => 93845,
				'start'  => '2026-05-04T00:00:00.000Z',
				'strain' => 18.2,
			),
			'whoop recovery'                  => array(
				'cycle_id'   => 93845,
				'created_at' => '2026-05-04T07:30:00.000Z',
				'score'      => array( 'recovery_score' => 78.0 ),
			),
			'whoop recovery, top-level score' => array(
				'cycle_id'       => 93845,
				'created_at'     => '2026-05-04T07:30:00.000Z',
				'recovery_score' => 61,
			),
			'polar exercise'                  => array(
				'id'         => 1937529874,
				'sport'      => 'RUNNING',
				'start-time' => '2026-05-04T07:30:00.000Z',
				'distance'   => 5200.0,
				'duration'   => 'PT32M0S',
			),
		);
	}

	/**
	 * Run the public mapper a key of self::records() names.
	 *
	 * @param array<string,mixed> $record Provider record.
	 * @return array<string,mixed>
	 */
	private static function map( string $mapper, array $record ): array {
		switch ( $mapper ) {
			case 'oura workout':
				return Outpost_Fetch_Recent_Oura::map_workout_item( $record );
			case 'oura sleep':
			case 'oura sleep, no day':
			case 'oura sleep, top-level score':
				return Outpost_Fetch_Recent_Oura::map_sleep_item( $record );
			case 'whoop cycle':
			case 'whoop cycle, top-level score':
				return Outpost_Fetch_Recent_Whoop::map_cycle_item( $record );
			case 'whoop recovery':
			case 'whoop recovery, top-level score':
				return Outpost_Fetch_Recent_Whoop::map_recovery_item( $record );
			case 'polar exercise':
				return Outpost_Fetch_Recent_Polar::map_exercise_item( $record, self::POLAR_BASE . '/txn-1/exercises/ex-1' );
		}
		throw new InvalidArgumentException( 'Unknown provider test fixture.' );
	}

	/**
	 * The record with one field replaced.
	 *
	 * @param array<string,mixed> $record Provider record.
	 * @param mixed               $value  Replacement value.
	 * @return array<string,mixed>
	 */
	private static function with( array $record, string $field, $value ): array {
		if ( ! str_contains( $field, '.' ) ) {
			$record[ $field ] = $value;
			return $record;
		}
		list( $parent, $child )      = explode( '.', $field, 2 );
		$record[ $parent ][ $child ] = $value;
		return $record;
	}

	/**
	 * The record with one field removed.
	 *
	 * @param array<string,mixed> $record Provider record.
	 * @return array<string,mixed>
	 */
	private static function without( array $record, string $field ): array {
		if ( ! str_contains( $field, '.' ) ) {
			unset( $record[ $field ] );
			return $record;
		}
		list( $parent, $child ) = explode( '.', $field, 2 );
		unset( $record[ $parent ][ $child ] );
		return $record;
	}

	private static function reset_resolvers(): void {
		Outpost_Fetch_Recent_Oura::set_http_resolver_for_tests( null );
		Outpost_Fetch_Recent_Whoop::set_http_resolver_for_tests( null );
		Outpost_Fetch_Recent_Polar::set_http_resolver_for_tests( null );
	}

	/**
	 * Stand in for a site where Post Kinds registered its card blocks: the
	 * block registry answers yes for every block name. The `kind` taxonomy
	 * isn't there, so no terms go in, and the site timezone is UTC.
	 *
	 * The alias class outlives the test, so every caller runs in its own
	 * process.
	 */
	private function register_post_kinds_cards(): void {
		$registry = \Mockery::mock( 'alias:WP_Block_Type_Registry' );
		$registry->shouldReceive( 'get_instance->is_registered' )->andReturn( true );
		WP_Mock::userFunction( 'get_taxonomy' )->andReturn( false );
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Store a token for the test user the way the credentials store reads
	 * it back: encrypted, in user meta.
	 */
	private function stub_credentials( string $provider ): void {
		$this->encryption_key = base64_encode( random_bytes( 32 ) );
		$envelope             = \Outpost_Encryption::encrypt( wp_json_encode( array( 'access_token' => 'fixture-token' ) ) );
		WP_Mock::userFunction( 'get_user_meta' )->andReturnUsing(
			static function ( $uid, $key ) use ( $provider, $envelope ) {
				return self::USER === $uid && 'outpost_creds_' . $provider === $key ? $envelope : '';
			}
		);
	}
}
