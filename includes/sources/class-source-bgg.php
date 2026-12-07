<?php
/**
 * Outpost_Source_Bgg
 *
 * BoardGameGeek board game and expansion pages. A share opens the wish
 * picker; Post Kinds for IndieWeb names the ID (`bgg:boardgame:{id}` or
 * `bgg:boardgameexpansion:{id}`).
 *
 * URL forms claimed, as Post Kinds reads them:
 *
 *   - https://boardgamegeek.com/boardgame/{id}/{slug}
 *   - https://boardgamegeek.com/boardgameexpansion/{id}/{slug}
 *
 * An `rpgitem` page on boardgamegeek.com is an RPGGeek item and belongs to
 * Outpost_Source_Rpggeek. Version pages, browse pages, user pages, and
 * every URL without Post Kinds fall through to Source_Unknown.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Source_Bgg extends Outpost_Source_Game_Base {

	public const ID = 'bgg';

	/**
	 * @return string
	 */
	protected function source_id(): string {
		return self::ID;
	}

	/**
	 * @return string
	 */
	protected function source_label(): string {
		return __( 'BoardGameGeek', 'outpost-mobile-publishing' );
	}

	/**
	 * @return string[]
	 */
	protected function claimed_hosts(): array {
		return array( 'boardgamegeek.com', 'www.boardgamegeek.com' );
	}

	/**
	 * @return string[]
	 */
	protected function claimed_types(): array {
		return array( 'bgg:boardgame', 'bgg:boardgameexpansion' );
	}
}
