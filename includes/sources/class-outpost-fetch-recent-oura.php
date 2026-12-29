<?php
/**
 * Outpost_Fetch_Recent_Oura (G11a-consumer).
 *
 * Registers Oura as a fetch-recent provider per PR #57's primitive.
 * Users connected to Oura (PR #45) can pick a recent workout or sleep
 * session from the composer sidebar.
 *
 * Fetch window: last 14 days from request time. Modal cap: 10 items
 * per open. Workouts and sleep are combined into a single list sorted
 * descending by start time.
 *
 * Membership-lapsed handling: Oura's API returns 403 with a body
 * containing "membership" when a previously-connected account no
 * longer has the active subscription required for v2 API access.
 * `api_get()` treats that, like every other non-2xx response, as no
 * data, so the picker shows an empty list. No reason code reaches the
 * modal (F-65).
 *
 * @package Outpost
 * @since   0.1.87
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Fetch_Recent_Oura {

	public const PROVIDER_ID = 'oura';

	private const API_BASE = 'https://api.ouraring.com/v2';

	private const FETCH_WINDOW_DAYS = 14;

	private const TIMEOUT_SECONDS = 10;

	/**
	 * Test seam: closure that returns the API response for a given path.
	 * When set, replaces the wp_remote_get call entirely.
	 *
	 * @var (callable(string,string):mixed)|null
	 */
	private static $http_resolver = null;

	/**
	 * Override the HTTP resolver for testing.
	 *
	 * @since 0.1.87
	 *
	 * @param (callable(string,string):mixed)|null $resolver Closure receiving (url, token) → array{status:int,body:array}.
	 */
	public static function set_http_resolver_for_tests( ?callable $resolver ): void {
		self::$http_resolver = $resolver;
	}

	/**
	 * Hook the provider into the registry.
	 *
	 * @since 0.1.87
	 */
	public static function register(): void {
		add_filter( 'outpost_fetch_recent_providers', array( __CLASS__, 'add_to_registry' ) );
	}

	/**
	 * Append the Oura provider to the registry.
	 *
	 * @since 0.1.87
	 *
	 * @param array<string,array<string,mixed>> $providers Existing providers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_to_registry( $providers ): array {
		if ( ! is_array( $providers ) ) {
			$providers = array();
		}
		$providers[ self::PROVIDER_ID ] = array(
			'label'          => __( 'Oura', 'outpost-mobile-publishing' ),
			'callback'       => array( __CLASS__, 'fetch_items' ),
			'capability'     => 'publish_posts',
			'oauth_provider' => self::PROVIDER_ID,
		);
		return $providers;
	}

	/**
	 * Resolve the canonical fetch-recent items for the current user. Reads
	 * the OAuth credentials, fetches recent workouts + sleep sessions in
	 * parallel-ish (sequential), maps to the canonical shape, sorts by
	 * start time descending, caps to count.
	 *
	 * @since 0.1.87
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

		$end_date   = gmdate( 'Y-m-d' );
		$start_date = gmdate( 'Y-m-d', time() - ( self::FETCH_WINDOW_DAYS * DAY_IN_SECONDS ) );

		$workouts = self::fetch_workouts( $token, $start_date, $end_date );
		$sleep    = self::fetch_sleep( $token, $start_date, $end_date );

		// Items carry only a date (F-44), so the newest-first order comes
		// from each record's start time, which stays in this function.
		$entries = array();
		foreach ( $workouts as $workout ) {
			$entries[] = array( self::sort_key( Outpost_Provider_Record::date_time( $workout, 'start_datetime' ) ?? '' ), self::map_workout_item( $workout ) );
		}
		foreach ( $sleep as $night ) {
			$entries[] = array( self::sort_key( Outpost_Provider_Record::date_time( $night, 'bedtime_start' ) ?? Outpost_Provider_Record::day( $night, 'day' ) ?? '' ), self::map_sleep_item( $night ) );
		}
		usort(
			$entries,
			static function ( array $a, array $b ): int {
				return $b[0] <=> $a[0];
			}
		);

		return array_slice( array_column( $entries, 1 ), 0, $count );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function fetch_workouts( string $token, string $start_date, string $end_date ): array {
		$response = self::api_get(
			'/usercollection/workout?start_date=' . $start_date . '&end_date=' . $end_date,
			$token
		);
		if ( ! is_array( $response ) || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
			return array();
		}
		return array_values( array_filter( $response['data'], 'is_array' ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function fetch_sleep( string $token, string $start_date, string $end_date ): array {
		$response = self::api_get(
			'/usercollection/sleep?start_date=' . $start_date . '&end_date=' . $end_date,
			$token
		);
		if ( ! is_array( $response ) || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
			return array();
		}
		return array_values( array_filter( $response['data'], 'is_array' ) );
	}

	/**
	 * @param array<string,mixed> $workout Oura workout v2 record.
	 * @return array<string,mixed>
	 */
	public static function map_workout_item( array $workout ): array {
		// A field of the wrong JSON type reads as absent (R-11).
		$activity_slug = Outpost_Provider_Record::text( $workout, 'activity' );
		$activity      = null !== $activity_slug ? ucfirst( str_replace( '_', ' ', $activity_slug ) ) : __( 'Workout', 'outpost-mobile-publishing' );
		$distance_m    = Outpost_Provider_Record::number( $workout, 'distance' ) ?? 0.0;
		$distance_km   = $distance_m > 0 ? round( $distance_m / 1000, 1 ) : 0.0;
		$kcal          = (int) round( Outpost_Provider_Record::number( $workout, 'calories' ) ?? 0.0 );
		$start_at      = Outpost_Provider_Record::date_time( $workout, 'start_datetime' ) ?? '';
		$duration_s    = self::seconds_between( $start_at, Outpost_Provider_Record::date_time( $workout, 'end_datetime' ) ?? '' );
		$duration_m    = $duration_s > 0 ? (int) round( $duration_s / 60 ) : 0;

		$title = $distance_km > 0
			? sprintf(
				/* translators: 1: activity name, 2: distance in km. */
				__( 'Workout — %1$s, %2$s km', 'outpost-mobile-publishing' ),
				$activity,
				(string) $distance_km
			)
			: sprintf(
				/* translators: %s: activity name. */
				__( 'Workout — %s', 'outpost-mobile-publishing' ),
				$activity
			);

		$subtitle_parts = array();
		if ( '' !== $start_at ) {
			$subtitle_parts[] = self::short_date( $start_at );
		}
		if ( $duration_m > 0 ) {
			$subtitle_parts[] = sprintf(
				/* translators: %d: duration in minutes. */
				__( '%d min', 'outpost-mobile-publishing' ),
				$duration_m
			);
		}
		if ( $kcal > 0 ) {
			$subtitle_parts[] = sprintf(
				/* translators: %d: calories. */
				__( '%d kcal', 'outpost-mobile-publishing' ),
				$kcal
			);
		}

		// The picker list shows the distance; the post shows it only when the
		// site turns on "Workout details in post text" (P4B-02).
		$post_title = Outpost_Settings::workout_details_in_text()
			? $title
			: sprintf(
				/* translators: %s: activity name. */
				__( 'Workout — %s', 'outpost-mobile-publishing' ),
				$activity
			);
		$content = '<p>' . esc_html( $post_title ) . '</p>';

		return array(
			'id'           => 'oura-workout-' . ( Outpost_Provider_Record::id( $workout, 'id' ) ?? wp_hash( 'outpost-fetch-recent|' . $start_at ) ),
			'title'        => $title,
			'subtitle'     => implode( ', ', $subtitle_parts ),
			'icon_url'     => null,
			// The date alone: the start time never leaves the server (F-44).
			'fetched_at'   => '' !== $start_at ? self::short_date( $start_at ) : gmdate( 'Y-m-d' ),
			'post_kind'    => 'workout',
			'post_payload' => array(
				'title'                  => $post_title,
				'content'                => $content,
				'post_meta'              => array(
					'_outpost_oura_activity'   => $activity_slug ?? '',
					'_outpost_oura_duration_s' => (string) $duration_s,
					'_outpost_oura_distance_m' => (string) $distance_m,
					'_outpost_oura_calories'   => (string) $kcal,
				),
				'syndication_source_url' => null,
			),
		);
	}

	/**
	 * @param array<string,mixed> $sleep Oura sleep v2 record.
	 * @return array<string,mixed>
	 */
	public static function map_sleep_item( array $sleep ): array {
		// A field of the wrong JSON type reads as absent (R-11). The score is
		// `readiness.score` when that is a number, else the top-level `score`.
		$day       = Outpost_Provider_Record::day( $sleep, 'day' ) ?? '';
		$total_s   = (int) ( Outpost_Provider_Record::number( $sleep, 'total_sleep_duration' ) ?? 0.0 );
		$readiness = isset( $sleep['readiness'] ) && is_array( $sleep['readiness'] ) ? $sleep['readiness'] : array();
		$score     = (int) ( Outpost_Provider_Record::number( $readiness, 'score' ) ?? Outpost_Provider_Record::number( $sleep, 'score' ) ?? 0.0 );
		$bedtime   = Outpost_Provider_Record::date_time( $sleep, 'bedtime_start' ) ?? '';

		$hours = $total_s > 0 ? round( $total_s / 3600, 1 ) : 0.0;

		$title = sprintf(
			/* translators: %s: date. */
			__( 'Sleep — %s', 'outpost-mobile-publishing' ),
			'' !== $day ? $day : __( 'recent', 'outpost-mobile-publishing' )
		);

		$subtitle_parts = array();
		if ( $hours > 0 ) {
			$subtitle_parts[] = sprintf(
				/* translators: %s: hours of sleep. */
				__( '%s hours', 'outpost-mobile-publishing' ),
				(string) $hours
			);
		}
		if ( $score > 0 ) {
			$subtitle_parts[] = sprintf(
				/* translators: %d: sleep score. */
				__( 'score: %d', 'outpost-mobile-publishing' ),
				$score
			);
		}

		$content = '<p>' . esc_html( $title ) . '</p>';

		return array(
			'id'           => 'oura-sleep-' . ( Outpost_Provider_Record::id( $sleep, 'id' ) ?? md5( $day ) ),
			'title'        => $title,
			'subtitle'     => implode( ', ', $subtitle_parts ),
			'icon_url'     => null,
			// The night's day, never the bedtime (F-44).
			'fetched_at'   => 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $day ) ? $day : ( '' !== $bedtime ? self::short_date( $bedtime ) : gmdate( 'Y-m-d' ) ),
			'post_kind'    => 'note',
			'post_payload' => array(
				'title'                  => $title,
				'content'                => $content,
				'post_meta'              => array(
					'_outpost_oura_sleep_day'     => $day,
					'_outpost_oura_sleep_seconds' => (string) $total_s,
					'_outpost_oura_sleep_score'   => (string) $score,
				),
				'syndication_source_url' => null,
			) + self::post_kinds_sleep_parts( $total_s, $bedtime ),
		);
	}

	/** Post Kinds' sleep card block. */
	private const SLEEP_CARD = 'post-kinds-indieweb/sleep-card';

	/**
	 * With Post Kinds' sleep card registered (#260): the card, the sleep
	 * kind term keyed by the taxonomy's REST base, and noon of the night as
	 * the post date. The picker inserts these instead of the paragraph.
	 *
	 * The bedtime only picks the night and never leaves the server: the
	 * card gets the duration alone, and the date is noon, the time Post
	 * Kinds gives every sleep post.
	 *
	 * @return array<string,mixed> Empty without Post Kinds.
	 */
	private static function post_kinds_sleep_parts( int $total_s, string $bedtime ): array {
		if ( ! Outpost_Post_Kinds_Adapter::has_card_block( self::SLEEP_CARD ) ) {
			return array();
		}
		$attributes = array();
		if ( $total_s > 0 ) {
			$attributes['durationMinutes'] = (int) round( $total_s / 60 );
		}
		$parts = array(
			'blocks' => array(
				array(
					'name'       => self::SLEEP_CARD,
					'attributes' => $attributes,
				),
			),
		);

		$terms = Outpost_Post_Kinds_Adapter::kind_terms( 'sleep' );
		if ( array() !== $terms ) {
			$parts['terms'] = $terms;
		}

		$night = self::night_of( $bedtime );
		if ( null !== $night ) {
			$parts['date'] = $night . 'T12:00:00';
		}
		return $parts;
	}

	/**
	 * The night a bedtime belongs to, as Y-m-d: the date twelve hours
	 * earlier in the site timezone, the rule Post Kinds files sleep by.
	 */
	private static function night_of( string $bedtime ): ?string {
		if ( '' === $bedtime ) {
			return null;
		}
		try {
			$at = new DateTimeImmutable( $bedtime );
		} catch ( Exception $e ) {
			return null;
		}
		return $at->setTimezone( wp_timezone() )->modify( '-12 hours' )->format( 'Y-m-d' );
	}

	/**
	 * GET helper for Oura's API.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function api_get( string $path, string $token ) {
		if ( null !== self::$http_resolver ) {
			return ( self::$http_resolver )( self::API_BASE . $path, $token );
		}
		$response = wp_remote_get(
			self::API_BASE . $path,
			Outpost_OAuth_Provider_Base::credential_request_args(
				array(
					'timeout' => self::TIMEOUT_SECONDS,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
					),
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		if ( $status < 200 || $status >= 300 ) {
			return null;
		}
		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	private static function seconds_between( string $start, string $end ): int {
		if ( '' === $start || '' === $end ) {
			return 0;
		}
		$start_ts = strtotime( $start );
		$end_ts   = strtotime( $end );
		if ( false === $start_ts || false === $end_ts ) {
			return 0;
		}
		return max( 0, $end_ts - $start_ts );
	}

	/**
	 * Unix time to sort by, 0 when the value doesn't parse. Never sent.
	 */
	private static function sort_key( string $iso ): int {
		$ts = '' !== $iso ? strtotime( $iso ) : false;
		return false === $ts ? 0 : $ts;
	}

	private static function short_date( string $iso ): string {
		$ts = strtotime( $iso );
		if ( false === $ts ) {
			return $iso;
		}
		return gmdate( 'Y-m-d', $ts );
	}
}
