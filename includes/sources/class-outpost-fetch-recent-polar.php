<?php
/**
 * Outpost_Fetch_Recent_Polar (G11c-consumer).
 *
 * Registers Polar Flow as a fetch-recent provider per PR #57's
 * primitive. Users connected to Polar (PR #50) can pick a recent
 * training session from the composer sidebar.
 *
 * THE TRANSACTION MODEL
 *
 * Polar's AccessLink API uses a "transaction" model that's
 * non-standard for fetch-recent flows:
 *
 *   1. POST /v3/users/{user-id}/exercise-transactions to start a
 *      transaction → returns transaction-id.
 *   2. GET  /v3/users/{user-id}/exercise-transactions/{txn-id}
 *      → returns the list of exercise URLs available in that
 *      transaction.
 *   3. Optional: GET each exercise URL for full detail.
 *   4. Normally a consumer would PUT the transaction to commit it,
 *      after which Polar removes those exercises from the next
 *      transaction's window. We DO NOT commit — the picker only
 *      reads, never consumes.
 *
 * Consequence: exercises that the user already viewed via this
 * picker will keep appearing in subsequent transaction windows up
 * to Polar's 24-hour caching ceiling. That's fine for a picker —
 * "I saw this option last time too" is acceptable; "this option
 * vanished because I happened to glance at it" would be worse.
 *
 * The 24-hour staleness ceiling is documented in the docs page so
 * users / admins know what they're seeing.
 *
 * `after_token_exchange()` from PR #50 already handled the user
 * registration step. The fetch-recent callback assumes the user is
 * registered. If registration failed silently, exercise calls return
 * 404 — surfaces as an empty list, modal renders "No recent items
 * available."
 *
 * @package Outpost
 * @since   0.1.89
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Fetch_Recent_Polar {

	public const PROVIDER_ID = 'polar';

	private const API_BASE = 'https://www.polaraccesslink.com/v3';

	private const TIMEOUT_SECONDS = 10;

	/**
	 * Max exercise URLs to inspect per transaction window. Keeps the
	 * total number of HTTP roundtrips bounded — exercise list +
	 * per-exercise GETs.
	 */
	private const MAX_EXERCISES_PER_FETCH = 25;

	/**
	 * @var (callable(string,string,string,?string):mixed)|null
	 */
	private static $http_resolver = null;

	/**
	 * Override the HTTP resolver for testing.
	 *
	 * @since 0.1.89
	 *
	 * @param (callable(string,string,string,?string):mixed)|null $resolver Closure receiving (method, url, token, ?body) → response array.
	 */
	public static function set_http_resolver_for_tests( ?callable $resolver ): void {
		self::$http_resolver = $resolver;
	}

	/**
	 * @since 0.1.89
	 */
	public static function register(): void {
		add_filter( 'outpost_fetch_recent_providers', array( __CLASS__, 'add_to_registry' ) );
	}

	/**
	 * @since 0.1.89
	 *
	 * @param array<string,array<string,mixed>> $providers Existing providers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_to_registry( $providers ): array {
		if ( ! is_array( $providers ) ) {
			$providers = array();
		}
		$providers[ self::PROVIDER_ID ] = array(
			'label'          => __( 'Polar Flow', 'outpost-mobile-publishing' ),
			'callback'       => array( __CLASS__, 'fetch_items' ),
			'capability'     => 'publish_posts',
			'oauth_provider' => self::PROVIDER_ID,
		);
		return $providers;
	}

	/**
	 * @since 0.1.89
	 *
	 * @param int $count Max items to return.
	 * @return array<int,array<string,mixed>>
	 */
	public static function fetch_items( int $count = 10 ): array {
		$count = max( 1, min( 50, $count ) );

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return array();
		}
		$creds = Outpost_Credentials_Store::get( self::PROVIDER_ID, $user_id );
		if ( ! is_array( $creds ) || empty( $creds['access_token'] ) ) {
			return array();
		}
		$token = (string) $creds['access_token'];

		// Step 1: POST to start a transaction. The Polar member-id is
		// the WP user_id (per PR #50's after_token_exchange registration).
		$txn = self::start_transaction( $token, $user_id );
		if ( null === $txn ) {
			return array();
		}

		// Step 2: GET the transaction to list exercise URLs.
		$exercise_urls = self::list_transaction_exercises( $token, $user_id, $txn );
		if ( empty( $exercise_urls ) ) {
			return array();
		}

		// Cap to MAX_EXERCISES_PER_FETCH. We'll then fetch each (capped
		// further at $count, which the caller enforces).
		$exercise_urls = array_slice( $exercise_urls, 0, self::MAX_EXERCISES_PER_FETCH );

		// Step 3: GET each exercise URL. For LIST display we deliberately
		// do NOT commit (PUT) the transaction — items remain in the
		// window for next time.
		// Items carry only a date (F-44), so the newest-first order comes
		// from each exercise's start time, which stays in this function.
		$entries = array();
		foreach ( $exercise_urls as $url ) {
			$exercise = self::fetch_exercise( $token, (string) $url );
			if ( null === $exercise ) {
				continue;
			}
			$start_time = Outpost_Provider_Record::date_time( $exercise, 'start-time' );
			$start      = null !== $start_time ? strtotime( $start_time ) : false;
			$entries[]  = array( false === $start ? 0 : $start, self::map_exercise_item( $exercise, (string) $url ) );
			if ( count( $entries ) >= $count ) {
				break;
			}
		}

		usort(
			$entries,
			static function ( array $a, array $b ): int {
				return $b[0] <=> $a[0];
			}
		);

		return array_column( $entries, 1 );
	}

	/**
	 * @return string|null Transaction id, or null on failure.
	 */
	public static function start_transaction( string $token, int $user_id ): ?string {
		$response = self::api_request(
			'POST',
			self::API_BASE . '/users/' . rawurlencode( (string) $user_id ) . '/exercise-transactions',
			$token,
			null
		);
		if ( ! is_array( $response ) ) {
			return null;
		}
		// Polar returns either a JSON body with `transaction-id` or a
		// Location header pointing to the transaction. We accept the
		// JSON path; integration tests that exercise the redirect-only
		// path can extend this method later. An id of the wrong JSON type
		// reads as absent, so no transaction is opened with it (R-11).
		$txn = Outpost_Provider_Record::id( $response, 'transaction-id' );
		if ( null !== $txn ) {
			return $txn;
		}
		// Some Polar revisions nest under a `transaction` key.
		if ( isset( $response['transaction'] ) && is_array( $response['transaction'] ) ) {
			return Outpost_Provider_Record::id( $response['transaction'], 'id' );
		}
		return null;
	}

	/**
	 * @return array<int,string> Exercise URLs.
	 */
	public static function list_transaction_exercises( string $token, int $user_id, string $txn ): array {
		$response = self::api_request(
			'GET',
			self::API_BASE . '/users/' . rawurlencode( (string) $user_id ) . '/exercise-transactions/' . rawurlencode( $txn ),
			$token,
			null
		);
		if ( ! is_array( $response ) ) {
			return array();
		}
		// Polar returns `{ "exercises": [ url, url, ... ] }` or
		// `{ "exercises": [ { "url": "..." }, ... ] }` depending on revision.
		$urls = array();
		if ( isset( $response['exercises'] ) && is_array( $response['exercises'] ) ) {
			foreach ( $response['exercises'] as $entry ) {
				$url = null;
				if ( is_string( $entry ) && '' !== $entry ) {
					$url = $entry;
				} elseif ( is_array( $entry ) && isset( $entry['url'] ) && is_string( $entry['url'] ) ) {
					$url = $entry['url'];
				}
				// The listing comes from the API response, so each URL is
				// bound to this transaction before the token goes near it.
				if ( null !== $url && self::is_permitted_exercise_url( $url, $user_id, $txn ) ) {
					$urls[] = $url;
				}
			}
		}
		return $urls;
	}

	/**
	 * Whether a listed exercise URL is one the stored token may be sent to
	 * (T10-S4-01, F-22): exactly
	 * https://www.polaraccesslink.com/v3/users/{user}/exercise-transactions/{txn}/exercises/{id}
	 * for the transaction this fetch opened, with no user info, port, query,
	 * fragment, or dot segments.
	 *
	 * @param string $url     URL from the transaction listing.
	 * @param int    $user_id Polar user segment the transaction was opened for.
	 * @param string $txn     Transaction id this fetch opened.
	 */
	public static function is_permitted_exercise_url( string $url, int $user_id, string $txn ): bool {
		$prefix = self::API_BASE . '/users/' . rawurlencode( (string) $user_id ) . '/exercise-transactions/' . rawurlencode( $txn ) . '/exercises/';
		if ( 0 !== strpos( $url, $prefix ) ) {
			return false;
		}
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', substr( $url, strlen( $prefix ) ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function fetch_exercise( string $token, string $url ): ?array {
		$response = self::api_request( 'GET', $url, $token, null );
		return is_array( $response ) ? $response : null;
	}

	/**
	 * @param array<string,mixed> $exercise Polar exercise record.
	 * @return array<string,mixed>
	 */
	public static function map_exercise_item( array $exercise, string $exercise_url ): array {
		// A field of the wrong JSON type reads as absent (R-11).
		$sport      = ucwords( strtolower( str_replace( '_', ' ', Outpost_Provider_Record::text( $exercise, 'sport' ) ?? '' ) ) );
		$start      = Outpost_Provider_Record::date_time( $exercise, 'start-time' ) ?? '';
		$distance_m = Outpost_Provider_Record::number( $exercise, 'distance' ) ?? 0.0;
		$duration   = Outpost_Provider_Record::text( $exercise, 'duration' ) ?? ''; // ISO 8601 duration "PT45M30S".
		$id         = Outpost_Provider_Record::id( $exercise, 'id' ) ?? md5( $exercise_url );

		$distance_km = $distance_m > 0 ? round( $distance_m / 1000, 1 ) : 0.0;

		if ( '' !== $sport && $distance_km > 0 ) {
			$title = sprintf(
				/* translators: 1: sport name, 2: distance in km. */
				__( 'Training — %1$s, %2$s km', 'outpost-mobile-publishing' ),
				$sport,
				(string) $distance_km
			);
		} elseif ( '' !== $sport ) {
			$duration_min = self::iso8601_duration_to_minutes( $duration );
			$title        = $duration_min > 0
				? sprintf(
					/* translators: 1: sport name, 2: duration in minutes. */
					__( 'Training — %1$s, %2$d min', 'outpost-mobile-publishing' ),
					$sport,
					$duration_min
				)
				: sprintf(
					/* translators: %s: sport name. */
					__( 'Training — %s', 'outpost-mobile-publishing' ),
					$sport
				);
		} else {
			$title = __( 'Training', 'outpost-mobile-publishing' );
		}

		// The picker list shows the details; the post shows them only when the
		// site turns on "Workout details in post text" (P4B-02).
		$post_title = $title;
		if ( '' !== $sport && ! Outpost_Settings::workout_details_in_text() ) {
			$post_title = sprintf(
				/* translators: %s: sport name. */
				__( 'Training — %s', 'outpost-mobile-publishing' ),
				$sport
			);
		}
		$content = '<p>' . esc_html( $post_title ) . '</p>';

		// The start time picks the date and never leaves the server, with
		// or without the exercise card (F-44).
		$post_meta = array(
			'_outpost_polar_exercise_id' => $id,
			'_outpost_polar_sport'       => $sport,
			'_outpost_polar_distance_m'  => (string) $distance_m,
			'_outpost_polar_duration'    => $duration,
		);
		$card      = self::post_kinds_exercise_parts( $sport, $distance_m, $duration );

		return array(
			'id'           => 'polar-exercise-' . $id,
			'title'        => $title,
			'subtitle'     => '' !== $start ? self::short_date( $start ) : '',
			'icon_url'     => null,
			'fetched_at'   => '' !== $start ? self::short_date( $start ) : gmdate( 'Y-m-d' ),
			'post_kind'    => 'workout',
			'post_payload' => array(
				'title'                  => $post_title,
				'content'                => $content,
				'post_meta'              => $post_meta,
				'syndication_source_url' => null,
			) + $card,
		);
	}

	/** Post Kinds' exercise card block. */
	private const EXERCISE_CARD = 'post-kinds-indieweb/exercise-card';

	/**
	 * With Post Kinds' exercise card registered (#259): the card holding the
	 * activity, distance and duration, and the exercise kind term. The
	 * picker inserts these instead of the paragraph.
	 *
	 * The card keeps distance and duration private until its author turns
	 * on showing details, and it has no field for start time, calories or
	 * heart rate, so none of those are sent.
	 *
	 * @return array<string,mixed> Empty without Post Kinds.
	 */
	private static function post_kinds_exercise_parts( string $sport, float $distance_m, string $duration ): array {
		if ( ! Outpost_Post_Kinds_Adapter::has_card_block( self::EXERCISE_CARD ) ) {
			return array();
		}
		$attributes = array();
		if ( '' !== $sport ) {
			$attributes['activity'] = $sport;
		}
		if ( $distance_m > 0 ) {
			$attributes['distance']     = round( $distance_m / 1000, 2 );
			$attributes['distanceUnit'] = 'km';
		}
		$seconds = self::iso8601_duration_to_seconds( $duration );
		if ( $seconds > 0 ) {
			$attributes['duration'] = self::seconds_to_iso8601_duration( $seconds );
		}
		$parts = array(
			'blocks' => array(
				array(
					'name'       => self::EXERCISE_CARD,
					'attributes' => $attributes,
				),
			),
		);
		$terms = Outpost_Post_Kinds_Adapter::kind_terms( 'exercise' );
		if ( array() !== $terms ) {
			$parts['terms'] = $terms;
		}
		return $parts;
	}

	/**
	 * Whole seconds in a Polar ISO 8601 duration, which can carry
	 * fractional seconds ("PT29M12.6S"). 0 when it isn't a duration.
	 */
	private static function iso8601_duration_to_seconds( string $duration ): int {
		if ( 1 !== preg_match( '/^PT(?:(\d+(?:\.\d+)?)H)?(?:(\d+(?:\.\d+)?)M)?(?:(\d+(?:\.\d+)?)S)?$/', $duration, $m ) ) {
			return 0;
		}
		// An unmatched group is '' or absent; both read as 0.
		return (int) round( (float) ( $m[1] ?? 0 ) * 3600 + (float) ( $m[2] ?? 0 ) * 60 + (float) ( $m[3] ?? 0 ) );
	}

	/**
	 * Whole seconds as an ISO 8601 duration with zero parts left out, the
	 * form Post Kinds' exercise card stores: 1752 is PT29M12S, 3600 is PT1H.
	 */
	private static function seconds_to_iso8601_duration( int $seconds ): string {
		$h   = intdiv( $seconds, 3600 );
		$m   = intdiv( $seconds % 3600, 60 );
		$s   = $seconds % 60;
		$out = 'PT';
		if ( $h > 0 ) {
			$out .= $h . 'H';
		}
		if ( $m > 0 ) {
			$out .= $m . 'M';
		}
		if ( $s > 0 ) {
			$out .= $s . 'S';
		}
		return $out;
	}

	/**
	 * Generic Polar API request. Returns parsed JSON array or null on
	 * any non-2xx status.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function api_request( string $method, string $url, string $token, ?string $body ) {
		// Backstop for the destination contract: the token only ever goes
		// to the AccessLink API base (T10-S4-01, F-22).
		if ( 0 !== strpos( $url, self::API_BASE . '/' ) ) {
			return null;
		}
		if ( null !== self::$http_resolver ) {
			return ( self::$http_resolver )( $method, $url, $token, $body );
		}
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT_SECONDS,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $body;
		}
		// A redirect would carry the Authorization header to wherever it
		// points; Polar's API answers directly, so follow none (F-54).
		$response = wp_remote_request( $url, Outpost_OAuth_Provider_Base::credential_request_args( $args ) );
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status        = (int) wp_remote_retrieve_response_code( $response );
		$response_body = (string) wp_remote_retrieve_body( $response );
		if ( $status < 200 || $status >= 300 ) {
			return null;
		}
		// Polar's POST /exercise-transactions returns 201 with the
		// transaction-id in the body; some revisions return 204 with
		// only a Location header. We only support the body case for
		// now (covers current production AccessLink behaviour).
		if ( '' === $response_body ) {
			return array();
		}
		$decoded = json_decode( $response_body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Parse an ISO 8601 duration string ("PT45M30S") into total minutes.
	 * Crude but sufficient for picker subtitles.
	 */
	private static function iso8601_duration_to_minutes( string $iso ): int {
		if ( '' === $iso || 0 !== strpos( $iso, 'PT' ) ) {
			return 0;
		}
		$total_seconds = 0;
		if ( preg_match( '/(\d+)H/', $iso, $m ) ) {
			$total_seconds += (int) $m[1] * 3600;
		}
		if ( preg_match( '/(\d+)M/', $iso, $m ) ) {
			$total_seconds += (int) $m[1] * 60;
		}
		if ( preg_match( '/(\d+(?:\.\d+)?)S/', $iso, $m ) ) {
			$total_seconds += (int) round( (float) $m[1] );
		}
		return (int) round( $total_seconds / 60 );
	}

	private static function short_date( string $iso ): string {
		if ( '' === $iso ) {
			return '';
		}
		$ts = strtotime( $iso );
		if ( false === $ts ) {
			return $iso;
		}
		return gmdate( 'Y-m-d', $ts );
	}
}
