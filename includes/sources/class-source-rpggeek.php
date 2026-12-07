<?php
/**
 * Outpost_Source_Rpggeek
 *
 * RPGGeek item pages. A share opens the wish picker; Post Kinds for
 * IndieWeb names the ID `rpggeek:rpgitem:{id}`, never a board game.
 *
 * URL forms claimed, as Post Kinds reads them:
 *
 *   - https://rpggeek.com/rpgitem/{id}/{slug}
 *   - https://boardgamegeek.com/rpgitem/{id}/{slug} (the Geek sites share item IDs)
 *
 * Other RPGGeek pages, and every URL without Post Kinds, fall through to
 * Source_Unknown.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Source_Rpggeek extends Outpost_Source_Game_Base {

	public const ID = 'rpggeek';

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
		return __( 'RPGGeek', 'outpost-mobile-publishing' );
	}

	/**
	 * @return string[]
	 */
	protected function claimed_hosts(): array {
		return array( 'rpggeek.com', 'www.rpggeek.com', 'boardgamegeek.com', 'www.boardgamegeek.com' );
	}

	/**
	 * @return string[]
	 */
	protected function claimed_types(): array {
		return array( 'rpggeek:rpgitem' );
	}
}
