<?php
/**
 * Outpost_Game_Share_Prefill
 *
 * Stores the game reference of a wish, acquisition or review the composer
 * posts after a BoardGameGeek or RPGGeek share.
 *
 * The composer posts the shared game URL as `wish-of` (or `wishlist-of`),
 * `acquisition-of`, or `item`. On `after_micropub`, after Post Kinds for
 * IndieWeb has assigned the kind (its Micropub content builder runs at
 * priority 30), this writes the post's `_pkiw_game_ref` from the share
 * source that claims the URL. The ID and citation URL come from
 * `\PKIW\Game_Ref`; the reference never carries a catalog record, because a
 * share claims no ownership.
 *
 * The write goes through core's REST meta handler, so the value passes Post
 * Kinds' registered schema, auth callback and sanitizer. Nothing is written
 * on an update, for a post that already has a game reference, for another
 * kind, without Post Kinds, or when Post Kinds doesn't register the key for
 * the post type.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Game_Share_Prefill {

	/**
	 * `after_micropub` priority: after Post Kinds assigns the kind (30) and
	 * after Outpost's own bridges (20).
	 */
	public const PRIORITY = 40;

	/**
	 * Post Kinds' game reference meta key.
	 */
	private const META_KEY = '_pkiw_game_ref';

	/**
	 * Post Kinds for IndieWeb's game identity class.
	 */
	private const GAME_REF_CLASS = '\\PKIW\\Game_Ref';

	/**
	 * Kind term => the Micropub properties that cite the game, in order.
	 */
	private const KIND_PROPERTIES = array(
		'wish'        => array( 'wish-of', 'wishlist-of' ),
		'acquisition' => array( 'acquisition-of' ),
		'review'      => array( 'item' ),
	);

	/**
	 * Hook the prefill.
	 */
	public static function register(): void {
		add_action( 'after_micropub', array( self::class, 'apply' ), self::PRIORITY, 2 );
	}

	/**
	 * Write the game reference for a new wish, acquisition or review whose
	 * cited URL a game share source claims.
	 *
	 * @param mixed $input Micropub request body (parsed).
	 * @param mixed $args  wp_insert_post args, including 'ID'.
	 */
	public static function apply( $input, $args ): void {
		if ( ! is_array( $input ) || ! is_array( $args ) || empty( $args['ID'] ) ) {
			return;
		}
		// `after_micropub` fires on updates too; a share only prefills a new post.
		if ( isset( $input['action'] ) && 'create' !== $input['action'] ) {
			return;
		}
		if ( ! class_exists( self::GAME_REF_CLASS ) ) {
			return;
		}

		$post_id = (int) $args['ID'];
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$post_type = get_post_type( $post_id );
		if ( ! is_string( $post_type ) || ! registered_meta_key_exists( 'post', self::META_KEY, $post_type ) ) {
			return;
		}
		if ( metadata_exists( 'post', $post_id, self::META_KEY ) ) {
			return;
		}

		$properties = isset( $input['properties'] ) && is_array( $input['properties'] ) ? $input['properties'] : $input;
		$url        = self::cited_url( $post_id, $properties );
		if ( null === $url ) {
			return;
		}

		$source = Outpost_Source_Detector::find_source( $url );
		if ( ! $source instanceof Outpost_Source_Game_Base ) {
			return;
		}
		$game_ref = $source->game_ref_for_url( $url );
		if ( null === $game_ref ) {
			return;
		}

		$fields = new WP_REST_Post_Meta_Fields( $post_type );
		$fields->update_value( array( self::META_KEY => $game_ref ), $post_id );
	}

	/**
	 * The URL the post's kind cites, read only from that kind's properties.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Micropub properties.
	 * @return string|null
	 */
	private static function cited_url( int $post_id, array $properties ): ?string {
		foreach ( self::KIND_PROPERTIES as $kind => $keys ) {
			if ( ! has_term( $kind, 'kind', $post_id ) ) {
				continue;
			}
			foreach ( $keys as $key ) {
				$url = self::first_url( $properties[ $key ] ?? null );
				if ( null !== $url ) {
					return $url;
				}
			}
			return null;
		}
		return null;
	}

	/**
	 * First URL in a property value: a string, a list of strings, or an
	 * h-cite with a `url` property.
	 *
	 * @param mixed $value Property value.
	 * @return string|null
	 */
	private static function first_url( $value ): ?string {
		if ( is_array( $value ) && array_key_exists( 0, $value ) ) {
			$value = $value[0];
		}
		if ( is_array( $value ) ) {
			$cite_url = $value['properties']['url'] ?? null;
			$value    = is_array( $cite_url ) ? ( $cite_url[0] ?? null ) : $cite_url;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		return '' === $value ? null : $value;
	}
}
