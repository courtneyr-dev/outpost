<?php
/**
 * R-11: Outpost_Provider_Record returns a provider field only when its JSON
 * type fits the field, and null otherwise.
 *
 * The fetch-recent mappers used to cast whatever json_decode() handed them:
 * an array became the text "Array", a boolean became 1, and strtotime() read
 * "tomorrow" as a date. Each reader here returns null for those, and the
 * mappers treat null as a missing field (FetchRecentPayloadTypesTest).
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use Outpost_Provider_Record;
use PHPUnit\Framework\TestCase;

final class ProviderRecordTest extends TestCase {

	// ---------- id() ----------

	/**
	 * @dataProvider ids_kept
	 *
	 * @param mixed  $value    Decoded JSON value.
	 * @param string $expected The id as text.
	 */
	public function test_id_keeps_a_string_or_a_whole_number( $value, string $expected ): void {
		$this->assertSame( $expected, Outpost_Provider_Record::id( array( 'id' => $value ), 'id' ) );
	}

	/**
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function ids_kept(): array {
		return array(
			'a string'                      => array( 'wid-1', 'wid-1' ),
			'a UUID'                        => array( '8f9a5221-639e-4a85-81cb-4065ef23f979', '8f9a5221-639e-4a85-81cb-4065ef23f979' ),
			'a numeric string'              => array( '1937529874', '1937529874' ),
			'a numeric string past 64 bits' => array( '18446744073709551616', '18446744073709551616' ),
			'a zero-padded numeric string'  => array( '007', '007' ),
			'the string zero'               => array( '0', '0' ),
			'an integer'                    => array( 1937529874, '1937529874' ),
			'an integer past 2^53'          => array( 9007199254740993, '9007199254740993' ),
			'the largest integer'           => array( PHP_INT_MAX, (string) PHP_INT_MAX ),
			'zero'                          => array( 0, '0' ),
			'a negative integer'            => array( -7, '-7' ),
			'a whole float'                 => array( 93845.0, '93845' ),
			'a 15-digit whole float'        => array( 123456789012345.0, '123456789012345' ),
			'the largest exact whole float' => array( 9007199254740991.0, '9007199254740991' ),
		);
	}

	/**
	 * @dataProvider ids_refused
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_id_refuses_every_other_value( $value ): void {
		$this->assertNull( Outpost_Provider_Record::id( array( 'id' => $value ), 'id' ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function ids_refused(): array {
		return array(
			'null'                      => array( null ),
			'an empty string'           => array( '' ),
			'true'                      => array( true ),
			'false'                     => array( false ),
			'an empty list'             => array( array() ),
			'a list'                    => array( array( 'a', 'b' ) ),
			'an object'                 => array( array( 'value' => 'wid-1' ) ),
			'a fraction'                => array( 12.5 ),
			'a negative fraction'       => array( -0.5 ),
			'a float one past 2^53 - 1' => array( 9007199254740992.0 ),
			'a float past any integer'  => array( 1.0E+30 ),
			'INF'                       => array( INF ),
			'-INF'                      => array( -INF ),
			'NAN'                       => array( NAN ),
		);
	}

	/**
	 * The ids as json_decode() delivers them: a number that fits an integer
	 * stays exact, and a quoted number stays as written at any length.
	 */
	public function test_id_reads_decoded_json_numbers_exactly(): void {
		$record = json_decode( '{"plain":1937529874,"long":9007199254740993,"quoted":"18446744073709551616","float":93845.0}', true );

		$this->assertSame( '1937529874', Outpost_Provider_Record::id( $record, 'plain' ) );
		$this->assertSame( '9007199254740993', Outpost_Provider_Record::id( $record, 'long' ) );
		$this->assertSame( '18446744073709551616', Outpost_Provider_Record::id( $record, 'quoted' ) );
		$this->assertSame( '93845', Outpost_Provider_Record::id( $record, 'float' ) );
	}

	/**
	 * An unquoted number too long for an integer reaches PHP as a float that
	 * json_decode() has already rounded, so it is no longer the id sent.
	 */
	public function test_id_refuses_an_unquoted_json_number_too_long_for_an_integer(): void {
		$record = json_decode( '{"id":18446744073709551616}', true );

		$this->assertNull( Outpost_Provider_Record::id( $record, 'id' ) );
	}

	// ---------- text() ----------

	/**
	 * @dataProvider texts_kept
	 */
	public function test_text_keeps_a_string_as_sent( string $value ): void {
		$this->assertSame( $value, Outpost_Provider_Record::text( array( 'sport' => $value ), 'sport' ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function texts_kept(): array {
		return array(
			'a word'           => array( 'running' ),
			'an empty string'  => array( '' ),
			'digits'           => array( '42' ),
			'the word "Array"' => array( 'Array' ),
		);
	}

	/**
	 * @dataProvider texts_refused
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_text_refuses_every_other_type( $value ): void {
		$this->assertNull( Outpost_Provider_Record::text( array( 'sport' => $value ), 'sport' ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function texts_refused(): array {
		return array(
			'null'       => array( null ),
			'an integer' => array( 42 ),
			'a float'    => array( 4.2 ),
			'true'       => array( true ),
			'false'      => array( false ),
			'a list'     => array( array( 'running' ) ),
			'an object'  => array( array( 'name' => 'running' ) ),
		);
	}

	// ---------- number() ----------

	/**
	 * @dataProvider numbers_kept
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_number_keeps_a_number_or_a_numeric_string( $value, float $expected ): void {
		$this->assertSame( $expected, Outpost_Provider_Record::number( array( 'distance' => $value ), 'distance' ) );
	}

	/**
	 * @return array<string,array{0:mixed,1:float}>
	 */
	public static function numbers_kept(): array {
		return array(
			'an integer'                    => array( 5200, 5200.0 ),
			'a float'                       => array( 14.7, 14.7 ),
			'zero'                          => array( 0, 0.0 ),
			'a negative float'              => array( -3.5, -3.5 ),
			'a numeric string'              => array( '5200', 5200.0 ),
			'a decimal string'              => array( '14.7', 14.7 ),
			'an exponent string'            => array( '5.2e3', 5200.0 ),
			'the largest exact whole value' => array( 9007199254740991, 9007199254740991.0 ),
		);
	}

	/**
	 * @dataProvider numbers_refused
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_number_refuses_every_other_value( $value ): void {
		$this->assertNull( Outpost_Provider_Record::number( array( 'distance' => $value ), 'distance' ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function numbers_refused(): array {
		return array(
			'null'                      => array( null ),
			'true'                      => array( true ),
			'false'                     => array( false ),
			'an empty list'             => array( array() ),
			'a list'                    => array( array( 5200 ) ),
			'an object'                 => array( array( 'value' => 5200 ) ),
			'an empty string'           => array( '' ),
			'a word'                    => array( 'fast' ),
			'a number with a unit'      => array( '5.2km' ),
			'INF'                       => array( INF ),
			'-INF'                      => array( -INF ),
			'NAN'                       => array( NAN ),
			'an integer past 2^53 - 1'  => array( 9007199254740993 ),
			'a float past any integer'  => array( 1.0E+30 ),
			'a string past any integer' => array( '1e30' ),
		);
	}

	// ---------- day() ----------

	/**
	 * @dataProvider days_kept
	 */
	public function test_day_keeps_a_real_calendar_day( string $value ): void {
		$this->assertSame( $value, Outpost_Provider_Record::day( array( 'day' => $value ), 'day' ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function days_kept(): array {
		return array(
			'a day'                  => array( '2026-05-04' ),
			'a leap day'             => array( '2024-02-29' ),
			'the last day of a year' => array( '2026-12-31' ),
		);
	}

	/**
	 * @dataProvider days_refused
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_day_refuses_every_other_value( $value ): void {
		$this->assertNull( Outpost_Provider_Record::day( array( 'day' => $value ), 'day' ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function days_refused(): array {
		return array(
			'null'                         => array( null ),
			'an empty string'              => array( '' ),
			'the 30th of February'         => array( '2026-02-30' ),
			'a leap day in a common year'  => array( '2025-02-29' ),
			'the 31st of April'            => array( '2026-04-31' ),
			'month 13'                     => array( '2026-13-01' ),
			'month 0'                      => array( '2026-00-10' ),
			'one-digit month and day'      => array( '2026-5-4' ),
			'a two-digit year'             => array( '26-05-04' ),
			'slashes'                      => array( '2026/05/04' ),
			'no separators'                => array( '20260504' ),
			'a date and time'              => array( '2026-05-04T22:00:00+00:00' ),
			'a trailing space'             => array( '2026-05-04 ' ),
			'a trailing newline'           => array( "2026-05-04\n" ),
			'the word tomorrow'            => array( 'tomorrow' ),
			'an integer that reads as one' => array( 20260504 ),
			'a Unix timestamp'             => array( 1777879800 ),
			'true'                         => array( true ),
			'a list holding a day'         => array( array( '2026-05-04' ) ),
		);
	}

	// ---------- date_time() ----------

	/**
	 * @dataProvider date_times_kept
	 */
	public function test_date_time_keeps_an_iso_8601_value_as_sent( string $value ): void {
		$this->assertSame( $value, Outpost_Provider_Record::date_time( array( 'start' => $value ), 'start' ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function date_times_kept(): array {
		return array(
			'Oura: an offset'              => array( '2026-05-04T07:30:00+00:00' ),
			'WHOOP: a fraction and Z'      => array( '2026-11-11T22:04:51.000Z' ),
			'Polar: a fraction, no offset' => array( '2026-05-04T07:30:00.000' ),
			'a negative offset'            => array( '2026-05-04T07:30:00-08:00' ),
			'an offset without a colon'    => array( '2026-05-04T07:30:00+0530' ),
			'a space for the T'            => array( '2026-05-04 07:30:00' ),
			'no seconds'                   => array( '2026-05-04T07:30' ),
			'a day alone'                  => array( '2026-05-04' ),
			'a leap day'                   => array( '2024-02-29T12:00:00Z' ),
			'the last second of a year'    => array( '2026-12-31T23:59:59Z' ),
		);
	}

	/**
	 * @dataProvider date_times_refused
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public function test_date_time_refuses_every_other_value( $value ): void {
		$this->assertNull( Outpost_Provider_Record::date_time( array( 'start' => $value ), 'start' ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function date_times_refused(): array {
		return array(
			'null'                        => array( null ),
			'an empty string'             => array( '' ),
			'the word tomorrow'           => array( 'tomorrow' ),
			'the word now'                => array( 'now' ),
			'a relative phrase'           => array( 'next monday' ),
			'the 30th of February'        => array( '2026-02-30T07:30:00+00:00' ),
			'a leap day in a common year' => array( '2025-02-29T12:00:00Z' ),
			'month 13'                    => array( '2026-13-01T00:00:00Z' ),
			'year 0'                      => array( '0000-01-01T00:00:00Z' ),
			'hour 24'                     => array( '2026-05-04T24:00:00Z' ),
			'hour 25'                     => array( '2026-05-04T25:00:00+00:00' ),
			'minute 60'                   => array( '2026-05-04T07:60:00Z' ),
			'second 60'                   => array( '2026-05-04T07:30:60Z' ),
			'offset hour 24'              => array( '2026-05-04T07:30:00+24:00' ),
			'offset minute 60'            => array( '2026-05-04T07:30:00+05:60' ),
			'a zone name'                 => array( '2026-05-04T07:30:00 UTC' ),
			'text after the value'        => array( '2026-05-04T07:30:00Z or so' ),
			'a leading space'             => array( ' 2026-05-04T07:30:00Z' ),
			'a trailing newline'          => array( "2026-05-04T07:30:00Z\n" ),
			'no separators'               => array( '20260504T073000Z' ),
			'a one-digit hour'            => array( '2026-05-04T7:30:00Z' ),
			'a written-out date'          => array( 'May 4, 2026' ),
			'slashes'                     => array( '05/04/2026' ),
			'a Unix timestamp as text'    => array( '1777879800' ),
			'a Unix timestamp'            => array( 1777879800 ),
			'a float'                     => array( 1777879800.5 ),
			'true'                        => array( true ),
			'false'                       => array( false ),
			'a list holding a value'      => array( array( '2026-05-04T07:30:00Z' ) ),
		);
	}

	// ---------- every reader ----------

	/**
	 * A field the record doesn't have reads the same as one of the wrong type.
	 */
	public function test_a_missing_field_is_null_in_every_reader(): void {
		$record = array( 'other' => 'wid-1' );

		$this->assertNull( Outpost_Provider_Record::id( $record, 'id' ) );
		$this->assertNull( Outpost_Provider_Record::text( $record, 'sport' ) );
		$this->assertNull( Outpost_Provider_Record::number( $record, 'distance' ) );
		$this->assertNull( Outpost_Provider_Record::day( $record, 'day' ) );
		$this->assertNull( Outpost_Provider_Record::date_time( $record, 'start' ) );
	}
}
