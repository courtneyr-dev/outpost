<?php
/**
 * Outpost_Source_Game_Base
 *
 * Shared base for the share-target sources that name a tabletop game:
 * BoardGameGeek board games and expansions, and RPGGeek items. A shared
 * game page opens the wish picker (wish, acquisition or review), with Wish
 * selected because a wish claims nothing about ownership.
 *
 * Outpost parses no game URL itself. Post Kinds for IndieWeb owns game
 * identity: `\PKIW\Game_Ref::normalize_id()` turns the URL into a
 * namespaced `{provider, type, id}` triple and `citation_url()` gives the
 * page each ID cites. A source claims a URL only when Post Kinds answers
 * with one of the source's `provider:type` pairs, so without Post Kinds
 * every game URL falls through to Source_Unknown, as it did before these
 * sources existed.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Outpost_Source_Game_Base extends Outpost_Source_Base {

	/**
	 * Post Kinds for IndieWeb's game identity class.
	 */
	private const GAME_REF_CLASS = '\\PKIW\\Game_Ref';

	/**
	 * Stable source id.
	 *
	 * @return string
	 */
	abstract protected function source_id(): string;

	/**
	 * Translated source label.
	 *
	 * @return string
	 */
	abstract protected function source_label(): string;

	/**
	 * Hosts the source looks at, lowercase.
	 *
	 * @return string[]
	 */
	abstract protected function claimed_hosts(): array;

	/**
	 * `provider:type` pairs the source claims, as Post Kinds names them.
	 *
	 * @return string[]
	 */
	abstract protected function claimed_types(): array;

	/**
	 * @return array<string,mixed>
	 */
	public function capabilities(): array {
		$caps     = array(
			'id'               => $this->source_id(),
			'label'            => $this->source_label(),
			'host_patterns'    => $this->claimed_hosts(),
			'ambiguity'        => 'ambiguous',
			'mode'             => null,
			'mode_options'     => array( 'wishlist', 'acquisition', 'review' ),
			'mode_default'     => 'acquisition', // G25 PLANTED FAULT
			'extractor'        => 'og_tags',
			'recipe'           => array(
				'fetch_url' => '@source_url',
			),
			'mapping'          => array(
				'og:title'       => 'p-name',
				'og:description' => 'p-summary',
				'og:image'       => 'u-photo',
			),
			'h_entry_property' => null,
			'auth_required'    => false,
			'tags_default'     => array(),
			'caveats'          => array(),
		);
		$filtered = apply_filters( 'outpost_source_capabilities', $caps, $this->source_id() );
		return is_array( $filtered ) ? $filtered : $caps;
	}

	/**
	 * Claim the URL when Post Kinds names one of this source's game types.
	 *
	 * @param string $url URL the user shared.
	 */
	public function matches_url( string $url ): bool {
		return null !== $this->game_id_for_url( $url );
	}

	/**
	 * The namespaced game ID Post Kinds reads from the URL, when it is one
	 * of this source's types.
	 *
	 * Post Kinds is asked only about a URL on a host this source claims.
	 *
	 * @param string $url URL the user shared.
	 * @return array{provider: string, type: string, id: string}|null
	 */
	public function game_id_for_url( string $url ): ?array {
		if ( ! class_exists( self::GAME_REF_CLASS ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		if ( ! in_array( strtolower( (string) $parts['host'] ), $this->claimed_hosts(), true ) ) {
			return null;
		}

		$id = call_user_func( array( self::GAME_REF_CLASS, 'normalize_id' ), $url );
		if ( ! is_array( $id ) || ! is_string( $id['provider'] ?? null ) || ! is_string( $id['type'] ?? null ) || ! is_string( $id['id'] ?? null ) ) {
			return null;
		}
		if ( ! in_array( $id['provider'] . ':' . $id['type'], $this->claimed_types(), true ) ) {
			return null;
		}

		return array(
			'provider' => $id['provider'],
			'type'     => $id['type'],
			'id'       => $id['id'],
		);
	}

	/**
	 * The game reference a share of this URL gives a wish, acquisition or
	 * review.
	 *
	 * The ID and the citation URL come from Post Kinds unchanged. A share
	 * claims no ownership, so `catalog` is always null; the page names no
	 * base game or classification, so `expands` and `classification` stay
	 * empty rather than guessed (Games Collector contract rules 2 and 3).
	 *
	 * @param string $url URL the user shared.
	 * @return array{ids: list<array{provider: string, type: string, id: string}>, catalog: null, classification: string, snapshot: array{url: string, captured_at: string}, match: string, expands: null, standalone: bool}|null Null when the source doesn't claim the URL.
	 */
	public function game_ref_for_url( string $url ): ?array {
		$id = $this->game_id_for_url( $url );
		if ( null === $id ) {
			return null;
		}
		$citation = (string) call_user_func( array( self::GAME_REF_CLASS, 'citation_url' ), $id );

		return array(
			'ids'            => array( $id ),
			'catalog'        => null,
			'classification' => '',
			'snapshot'       => array(
				'url'         => '' !== $citation ? $citation : $url,
				'captured_at' => gmdate( 'Y-m-d' ),
			),
			'match'          => 'id',
			'expands'        => null,
			'standalone'     => false,
		);
	}
}
