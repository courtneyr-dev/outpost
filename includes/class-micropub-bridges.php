<?php
/**
 * Micropub bridges — map Outpost's custom Micropub properties to companion
 * plugin storage.
 *
 * Phase C5. The PWA composer's "More" pull-out lets users set fields that
 * are not part of the Micropub spec but matter to specific companion
 * plugins:
 *
 *   - `mp-post-format`        → wp_set_post_format() (Post Formats for Block Themes)
 *   - `mp-yoast-focuskw`      → postmeta `_yoast_wpseo_focuskw` (Yoast SEO)
 *   - `mp-xfn`                → postmeta `_outpost_xfn` (Link Extension for XFN can read this)
 *   - `mp-xfn-target`         → companion key indicating which URL the rels apply to
 *   - `mp-categories[]`       → wp_set_post_categories() with auto-create
 *   - `mp-place-name`         → postmeta `_outpost_place_name` (free-text venue name paired with the standard `location` property)
 *   - photo alt text          → postmeta `_wp_attachment_image_alt` on each
 *                              attached image (F3). Reads the standard
 *                              Micropub structured-photo shape
 *                              `{ value, alt }` AND the parallel
 *                              `mp-photo-alt` array. Fixes an upstream
 *                              Micropub-plugin gap that loses alt text.
 *
 * The standard Micropub `category[]` property gets handled by the Micropub
 * plugin itself (assigns to post_tag taxonomy by default). Outpost adds
 * `mp-categories[]` so users can explicitly assign WordPress categories
 * (different taxonomy) via the More pull-out's autocomplete field.
 *
 * The Micropub plugin (David Shanske) emits the `after_micropub` action
 * after creating the post; that's our hook. We read the original $input
 * properties array, find our `mp-*` keys, and call the right WordPress
 * APIs to persist them.
 *
 * Per A1 #4, full companion adapter classes (extending
 * Outpost_Companion_Base) land in Phase F. This bridge is a tightly-scoped
 * subset that lets C5's More-pull-out actually save data without waiting
 * on the full F refactor.
 *
 * Hardening notes:
 *
 *   - We never trust untrusted property values. Post format gets validated
 *     against `get_post_format_slugs()`; XFN rels validated against the
 *     XFN spec list; focus keyphrase is sanitized as plain text.
 *   - We only act when the relevant companion is active. A `mp-yoast-*`
 *     property arriving without Yoast installed is a no-op, not an error.
 *   - Property keys are namespace-prefixed with `mp-` (Micropub's own
 *     convention for non-property metadata) so they don't conflict with
 *     spec properties.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Micropub_Bridges {

	/** Maximum length of a Yoast focus keyphrase (matches Yoast's own UI cap). */
	private const FOCUSKW_MAX_LENGTH = 191;

	/** Canonical XFN values — defense-in-depth allowlist, mirrors the endpoint. */
	private const XFN_RELS = array(
		'contact',
		'acquaintance',
		'friend',
		'met',
		'co-worker',
		'colleague',
		'co-resident',
		'neighbor',
		'child',
		'parent',
		'sibling',
		'spouse',
		'kin',
		'muse',
		'crush',
		'date',
		'sweetheart',
		'me',
	);

	/**
	 * Hook the bridges into WordPress.
	 *
	 * Two pipelines:
	 *
	 * 1. WRITE: `after_micropub` fires once the Micropub plugin has created
	 *    a post. We read the `mp-*` Outpost-specific properties out of the
	 *    request body and persist them through the matching companion-plugin
	 *    APIs. Priority 20 so any earlier filters have settled the post.
	 *
	 * 2. READ: `micropub_syndicate-to` fires whenever a Micropub client
	 *    issues `?q=syndicate-to`. We append a chip per active companion
	 *    that contributes one (ActivityPub in F1, Bridgy Publish in F14,
	 *    ManualShare in F9). Priority 10 so the merged set still feeds any
	 *    later filter callers.
	 */
	public static function register(): void {
		add_action( 'after_micropub', array( self::class, 'apply_bridges' ), 20, 2 );
		add_filter( 'activitypub_attachment_ids', array( self::class, 'gallery_attachments' ), 9, 2 );
		self::register_syndicate_chips();
		add_filter( 'rest_request_after_callbacks', array( self::class, 'add_draft_edit_header' ), 20, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'add_post_id_header' ), 20, 3 );
	}

	/**
	 * Micropub renders its gallery at display time, after ActivityPub reads
	 * the raw post. Supply the selected images before it applies its limit.
	 *
	 * @param array<int, array<string, mixed>> $media ActivityPub attachment descriptors.
	 * @param WP_Post                          $post Source post.
	 * @return array<int, array<string, mixed>>
	 */
	public static function gallery_attachments( array $media, WP_Post $post ): array {
		$auth = get_post_meta( $post->ID, 'micropub_auth_response', true );
		if ( ! is_array( $auth ) || ! Outpost_Client_Identity::is_outpost_client( $auth['client_id'] ?? null ) ) {
			return $media;
		}

		$photos = get_post_meta( $post->ID, 'mf2_photo', true );
		if ( ! is_array( $photos ) || empty( $photos ) ) {
			return $media;
		}

		$images = array();
		foreach ( get_attached_media( 'image', $post ) as $image ) {
			if ( (int) $image->post_parent !== $post->ID || 'inherit' !== $image->post_status ) {
				continue;
			}
			$url = wp_get_attachment_url( $image->ID );
			if ( $url ) {
				$images[ $url ] = $image->ID;
			}
		}

		$seen = array_column( $media, 'id' );
		foreach ( self::collect_photo_alt_pairs( array( 'photo' => $photos ) ) as $pair ) {
			$id = $images[ $pair['url'] ] ?? null;
			if ( $id && ! in_array( $id, $seen, true ) ) {
				$media[] = array( 'id' => $id );
				$seen[]  = $id;
			}
		}
		return $media;
	}

	/**
	 * The local Micropub endpoint that accepts an explicit draft status.
	 *
	 * @return string|null Local REST URL when the companion supports draft saves.
	 */
	public static function draft_endpoint(): ?string {
		if ( ! defined( 'MICROPUB_NAMESPACE' ) || ! defined( 'MICROPUB_PLUGIN_VERSION' ) ||
			version_compare( MICROPUB_PLUGIN_VERSION, '2.5.1', '<' ) ) {
			return null;
		}
		return rest_url( MICROPUB_NAMESPACE . '/endpoint' );
	}

	/**
	 * Add the native editor link to a successful Micropub draft creation.
	 *
	 * @param mixed           $response REST callback result.
	 * @param array<string, mixed> $handler  REST route handler.
	 * @param WP_REST_Request $request  Current request.
	 * @return mixed REST callback result.
	 */
	public static function add_draft_edit_header( $response, array $handler, WP_REST_Request $request ) {
		if ( ! defined( 'MICROPUB_NAMESPACE' ) ||
			'/' . MICROPUB_NAMESPACE . '/endpoint' !== $request->get_route() ||
			'POST' !== $request->get_method() ||
			! $response instanceof WP_REST_Response ||
			201 !== $response->get_status() ) {
			return $response;
		}

		$data = $response->get_data();
		$post = isset( $data['ID'] ) && is_int( $data['ID'] ) && $data['ID'] > 0 ? get_post( $data['ID'] ) : null;
		if ( $post && 'post' === $post->post_type && 'draft' === $post->post_status ) {
			$url = get_edit_post_link( $post, 'raw' );
			if ( $url ) {
				$response->header( 'X-Outpost-Draft-Edit', $url );
				$response->header( 'Cache-Control', 'private, no-store' );
			}
		}

		return $response;
	}

	/**
	 * Name the post a Micropub create made, for its author.
	 *
	 * The play composer sends the game reference, session fields and players
	 * to `outpost/v1/play-session` after Micropub creates the play, and that
	 * route needs the post ID. The Location header carries a permalink, which
	 * a draft or a custom permalink structure doesn't map back to an ID, so
	 * this adds `X-Outpost-Post-Id` to a 201 create when the current user can
	 * edit the new post.
	 *
	 * @param mixed                $response REST callback result.
	 * @param array<string, mixed> $handler  REST route handler.
	 * @param WP_REST_Request      $request  Current request.
	 * @return mixed REST callback result.
	 */
	public static function add_post_id_header( $response, array $handler, WP_REST_Request $request ) {
		if ( ! defined( 'MICROPUB_NAMESPACE' ) ||
			'/' . MICROPUB_NAMESPACE . '/endpoint' !== $request->get_route() ||
			'POST' !== $request->get_method() ||
			! $response instanceof WP_REST_Response ||
			201 !== $response->get_status() ) {
			return $response;
		}

		$data    = $response->get_data();
		$post_id = is_array( $data ) && isset( $data['ID'] ) && is_int( $data['ID'] ) && $data['ID'] > 0 ? $data['ID'] : 0;
		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			$response->header( 'X-Outpost-Post-Id', (string) $post_id );
			$response->header( 'Cache-Control', 'private, no-store' );
		}

		return $response;
	}

	/**
	 * Hook the syndicate-to chip merger. Public so tests can assert the
	 * registration is idempotent and unit-test the filter callback in
	 * isolation without needing the full `register()` action wiring.
	 *
	 * Filter signature is `(array $targets, ?int $user_id) => array`. Each
	 * `$target` is `[ 'uid' => string, 'name' => string ]` per the
	 * Shanske Micropub plugin's contract.
	 */
	public static function register_syndicate_chips(): void {
		add_filter(
			'micropub_syndicate-to',
			array( self::class, 'merge_syndicate_chips' ),
			10,
			1
		);
	}

	/**
	 * Append a `[ 'uid', 'name' ]` chip per active companion that surfaces
	 * one. De-duplicates by `uid` so the same chip can't accidentally
	 * register twice (e.g. when both `Outpost_Micropub_Bridges::register()`
	 * and a direct `register_syndicate_chips()` test call run).
	 *
	 * Companion adapters declare their chip in the richer
	 * `Outpost_Companion_Base::capabilities()` shape (id / label / detected
	 * / accepts_modes / accepts_media / max_attachments / alt_passthrough
	 * / char_limit / caveats / requires_auth); this merger projects that
	 * down to the `[ uid, name ]` shape the Micropub plugin's filter
	 * consumes.
	 *
	 * No mode filtering happens here — the Shanske `micropub_syndicate-to`
	 * filter contract has no mode parameter, so this merger always
	 * exposes every detected chip. Per-mode filtering for the composer
	 * lives at `Outpost_Companion_Registry::chips_for_mode()` and is
	 * surfaced via the Outpost-owned
	 * `/wp-json/outpost/v1/syndicate-targets` endpoint.
	 *
	 * @param mixed $targets Existing chip list. The Shanske plugin
	 *                       guarantees `array<int, array{uid: string, name:
	 *                       string}>` but defensively we re-array unknown
	 *                       shapes.
	 * @return array<int, array{uid: string, name: string}>
	 */
	public static function merge_syndicate_chips( $targets ): array {
		$normalized = is_array( $targets ) ? array_values( array_filter( $targets, 'is_array' ) ) : array();
		$seen_uids  = array();
		foreach ( $normalized as $existing ) {
			if ( isset( $existing['uid'] ) && is_string( $existing['uid'] ) ) {
				$seen_uids[ $existing['uid'] ] = true;
			}
		}
		foreach ( Outpost_Companion_Registry::chips_for_mode( null ) as $chip ) {
			if ( empty( $chip['id'] ) || empty( $chip['label'] ) ) {
				continue;
			}
			$uid = (string) $chip['id'];
			if ( isset( $seen_uids[ $uid ] ) ) {
				continue;
			}
			$normalized[]      = array(
				'uid'  => $uid,
				'name' => (string) $chip['label'],
			);
			$seen_uids[ $uid ] = true;
		}
		return $normalized;
	}

	/**
	 * Apply each bridge in turn. Order doesn't matter — they touch
	 * different storage.
	 *
	 * @param array<string, mixed> $input Original Micropub request body (parsed).
	 * @param array<string, mixed> $args  wp_insert_post args, including 'ID' once the post
	 *                                    has been created.
	 */
	public static function apply_bridges( $input, $args ): void {
		if ( ! is_array( $input ) || ! is_array( $args ) || empty( $args['ID'] ) ) {
			return;
		}

		$post_id = (int) $args['ID'];

		// Authorize the actor against this post. `after_micropub` fires on
		// update as well as create, and the dependency resolves the target
		// post from a URL in the request while gating only on the global
		// `edit_published_posts`, so $post_id can be a post this user
		// cannot edit. The attachment guard below answers a different
		// question and does not cover the post.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$properties = self::extract_properties( $input );

		self::apply_post_format( $post_id, $properties );
		self::apply_yoast_focuskw( $post_id, $properties );
		self::apply_xfn( $post_id, $properties );
		self::apply_categories( $post_id, $properties );
		self::apply_default_terms( $post_id, $properties );
		self::apply_place_name( $post_id, $properties );
		self::apply_photo_alt_text( $post_id, $properties );
		self::apply_photo_captions( $post_id, $properties );
		self::apply_featured_image( $post_id, $properties );
	}

	/**
	 * Bridge: photo alt text → `_wp_attachment_image_alt` on each
	 * attachment post (F3).
	 *
	 * Investigation finding (F3): the upstream Micropub plugin
	 * (indieweb/wordpress-micropub) does NOT write alt text to
	 * `_wp_attachment_image_alt`. Two failure modes:
	 *
	 *   1. The plugin recognizes structured photo entries in the form
	 *      `{ "value": "<url>", "alt": "<alt text>" }` but passes the
	 *      `alt` to `media_sideload_url($url, $post_id, $title)` which
	 *      stores it as the attachment's `post_title`, not as
	 *      `_wp_attachment_image_alt`.
	 *   2. The plugin doesn't recognize the `mp-photo-alt` parallel
	 *      array convention at all. Outpost client requests using that
	 *      shape silently lose alt text.
	 *
	 * Downstream consumers (the ActivityPub plugin's transformer in
	 * particular — verified F3) read `_wp_attachment_image_alt` to
	 * populate the AP `attachment[].name` field. Without the bridge,
	 * every Outpost-originated Photo or Gallery post syndicates to the
	 * fediverse with empty image alt text — accessibility regression
	 * for every user.
	 *
	 * The bridge fixes the chain end-to-end without requiring an
	 * upstream Micropub plugin change. It supports both shapes
	 * Outpost may emit:
	 *
	 *   - Structured: `properties.photo = [ { value: <url>, alt: <alt> } ]`
	 *     (Micropub spec JSON form, supported by `media_sideload_url`'s
	 *     plugin path).
	 *   - Parallel arrays: `properties.photo = [<url1>, <url2>]` plus
	 *     `properties.mp-photo-alt = [<alt1>, <alt2>]` (Outpost client
	 *     legacy + some other Micropub clients).
	 *
	 * For each photo URL with alt text, the bridge resolves the URL
	 * back to its attachment ID via `attachment_url_to_postid()` and
	 * writes the alt text to `_wp_attachment_image_alt`. The write is
	 * gated by {@see self::actor_owns_post_attachment()} — the attachment
	 * must be parented to `$post_id` AND editable by the current actor —
	 * so the bridge never updates media the poster does not own, even
	 * after the Micropub dependency re-parents a referenced URL.
	 *
	 * An explicit empty alt is persisted (not skipped): it is the client's
	 * decorative choice, and the AP spec is fine with an empty
	 * `attachment[].name`. An absent alt writes nothing, so an alt the
	 * attachment already stores is kept instead of being wiped: for example
	 * one WordPress imported from the file's IPTC metadata when the image was
	 * uploaded to the Media Library (7.0+). A photo the Micropub plugin
	 * uploads fresh gets no imported alt, and this bridge adds none.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map from `extract_properties()`.
	 */
	/**
	 * Bridge: photo caption → the attachment's `post_excerpt`.
	 *
	 * WordPress stores an image caption as the attachment post's excerpt, which
	 * is what the media library shows and what core's Image block renders. Alt
	 * text answers "what is this image" for someone who cannot see it; a caption
	 * is prose everyone reads. They are separate fields and neither is derived
	 * from the other.
	 *
	 * @param int                  $post_id    Post the photos belong to.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_photo_captions( int $post_id, array $properties ): void {
		$photo = $properties['photo'] ?? null;
		if ( null === $photo ) {
			return;
		}
		$entries = is_array( $photo ) ? array_values( $photo ) : array( $photo );

		// Two shapes reach here. Other clients send a structured object per
		// photo, `{value, alt, caption}`. Outpost's own composer sends a flat
		// `photo[]` of URLs alongside parallel `mp-photo-alt[]` and
		// `mp-photo-caption[]` arrays, paired by index — so a bridge that read
		// only the structured shape would never fire for a post made in Outpost.
		$parallel = $properties['mp-photo-caption'] ?? null;
		if ( is_array( $parallel ) ) {
			$parallel = array_values( $parallel );
		} elseif ( is_string( $parallel ) ) {
			$parallel = array( $parallel );
		} else {
			$parallel = array();
		}

		$seen = array();
		foreach ( $entries as $index => $entry ) {
			if ( is_array( $entry ) && isset( $entry['value'] ) ) {
				$url     = is_string( $entry['value'] ) ? $entry['value'] : '';
				$caption = isset( $entry['caption'] ) && is_string( $entry['caption'] )
					? $entry['caption']
					: '';
			} elseif ( is_string( $entry ) ) {
				$url     = $entry;
				$caption = isset( $parallel[ $index ] ) && is_string( $parallel[ $index ] )
					? $parallel[ $index ]
					: '';
			} else {
				continue;
			}

			$url     = trim( $url );
			$caption = trim( $caption );
			// An absent or empty caption writes nothing, so a photo without one
			// keeps whatever excerpt the attachment already has.
			if ( '' === $url || '' === $caption ) {
				continue;
			}
			// The Micropub plugin appends each photo's canonical URL back onto
			// the property after sideloading, so the same URL arrives twice. Keep
			// the first caption seen for a URL, the way the alt bridge does.
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;

			$attachment_id = (int) attachment_url_to_postid( $url );
			if ( $attachment_id <= 0 ) {
				continue;
			}
			if ( ! self::actor_owns_post_attachment( $attachment_id, $post_id ) ) {
				continue;
			}
			wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_excerpt' => sanitize_text_field( $caption ),
				)
			);
		}
	}

	/**
	 * Bridge: photo alt text → `_wp_attachment_image_alt` on each attachment.
	 *
	 * @param int                  $post_id    Post the photos belong to.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_photo_alt_text( int $post_id, array $properties ): void {
		$pairs = self::collect_photo_alt_pairs( $properties );
		if ( empty( $pairs ) ) {
			return;
		}
		foreach ( $pairs as $pair ) {
			$url = $pair['url'];
			$alt = $pair['alt'];
			if ( '' === $url || null === $alt ) {
				continue;
			}
			$attachment_id = (int) attachment_url_to_postid( $url );
			if ( $attachment_id <= 0 ) {
				continue;
			}
			if ( ! self::actor_owns_post_attachment( $attachment_id, $post_id ) ) {
				continue;
			}
			update_post_meta(
				$attachment_id,
				'_wp_attachment_image_alt',
				sanitize_text_field( $alt )
			);
		}
	}

	/**
	 * Resolve photo + alt-text pairs from either the structured or
	 * parallel-array shape. Returns a list of `{url, alt}` arrays.
	 *
	 * Order matters: structured shape wins per-entry (each photo entry
	 * carries its own alt), and the parallel `mp-photo-alt` array fills
	 * in for plain-string photo entries by index.
	 *
	 * `alt` is null when the client sent none for that photo, and `''` when it
	 * sent an explicit empty alt (a decorative photo).
	 *
	 * @param array<string, mixed> $properties Flat properties map.
	 * @return array<int, array{url: string, alt: string|null}>
	 */
	private static function collect_photo_alt_pairs( array $properties ): array {
		$photo = $properties['photo'] ?? null;
		if ( null === $photo ) {
			return array();
		}
		// Normalize to array.
		$entries = is_array( $photo ) ? array_values( $photo ) : array( $photo );

		$alt_array = array();
		$mp_alt    = $properties['mp-photo-alt'] ?? null;
		if ( is_array( $mp_alt ) ) {
			$alt_array = array_values( $mp_alt );
		} elseif ( is_string( $mp_alt ) ) {
			$alt_array = array( $mp_alt );
		}

		$pairs        = array();
		$index_by_url = array();
		foreach ( $entries as $index => $entry ) {
			if ( is_array( $entry ) && isset( $entry['value'] ) ) {
				$url = is_string( $entry['value'] ) ? $entry['value'] : '';
				$alt = isset( $entry['alt'] ) && is_string( $entry['alt'] ) ? $entry['alt'] : null;
			} elseif ( is_string( $entry ) ) {
				$url = $entry;
				$alt = isset( $alt_array[ $index ] ) && is_string( $alt_array[ $index ] )
					? $alt_array[ $index ]
					: null;
			} else {
				continue;
			}

			$url = trim( $url );
			if ( '' === $url ) {
				continue;
			}

			// Dedupe by URL. The Micropub plugin appends each photo's canonical
			// URL back onto the `photo` property after sideloading, so the same
			// URL arrives twice — once with the client's alt, once bare. Pairing
			// by index let the bare duplicate's empty alt overwrite the real one,
			// wiping alt text on every real photo post. Keep the first-seen
			// entry and its position; upgrade its alt only if it was absent or
			// empty and a later duplicate carries one.
			if ( isset( $index_by_url[ $url ] ) ) {
				$existing = $index_by_url[ $url ];
				$kept     = $pairs[ $existing ]['alt'];
				if ( null !== $alt && ( null === $kept || ( '' === $kept && '' !== $alt ) ) ) {
					$pairs[ $existing ]['alt'] = $alt;
				}
				continue;
			}

			$index_by_url[ $url ] = count( $pairs );
			$pairs[]              = array(
				'url' => $url,
				'alt' => $alt,
			);
		}
		return $pairs;
	}

	/**
	 * Whether the current actor may have Outpost write to this attachment as a
	 * property of `$post_id` — the one authorization invariant shared by the
	 * alt-text and featured-image bridges.
	 *
	 * Parentage alone is insufficient. The Micropub media pipeline
	 * (`Media_Controller::media_sideload_url`) re-parents any locally resolvable
	 * photo URL to the new post with NO capability check, and does so before
	 * `after_micropub` fires. So a lower-privilege actor can reference another
	 * user's attachment by URL and have it transplanted onto their own post,
	 * after which parentage reads as this post. Two checks close that:
	 *
	 *   1. The attachment must be parented to THIS post. Outpost's own photos
	 *      are (the dependency re-parents the media-endpoint upload to the post
	 *      before this runs — verified over the live endpoint); a foreign or
	 *      still-unattached attachment referenced only by URL is not.
	 *   2. The actor must be able to edit the attachment. Re-parenting does not
	 *      change the attachment's author, so `edit_post` is the ownership
	 *      signal that survives the transplant: an Author/Contributor cannot
	 *      edit an Editor's or Administrator's media.
	 *
	 * @param int $attachment_id Attachment resolved from the photo URL.
	 * @param int $post_id       Post being written.
	 * @return bool
	 */
	private static function actor_owns_post_attachment( int $attachment_id, int $post_id ): bool {
		if ( (int) wp_get_post_parent_id( $attachment_id ) !== $post_id ) {
			return false;
		}
		return current_user_can( 'edit_post', $attachment_id );
	}


	/**
	 * Bridge: first photo → featured image.
	 *
	 * A Micropub photo post carries its picture in the body as a core/image
	 * block and never sets a thumbnail. WordPress leans on the thumbnail
	 * everywhere the post is shown as a card rather than read: archive grids,
	 * query loops, related-post rails, and most theme card patterns all call
	 * `has_post_thumbnail()` first and render nothing when it is empty. A photo
	 * post then appears as a card with no photo in it, which is the one thing
	 * it should never look like.
	 *
	 * So the first photo becomes the featured image. The picture is already an
	 * attachment on this post, so nothing is uploaded twice and no file is
	 * copied — this only writes `_thumbnail_id`.
	 *
	 * Deliberately conservative:
	 *
	 *   - An existing thumbnail is never replaced. A user who picked a
	 *     different image in the editor keeps it.
	 *   - Only attachments this post owns are used, enforced by
	 *     {@see self::actor_owns_post_attachment()} (parented to this post AND
	 *     editable by the current actor). `attachment_url_to_postid()` resolves
	 *     any local URL, and the Micropub dependency re-parents referenced media
	 *     without a capability check, so stealing another user's image would be
	 *     worse than no thumbnail at all.
	 *   - Only real images. A PDF or audio file in `photo` is skipped.
	 *
	 * Themes that render both a featured image and the post body will show the
	 * same picture twice on the single view. That is a template decision, not a
	 * data one, so it stays in the theme: suppress `core/post-featured-image`
	 * for the photo kind, or filter this off entirely with
	 * `outpost_set_featured_image`.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_featured_image( int $post_id, array $properties ): void {
		if ( has_post_thumbnail( $post_id ) ) {
			return;
		}

		$pairs = self::collect_photo_alt_pairs( $properties );
		if ( empty( $pairs ) ) {
			return;
		}

		foreach ( $pairs as $pair ) {
			$url = $pair['url'];
			if ( '' === $url ) {
				continue;
			}

			$attachment_id = (int) attachment_url_to_postid( $url );
			if ( $attachment_id <= 0 ) {
				continue;
			}

			if ( ! self::actor_owns_post_attachment( $attachment_id, $post_id ) ) {
				continue;
			}

			if ( ! wp_attachment_is_image( $attachment_id ) ) {
				continue;
			}

			/**
			 * Filters whether Outpost sets a featured image from the first photo.
			 *
			 * Return false to leave the thumbnail unset, for sites whose theme
			 * renders the featured image alongside the body and would show the
			 * same picture twice.
			 *
			 * @since 1.0.4
			 *
			 * @param bool $enabled       Whether to set the thumbnail. Default true.
			 * @param int  $post_id       Post being published.
			 * @param int  $attachment_id Attachment that would become the thumbnail.
			 */
			if ( ! apply_filters( 'outpost_set_featured_image', true, $post_id, $attachment_id ) ) {
				return;
			}

			set_post_thumbnail( $post_id, $attachment_id );
			return;
		}
	}

	/**
	 * Bridge: `mp-place-name` → `_outpost_place_name` post meta.
	 *
	 * Outpost-controlled custom property paired with the standard `location`
	 * h-entry property. The PWA composer's GeocodePicker collects two halves
	 * of a location:
	 *
	 *   - `location: geo:lat,lon` — RFC 5870 geo URI from OpenStreetMap.
	 *     Stored by the Micropub plugin in its standard `geo_*` post meta.
	 *   - `mp-place-name` — free-text venue name, optionally auto-filled
	 *     from the OSM `display_name` but always editable. Stored here as
	 *     `_outpost_place_name` so themes can render "📍 at <venue>".
	 *
	 * Runs unconditionally — every Outpost-originated post can carry a
	 * place name regardless of post kind. Deletes the meta key when the
	 * incoming property is empty so a venue tag can be removed by a
	 * subsequent edit.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_place_name( int $post_id, array $properties ): void {
		$raw = self::scalar( $properties, 'mp-place-name' );
		if ( null === $raw ) {
			return;
		}
		$clean = sanitize_text_field( $raw );
		if ( '' === $clean ) {
			delete_post_meta( $post_id, '_outpost_place_name' );
			return;
		}
		update_post_meta( $post_id, '_outpost_place_name', $clean );
	}

	/**
	 * Bridge: `mp-categories[]` → wp_set_post_categories(), with auto-create.
	 *
	 * Each value is looked up by name, then by slug, in the `category`
	 * taxonomy. Existing terms are reused; new terms are created on the
	 * fly via wp_insert_term. When the post holds only core's fallback
	 * category and the request did not name it, the resolved categories
	 * replace that fallback. Otherwise they append so categories the
	 * Micropub plugin already assigned stay in place.
	 *
	 * Runs unconditionally — `category` is a core WordPress taxonomy on
	 * every site, no companion-plugin gating needed.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_categories( int $post_id, array $properties ): void {
		$raw = $properties['mp-categories'] ?? null;
		if ( null === $raw ) {
			return;
		}
		$names = is_array( $raw ) ? $raw : array( $raw );
		$ids   = array();
		foreach ( $names as $candidate ) {
			if ( ! is_string( $candidate ) ) {
				continue;
			}
			$clean = sanitize_text_field( $candidate );
			if ( '' === $clean ) {
				continue;
			}
			$term = get_term_by( 'name', $clean, 'category' );
			if ( ! $term instanceof \WP_Term ) {
				$term = get_term_by( 'slug', sanitize_title( $clean ), 'category' );
			}
			if ( $term instanceof \WP_Term ) {
				$ids[] = (int) $term->term_id;
				continue;
			}
			// Assigning an existing term rides on the post's own capability,
			// but creating one is a taxonomy mutation core gates separately.
			if ( ! current_user_can( 'manage_categories' ) ) {
				continue;
			}
			$created = wp_insert_term( $clean, 'category' );
			if ( ! is_wp_error( $created ) && isset( $created['term_id'] ) ) {
				$ids[] = (int) $created['term_id'];
			}
		}
		if ( empty( $ids ) ) {
			return;
		}
		$current = wp_get_post_categories( $post_id );
		$current = is_array( $current ) ? array_map( 'intval', $current ) : array();
		$core    = (int) get_option( 'default_category' );
		$append  = array( $core ) !== $current || in_array( $core, $ids, true ) || self::request_names_category( $properties, $core );
		wp_set_post_categories( $post_id, $ids, $append );
	}

	/**
	 * Whether the standard Micropub category property names a category.
	 *
	 * @param array<string, mixed> $properties Flat properties map.
	 * @param int                  $term_id    Category term ID to match.
	 */
	private static function request_names_category( array $properties, int $term_id ): bool {
		$raw    = $properties['category'] ?? null;
		$values = is_array( $raw ) ? $raw : array( $raw );
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			$term = get_category_by_slug( sanitize_title( $value ) );
			if ( $term instanceof \WP_Term && $term_id === (int) $term->term_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bridge: the site's default categories and tags, for a request that
	 * named none (Outpost > Settings > Composer defaults).
	 *
	 * The composer pre-selects the defaults, so a post from it normally
	 * carries them explicitly and this does nothing. It covers the rest:
	 * the composer with the pickers cleared, the iOS Shortcut, any other
	 * Micropub client. Without it an untagged post gets WordPress's own
	 * Settings > Writing default category, which is not what a site that
	 * configured Outpost defaults asked for.
	 *
	 * Categories apply only when the request carried no `mp-categories`,
	 * the post holds nothing but core's fallback category (or none), and
	 * `category[]` did not name that fallback. They replace rather than
	 * append, so an unrequested core fallback doesn't ride along. Tags
	 * append only when the request carried no `category[]` at all.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_default_terms( int $post_id, array $properties ): void {
		if ( ! class_exists( 'Outpost_Settings' ) ) {
			return;
		}

		if ( ! self::has_property( $properties, 'mp-categories' ) ) {
			$ids = Outpost_Settings::default_category_ids();
			if ( ! empty( $ids ) ) {
				$current = wp_get_post_categories( $post_id );
				$current = is_array( $current ) ? array_map( 'intval', $current ) : array();
				$core    = (int) get_option( 'default_category' );
				if ( empty( $current ) || ( array( $core ) === $current && ! self::request_names_category( $properties, $core ) ) ) {
					wp_set_post_categories( $post_id, $ids, false );
				}
			}
		}

		if ( ! self::has_property( $properties, 'category' ) ) {
			$tags = Outpost_Settings::default_tag_names();
			if ( ! empty( $tags ) ) {
				wp_set_post_terms( $post_id, $tags, 'post_tag', true );
			}
		}
	}

	/**
	 * Extract the properties array from a Micropub input shape.
	 *
	 * Form-encoded Micropub posts arrive as a flat associative array;
	 * JSON Micropub uses a nested `properties` key. We accept either.
	 *
	 * @param array<string, mixed> $input Micropub input shape.
	 * @return array<string, mixed> Flat properties map (string keys → mixed values).
	 */
	private static function extract_properties( array $input ): array {
		if ( isset( $input['properties'] ) && is_array( $input['properties'] ) ) {
			return $input['properties'];
		}
		return $input;
	}

	/**
	 * Bridge: `mp-post-format` → wp_set_post_format(), with auto-inference.
	 *
	 * Two paths:
	 *
	 *   1. Explicit user choice (via the More pull-out's Post Format
	 *      selector) — `mp-post-format` is set; we validate against
	 *      `get_post_format_slugs()` and apply.
	 *   2. Auto-inference from h-entry signals — when the user didn't
	 *      pick a format, we read the Micropub properties to figure out
	 *      what kind of post this is (a like, photo, listen, etc.) and
	 *      map that to the right WordPress Post Format.
	 *
	 * The auto-inference matters for POSSE: when the user posts from
	 * Outpost and the Post Kinds plugin sets the IndieWeb kind taxonomy
	 * from the same h-entry signals, this bridge sets the matching
	 * WordPress Post Format in parallel. Downstream POSSE plugins
	 * (Bridgy, ActivityPub variants, Mastodon Autopost) then have both
	 * IndieWeb kinds and WP formats to render against — each picks
	 * whichever it's wired for.
	 *
	 * Only runs when Post Formats for Block Themes is active.
	 *
	 * After applying the format, mark it manual via the PFBT detector
	 * (coordination contract C1) so PFBT's re-enabled auto-detection on
	 * `save_post` does not override Outpost's choice on future saves of
	 * the same post.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_post_format( int $post_id, array $properties ): void {
		if ( 'active' !== Outpost_Companion_Detector::is_post_formats_active() ) {
			return;
		}
		$valid = array_keys( get_post_format_slugs() );

		$explicit = self::scalar( $properties, 'mp-post-format' );
		if ( null !== $explicit ) {
			if ( in_array( $explicit, $valid, true ) ) {
				set_post_format( $post_id, 'standard' === $explicit ? '' : $explicit );
				self::mark_format_manual( $post_id );
			}
			return;
		}

		$inferred = self::infer_post_format( $properties );
		if ( null === $inferred ) {
			return;
		}
		if ( ! in_array( $inferred, $valid, true ) ) {
			return;
		}
		set_post_format( $post_id, 'standard' === $inferred ? '' : $inferred );
		self::mark_format_manual( $post_id );
	}

	/**
	 * Mark PFBT's manual-format flag so the detector respects Outpost's choice.
	 *
	 * Coordination contract C1 with `PFBT_Format_Detector` (auto-detection
	 * re-enabled in PFBT v2.3.0+). Outpost's `apply_post_format` runs at
	 * `after_micropub` priority 20 — by then the Micropub plugin's
	 * `wp_insert_post` has already fired `save_post`, so PFBT's detector
	 * may have applied a content-derived format on first save. After
	 * Outpost overrides with `mp-post-format` or its own inference, this
	 * call locks in that choice: subsequent saves (user edits, sync
	 * refreshes) see the manual flag and PFBT skips applying its detected
	 * format. The audit meta `_pfbt_format_detected` continues to record
	 * what the content suggests, so divergence is visible without breaking
	 * the user-facing format.
	 *
	 * `class_exists` guard: PFBT may be active under an older version that
	 * lacks the `mark_as_manual` API. Calling without the guard would fail
	 * autoloading on those installs. The companion-detection check at the
	 * top of `apply_post_format` already confirmed the plugin is active;
	 * the class check confirms the API surface.
	 *
	 * Idempotent: marking an already-manual post is a no-op.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function mark_format_manual( int $post_id ): void {
		if ( class_exists( '\PFBT_Format_Detector' ) ) {
			\PFBT_Format_Detector::mark_as_manual( $post_id );
		}
	}

	/**
	 * Infer the WordPress Post Format from Micropub h-entry signals.
	 *
	 * Mapping rules (first match wins):
	 *
	 *   like-of / repost-of / bookmark-of  → link
	 *   photo (array, len > 1)             → gallery
	 *   photo (string or array len 1)      → image
	 *   listen-of                          → audio
	 *   watch-of                           → video
	 *   in-reply-to + short content        → status
	 *   in-reply-to (no content)           → status
	 *   name (article)                     → standard
	 *   content only (no name)             → status
	 *
	 * Returns null when nothing maps — caller leaves the format unset.
	 *
	 * The threshold for "short content" (status vs standard) is 280
	 * characters — Twitter/Mastodon's classic post-length convention.
	 *
	 * @param array<string, mixed> $properties Flat properties map.
	 * @return string|null Format slug, or null when unmapped.
	 */
	private static function infer_post_format( array $properties ): ?string {
		if ( self::has_property( $properties, 'like-of' )
			|| self::has_property( $properties, 'repost-of' )
			|| self::has_property( $properties, 'bookmark-of' ) ) {
			return 'link';
		}

		$photo = $properties['photo'] ?? null;
		if ( null !== $photo ) {
			// Dedupe before counting. The upstream Micropub plugin
			// enriches `$input['photo']` post-sideload — Outpost-uploaded
			// photos arrive as `photo[]=url-1&...` but by the time this
			// hook runs the array may contain each URL twice (original +
			// canonical, both resolving to the same local URL). Without
			// dedupe, a single-photo post misclassifies as 'gallery'
			// because the doubled count is 2.
			if ( is_array( $photo ) ) {
				$unique = array_values(
					array_unique(
						array_filter(
							$photo,
							static fn ( $v ): bool => is_string( $v ) && '' !== $v
						)
					)
				);
				if ( count( $unique ) > 1 ) {
					return 'gallery';
				}
			}
			return 'image';
		}

		if ( self::has_property( $properties, 'listen-of' ) ) {
			return 'audio';
		}
		if ( self::has_property( $properties, 'watch-of' ) ) {
			return 'video';
		}
		if ( self::has_property( $properties, 'in-reply-to' ) ) {
			return 'status';
		}
		if ( self::has_property( $properties, 'name' ) ) {
			return 'standard';
		}

		$content = self::scalar( $properties, 'content' );
		if ( null !== $content && '' !== trim( $content ) ) {
			return strlen( $content ) <= 280 ? 'status' : 'standard';
		}

		return null;
	}

	/**
	 * Whether a property is present and non-empty.
	 *
	 * Mirrors how the Post Kinds plugin checks h-entry signals — empty
	 * string and empty array both count as absent.
	 *
	 * @param array<string, mixed> $properties Flat properties map.
	 * @param string               $key        Property key.
	 * @return bool
	 */
	private static function has_property( array $properties, string $key ): bool {
		if ( ! array_key_exists( $key, $properties ) ) {
			return false;
		}
		$value = $properties[ $key ];
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}
		if ( is_string( $value ) ) {
			return '' !== trim( $value );
		}
		return null !== $value;
	}

	/**
	 * Bridge: `mp-yoast-focuskw` → postmeta `_yoast_wpseo_focuskw`.
	 *
	 * Only runs when Yoast SEO is active. Sanitized as plain text and
	 * length-capped to match Yoast's own UI. Empty string deletes.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_yoast_focuskw( int $post_id, array $properties ): void {
		if ( 'active' !== Outpost_Companion_Detector::is_yoast_active() ) {
			return;
		}
		$value = self::scalar( $properties, 'mp-yoast-focuskw' );
		if ( null === $value ) {
			return;
		}
		$clean = sanitize_text_field( $value );
		if ( '' === $clean ) {
			delete_post_meta( $post_id, '_yoast_wpseo_focuskw' );
			return;
		}
		if ( strlen( $clean ) > self::FOCUSKW_MAX_LENGTH ) {
			$clean = substr( $clean, 0, self::FOCUSKW_MAX_LENGTH );
		}
		update_post_meta( $post_id, '_yoast_wpseo_focuskw', $clean );
	}

	/**
	 * Bridge: `mp-xfn` → postmeta `_outpost_xfn`.
	 *
	 * Stores the user's selected XFN relationships (as a JSON-encoded
	 * structure: `{"target": "<url>", "rels": ["friend", "met"]}`) under
	 * a single postmeta key. The Link Extension for XFN plugin can read
	 * this in a future Phase F adapter to inject `rel` attributes when
	 * the post renders. For now the data is captured so it isn't lost
	 * between Micropub post and eventual rendering integration.
	 *
	 * Only runs when Link Extension for XFN is active. Each rel is
	 * validated against the XFN spec list; any unrecognized value is
	 * silently dropped.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $properties Flat properties map.
	 */
	private static function apply_xfn( int $post_id, array $properties ): void {
		if ( 'active' !== Outpost_Companion_Detector::is_xfn_active() ) {
			return;
		}
		$rels_raw = $properties['mp-xfn'] ?? null;
		if ( null === $rels_raw ) {
			return;
		}
		$rels_array = is_array( $rels_raw ) ? $rels_raw : array( $rels_raw );
		$rels_clean = array_values(
			array_filter(
				array_map( 'strval', $rels_array ),
				static fn( string $rel ): bool => in_array( $rel, self::XFN_RELS, true )
			)
		);
		$target     = self::scalar( $properties, 'mp-xfn-target' );

		if ( empty( $rels_clean ) ) {
			delete_post_meta( $post_id, '_outpost_xfn' );
			return;
		}

		update_post_meta(
			$post_id,
			'_outpost_xfn',
			wp_json_encode(
				array(
					'target' => is_string( $target ) ? esc_url_raw( $target ) : '',
					'rels'   => $rels_clean,
				)
			)
		);
	}

	/**
	 * Read a property as a single string scalar.
	 *
	 * Micropub form-encoded properties arrive as either a string or a
	 * single-element array (per WordPress's $_POST normalization). JSON
	 * Micropub always wraps in an array. Either way, we want the first
	 * non-empty value or null.
	 *
	 * @param array<string, mixed> $properties Flat properties map.
	 * @param string               $key        Property key.
	 * @return string|null
	 */
	private static function scalar( array $properties, string $key ): ?string {
		if ( ! array_key_exists( $key, $properties ) ) {
			return null;
		}
		$value = $properties[ $key ];
		if ( is_array( $value ) ) {
			$value = $value[0] ?? null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		return $value;
	}
}
