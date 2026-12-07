<?php
/**
 * Test doubles for the Post Kinds for IndieWeb classes the play-session
 * route calls: \PKIW\Game_Ref, \PKIW\Play_Session and
 * \PKIW\Integrations\Games_Collector (post-kinds-for-indieweb `f7ac7f78`).
 *
 * Each double answers from a fixed table of the Games Collector contract's
 * synthetic fixtures (IDs from 9000001), so the tests show which values
 * Outpost takes from Post Kinds unchanged. None of it copies Post Kinds'
 * parsing. Load it only inside a separate PHPUnit process, so the rest of
 * the suite keeps running without these classes, as it does on an older
 * Post Kinds.
 *
 * @package Outpost\Tests
 */

declare(strict_types=1);

namespace PKIW {

	final class Game_Ref {

		public const META_KEY       = '_pkiw_game_ref';
		public const CATALOG_PLUGIN = 'games-collector';

		/** @var array<string, array{provider: string, type: string, id: string}> URL => ID triple. */
		private const IDS = array(
			'https://boardgamegeek.com/boardgame/9000001' => array(
				'provider' => 'bgg',
				'type'     => 'boardgame',
				'id'       => '9000001',
			),
			'https://boardgamegeek.com/boardgame/9000002' => array(
				'provider' => 'bgg',
				'type'     => 'boardgame',
				'id'       => '9000002',
			),
		);

		/** @var list<mixed> Every input normalize_id() received. */
		public static array $normalized = array();

		public static function normalize_id( mixed $input ): ?array {
			self::$normalized[] = $input;
			return is_string( $input ) ? ( self::IDS[ $input ] ?? null ) : null;
		}

		public static function citation_url( array $id ): string {
			return 'bgg' === ( $id['provider'] ?? '' ) ? 'https://boardgamegeek.com/' . $id['type'] . '/' . $id['id'] : '';
		}
	}

	final class Play_Session {

		public const PLAYERS_KEY = '_pkiw_play_players';
	}
}

namespace PKIW\Integrations {

	final class Games_Collector {

		/** Published, password-free records (FX-C1 to FX-C3). FX-C4 to FX-C6 aren't readable. */
		private const READABLE = array( 9000101, 9000102, 9000103 );

		/** @var list<int> Every post ID readable_record() received. */
		public static array $asked = array();

		public static function readable_record( int $post_id ): ?\WP_Post {
			self::$asked[] = $post_id;
			if ( ! in_array( $post_id, self::READABLE, true ) ) {
				return null;
			}
			return new \WP_Post(
				array(
					'ID'          => $post_id,
					'post_type'   => 'gc_game',
					'post_status' => 'publish',
				)
			);
		}
	}
}
