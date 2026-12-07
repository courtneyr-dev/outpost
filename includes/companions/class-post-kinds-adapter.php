<?php
/**
 * Post Kinds for IndieWeb adapter.
 *
 * Surfaces capability slugs for every Post Kind taxonomy term the
 * composer can produce — one slug per kind in Post Kinds' default
 * registry (class-taxonomy.php), spelled post-kinds.<kind-slug>. The
 * composer's variant pickers expose these surfaces across the Post,
 * Reply, Photo, Doing, Life, and Recipe tabs; the adapter declares
 * them so code that asks "is post-kinds.listen supported?" gets the
 * right answer.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Post_Kinds_Adapter extends Outpost_Companion_Base {

	public function file(): string {
		return OUTPOST_POST_KINDS_PLUGIN_FILE;
	}

	public function label(): string {
		return 'Post Kinds for IndieWeb';
	}

	/** @return string[] */
	public function feature_slugs(): array {
		return array(
			'post-kinds.note',
			'post-kinds.article',
			'post-kinds.reply',
			'post-kinds.like',
			'post-kinds.repost',
			'post-kinds.bookmark',
			'post-kinds.rsvp',
			'post-kinds.checkin',
			'post-kinds.listen',
			'post-kinds.watch',
			'post-kinds.read',
			'post-kinds.comics',
			'post-kinds.event',
			'post-kinds.photo',
			'post-kinds.video',
			'post-kinds.review',
			'post-kinds.favorite',
			'post-kinds.jam',
			'post-kinds.wish',
			'post-kinds.mood',
			'post-kinds.acquisition',
			'post-kinds.drink',
			'post-kinds.eat',
			'post-kinds.recipe',
			'post-kinds.play',
			'post-kinds.audio',
			// `quote` matches Post Kinds' taxonomy slug — the earlier
			// `post-kinds.quotation` spelling matched nothing real.
			'post-kinds.quote',
			'post-kinds.tag',
			'post-kinds.weather',
			'post-kinds.exercise',
			'post-kinds.trip',
			'post-kinds.itinerary',
			'post-kinds.follow',
			'post-kinds.issue',
			'post-kinds.question',
			'post-kinds.sleep',
			'post-kinds.craft',
		);
	}

	/**
	 * The title Outpost may send to another service for a post.
	 *
	 * Post Kinds stores a generated check-in title ("Checked in at <venue>")
	 * in post_title and prints "Check-in, <date>" in its place when the
	 * location is hidden. `pkiw_get_safe_title()` (PKIW 1.9.0+) returns the
	 * title the site prints, as raw text. Without it there is no title
	 * privacy rule, so the raw stored title is the same value.
	 *
	 * @param \WP_Post $post Post.
	 * @return string Raw (not texturized) title.
	 */
	public static function safe_title( \WP_Post $post ): string {
		if ( function_exists( 'pkiw_get_safe_title' ) ) {
			return (string) pkiw_get_safe_title( (int) $post->ID );
		}
		return (string) $post->post_title;
	}

	/**
	 * Whether Post Kinds registered one of its card blocks on this site.
	 *
	 * The editor pickers insert a card only when its block type exists, so
	 * a Post Kinds release without the card keeps the plain paragraph.
	 *
	 * @param string $name Block name, e.g. `post-kinds-indieweb/sleep-card`.
	 */
	public static function has_card_block( string $name ): bool {
		return class_exists( 'WP_Block_Type_Registry' ) && WP_Block_Type_Registry::get_instance()->is_registered( $name );
	}

	/**
	 * A Post Kinds kind term in the shape the block editor's `editPost()`
	 * takes: term ids keyed by the `kind` taxonomy's REST base.
	 *
	 * Empty when the taxonomy or the term doesn't exist; Post Kinds then
	 * files the post by its first card on save.
	 *
	 * @param string $slug Kind slug, e.g. `sleep`.
	 * @return array<string, list<int>>
	 */
	public static function kind_terms( string $slug ): array {
		$taxonomy = get_taxonomy( 'kind' );
		if ( ! $taxonomy instanceof WP_Taxonomy ) {
			return array();
		}
		$term = get_term_by( 'slug', $slug, 'kind' );
		if ( ! $term instanceof WP_Term ) {
			return array();
		}
		$base = is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ? $taxonomy->rest_base : 'kind';
		return array( $base => array( (int) $term->term_id ) );
	}

	/**
	 * Whether the installed Post Kinds builds the comic card.
	 *
	 * Post Kinds turns a Micropub `read-of` entry that carries
	 * `pkiw-kind: comics` into a `post-kinds-indieweb/comic-card`, and
	 * `\PKIW\Comic_Strip` ships in every release that can do that. An older
	 * Post Kinds still sets the comics term from the hint but builds a read
	 * card, so the composer offers its Comic variant only when this returns
	 * true.
	 *
	 * @return bool
	 */
	public static function supports_comics(): bool {
		return class_exists( '\PKIW\Comic_Strip' );
	}

	/**
	 * Whether the installed Post Kinds stores a play's game reference and
	 * session fields.
	 *
	 * `\PKIW\Game_Ref` builds the `_pkiw_game_ref` meta and normalizes game
	 * IDs; `\PKIW\Play_Session` owns the private `_pkiw_play_players` meta.
	 * Both ship in post-kinds-for-indieweb from `f7ac7f78`. Without them the
	 * composer logs a play through Micropub alone.
	 *
	 * @return bool
	 */
	public static function supports_play_session(): bool {
		return class_exists( '\PKIW\Game_Ref' ) && class_exists( '\PKIW\Play_Session' );
	}

	/**
	 * Mood vocabulary resolved by Post Kinds, for server-rendered surfaces.
	 *
	 * Post Kinds owns the mood labels and the site's spelling setting;
	 * `\PKIW\Mood_Vocabulary` (PKIW 1.8.2-rc.1+, PKIW #211) is the one
	 * source for PHP, the block editor and companions. Outpost keeps no mood
	 * list of its own, so on an older Post Kinds without that class this
	 * returns an empty list and the mood field stays free text.
	 *
	 * Entries that don't match the documented shape are dropped rather than
	 * passed on.
	 *
	 * @return list<array{key: string, label: string, variants: list<string>}>
	 */
	public function mood_vocabulary(): array {
		$callback = array( '\PKIW\Mood_Vocabulary', 'get_moods' );
		if ( ! class_exists( $callback[0] ) || ! is_callable( $callback ) ) {
			return array();
		}

		$moods = call_user_func( $callback );
		if ( ! is_array( $moods ) ) {
			return array();
		}

		$out = array();
		foreach ( $moods as $mood ) {
			if ( ! is_array( $mood ) || ! isset( $mood['key'], $mood['label'] ) || ! is_string( $mood['key'] ) || ! is_string( $mood['label'] ) ) {
				continue;
			}
			$variants = isset( $mood['variants'] ) && is_array( $mood['variants'] )
				? array_values( array_filter( $mood['variants'], 'is_string' ) )
				: array();
			$out[]    = array(
				'key'      => $mood['key'],
				'label'    => $mood['label'],
				'variants' => $variants,
			);
		}
		return $out;
	}
}
