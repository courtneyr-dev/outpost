<?php
/**
 * Outpost_Provider_Record.
 *
 * Reads one field from a decoded provider JSON record for the fetch-recent
 * providers (Oura, WHOOP, Polar). json_decode() hands back whatever type
 * the provider sent, and a PHP cast makes something out of any of them:
 * (string) of an array is the text "Array", (float) of a non-empty array
 * is 1, and (string) of true is "1". Each reader here returns the value
 * only when its type fits the field and null otherwise, so a caller treats
 * a wrong-typed field exactly as it treats a missing one and nothing is
 * made up (R-11).
 *
 * @package Outpost
 * @since   1.1.4
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Provider_Record {

	/**
	 * Largest whole number a float holds exactly (2^53 - 1).
	 */
	private const MAX_EXACT_WHOLE = 9007199254740991;

	/**
	 * A date, then optionally a time: T or a space, HH:MM, seconds, a
	 * fraction, and Z or a UTC offset. Groups: year, month, day, hour,
	 * minute, second, offset hour, offset minute.
	 */
	private const DATE_TIME_PATTERN = '/\A(\d{4})-(\d{2})-(\d{2})(?:[Tt ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?(?:[Zz]|[+-](\d{2})(?::?(\d{2}))?)?)?\z/';

	/**
	 * An identifier: a non-empty string as sent, or a whole number as its
	 * decimal digits. A string keeps every character, so a numeric id too
	 * long for an integer stays exact.
	 *
	 * Null for anything else: an empty string, a boolean, an array, null,
	 * and a float with a fraction or past 2^53 - 1, which json_decode()
	 * has already rounded.
	 *
	 * @since 1.1.4
	 *
	 * @param array<string,mixed> $record Decoded provider record.
	 * @param string              $key    Field name.
	 */
	public static function id( array $record, string $key ): ?string {
		$value = $record[ $key ] ?? null;
		if ( is_string( $value ) ) {
			return '' !== $value ? $value : null;
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value && abs( $value ) <= self::MAX_EXACT_WHOLE ) {
			return sprintf( '%.0F', $value );
		}
		return null;
	}

	/**
	 * Text: a string as sent, the empty string included. Null for every
	 * other type.
	 *
	 * @since 1.1.4
	 *
	 * @param array<string,mixed> $record Decoded provider record.
	 * @param string              $key    Field name.
	 */
	public static function text( array $record, string $key ): ?string {
		$value = $record[ $key ] ?? null;
		return is_string( $value ) ? $value : null;
	}

	/**
	 * A measurement: an integer, a float, or a numeric string, as a float.
	 *
	 * Null for anything else, for INF and NAN, and for a number past the
	 * largest whole number that both a float and an integer hold exactly,
	 * so a caller's rounding and (int) casts stay exact.
	 *
	 * @since 1.1.4
	 *
	 * @param array<string,mixed> $record Decoded provider record.
	 * @param string              $key    Field name.
	 */
	public static function number( array $record, string $key ): ?float {
		$value = $record[ $key ] ?? null;
		if ( is_string( $value ) && is_numeric( $value ) ) {
			$value = (float) $value;
		}
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$number = (float) $value;
		if ( ! is_finite( $number ) || abs( $number ) > min( PHP_INT_MAX, self::MAX_EXACT_WHOLE ) ) {
			return null;
		}
		return $number;
	}

	/**
	 * A calendar day: a string that is exactly YYYY-MM-DD and names a real
	 * day, as sent. Null otherwise, so 2026-02-30 is not a day.
	 *
	 * @since 1.1.4
	 *
	 * @param array<string,mixed> $record Decoded provider record.
	 * @param string              $key    Field name.
	 */
	public static function day( array $record, string $key ): ?string {
		$value = $record[ $key ] ?? null;
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : null;
	}

	/**
	 * A date and time: a string in the ISO 8601 form the providers send
	 * that names a real day and time, as sent.
	 *
	 * Null otherwise. strtotime() alone is not the test: it also reads
	 * "tomorrow", and it rolls 2026-02-30 forward into March, either of
	 * which would put a date on a record that the provider never sent.
	 * Hour 24 and second 60 are refused for the same reason.
	 *
	 * @since 1.1.4
	 *
	 * @param array<string,mixed> $record Decoded provider record.
	 * @param string              $key    Field name.
	 */
	public static function date_time( array $record, string $key ): ?string {
		$value = $record[ $key ] ?? null;
		if ( ! is_string( $value ) || 1 !== preg_match( self::DATE_TIME_PATTERN, $value, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		// A part the value leaves out is null here and reads as 0.
		$limits = array(
			4 => 23, // Hour.
			5 => 59, // Minute.
			6 => 59, // Second.
			7 => 23, // Offset hour.
			8 => 59, // Offset minute.
		);
		foreach ( $limits as $group => $limit ) {
			if ( (int) $m[ $group ] > $limit ) {
				return null;
			}
		}
		return false !== strtotime( $value ) ? $value : null;
	}
}
