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

		// Game URL => the ID triple Post Kinds would return.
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
			'https://www.boardgamegeek.com/boardgame/9000001/harbor-lights' => array(
				'provider' => 'bgg',
				'type'     => 'boardgame',
				'id'       => '9000001',
			),
			'https://boardgamegeek.com/boardgameexpansion/9000003/harbor-lights-storm-season' => array(
				'provider' => 'bgg',
				'type'     => 'boardgameexpansion',
				'id'       => '9000003',
			),
			'https://rpggeek.com/rpgitem/9000005/lantern-wardens-core-rulebook' => array(
				'provider' => 'rpggeek',
				'type'     => 'rpgitem',
				'id'       => '9000005',
			),
			// The Geek sites share item IDs, so Post Kinds reads an rpgitem
			// page on boardgamegeek.com as an RPGGeek item.
			'https://boardgamegeek.com/rpgitem/9000005' => array(
				'provider' => 'rpggeek',
				'type'     => 'rpgitem',
				'id'       => '9000005',
			),
			// A BoardGameGeek version page: a known BGG type the share sources don't claim.
			'https://boardgamegeek.com/boardgameversion/9000006' => array(
				'provider' => 'bgg',
				'type'     => 'boardgameversion',
				'id'       => '9000006',
			),
		);

		// Every input normalize_id() received.
		public static array $normalized = array();

		public static function normalize_id( mixed $input ): ?array {
			self::$normalized[] = $input;
			return is_string( $input ) ? ( self::IDS[ $input ] ?? null ) : null;
		}

		public static function citation_url( array $id ): string {
			return match ( $id['provider'] ?? '' ) {
				'bgg'     => 'https://boardgamegeek.com/' . $id['type'] . '/' . $id['id'],
				'rpggeek' => 'https://rpggeek.com/rpgitem/' . $id['id'],
				default   => '',
			};
		}
	}

	final class Play_Session {

		public const PLAYERS_KEY = '_pkiw_play_players';
	}
}

namespace PKIW\Integrations {

	final class Games_Collector {

		/**
		 * Published, password-free records (FX-C1 to FX-C3), with the title and
		 * the untyped BGG ID the lookup row carries. FX-C1 and FX-C3 are copies
		 * of FX-W1 and FX-W2; FX-C2 names no ID. FX-C4 to FX-C6 aren't readable.
		 */
		private const READABLE = array(
			9000101 => array( 'Harbor Lights', '9000001' ),
			9000102 => array( 'Salt and Ink', '' ),
			9000103 => array( 'Harbor Lights', '9000002' ),
		);

		// Every post ID readable_record() received.
		public static array $asked = array();

		// Every title search() received.
		public static array $searched = array();

		public static function readable_record( int $post_id ): ?\WP_Post {
			self::$asked[] = $post_id;
			if ( ! isset( self::READABLE[ $post_id ] ) ) {
				return null;
			}
			return new \WP_Post(
				array(
					'ID'          => $post_id,
					'post_title'  => self::READABLE[ $post_id ][0],
					'post_type'   => 'gc_game',
					'post_status' => 'publish',
				)
			);
		}

		// The lookup rows Post Kinds returns for a title, one per record.
		public static function search( string $title ): array {
			self::$searched[] = $title;
			$rows = array();
			foreach ( self::READABLE as $post_id => $record ) {
				if ( $record[0] !== $title ) {
					continue;
				}
				$rows[] = array(
					'id'          => $post_id,
					'title'       => $record[0],
					'year'        => '',
					'type'        => '',
					'source'      => 'local',
					'provider'    => '' === $record[1] ? '' : 'bgg',
					'provider_id' => $record[1],
					'catalog'     => array(
						'plugin'  => 'games-collector',
						'post_id' => $post_id,
					),
				);
			}
			return $rows;
		}
	}
}
