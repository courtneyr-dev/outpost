<?php
/**
 * Outpost_Share_Target_Controller
 *
 * Handles the existing `/post/share-target` route as a real
 * dispatcher. Web Share Target Level 2 POSTs share data here; this
 * controller extracts the URL via the priority chain, runs it
 * through `Outpost_Source_Detector::dispatch`, and 303-redirects to
 * the composer.
 *
 * GET requests with no share parameters fall through to the existing
 * `Outpost_PWA_Shell::render()` so direct navigation to /post/share-target
 * still loads the composer with its existing client-side fallback.
 *
 * Auth: dispatch runs WITHOUT requiring a WordPress cookie session. On
 * phones the PWA authenticates via IndieAuth bearer tokens in IndexedDB,
 * and an OS-initiated share navigation cannot carry an Authorization
 * header — so a cookie gate here 401'd every share fired from a phone's
 * share sheet (desktop only worked when a wp-admin cookie happened to
 * ride along). The route is a pure same-origin redirect computation:
 * it reads, writes, and fetches nothing for any user, signed in or not,
 * so the share fields are untrusted text that only shapes the redirect.
 * The composer the redirect lands on enforces its own auth and asks the
 * person before it fetches or saves anything.
 *
 * @package Outpost
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outpost_Share_Target_Controller {

	/** Most bytes of the encoded note-redirect query (T10-S4-18). */
	public const NOTE_QUERY_MAX_BYTES = 6000;

	/** Most encoded bytes of the shared title in that query. */
	private const NOTE_TITLE_MAX_BYTES = 1000;

	/** Post types a bookmarklet can ask for (Outpost_Admin_Page and the About tab build them). */
	private const BOOKMARKLET_VARIANTS = array( 'reply', 'like', 'repost', 'bookmark' );

	/**
	 * Handle the inbound share-target request. Called from
	 * Outpost_Route_Handler::dispatch() when the route matches
	 * `/post/share-target`.
	 *
	 * Halts the WP request lifecycle on its own (via `halt()`) when
	 * it issues a redirect; returns control to the caller (which
	 * then renders the PWA shell) when no share data is present.
	 */
	public static function handle_request(): void {
		$payload = self::read_payload();
		$url     = Outpost_Source_Detector::extract_url_from_payload( $payload );

		// No URL detected anywhere AND no share text — either direct
		// navigation to /post/share-target (let the caller render the PWA
		// shell) or a photo share that reached PHP because no service
		// worker intercepted it. The file can't be kept here without a
		// session and is never read; land the composer on the Photo tab
		// so the user picks the picture again from the library.
		if ( null === $url && empty( $payload['title'] ) && empty( $payload['text'] ) ) {
			if ( self::has_shared_files() ) {
				self::redirect( Outpost_Source_Detector::COMPOSER_PATH . '?mode=photo' );
			}
			return;
		}

		if ( null === $url ) {
			// Share-text-only: open Note mode with title + text pre-filled,
			// no source URL.
			self::redirect( self::build_note_redirect( $payload ) );
			return;
		}

		// A bookmarklet names the post type itself, so the source doesn't get
		// to choose. Only when the page's own address arrived: a link found in
		// the title or selection is some other page.
		if ( '' !== $payload['variant'] && $url === $payload['url'] ) {
			self::redirect( self::build_bookmarklet_redirect( $payload ) );
			return;
		}

		$context  = self::build_context();
		$decision = Outpost_Source_Detector::dispatch( $url, $context );

		self::redirect( (string) $decision['redirect_url'] );
	}

	/**
	 * Read the share payload from the inbound request. Web Share
	 * Target Level 2 POSTs multipart/form-data with title/text/url
	 * fields; Level 1 GETs the same fields as query string. We
	 * accept both shapes and merge GET + POST so the controller is
	 * agnostic to which level the browser uses.
	 *
	 * `variant` comes only from Outpost's bookmarklets, in the query string.
	 * Anything but one of their four types reads as ''.
	 *
	 * @return array{title:string, text:string, url:string, variant:string}
	 */
	private static function read_payload(): array {
		// Each field is sanitized in the expression that reads it: POST when it
		// holds a non-empty string, otherwise GET. sanitize_shared_text() cleans
		// the free text; sanitize_shared_url_field() keeps a validated URL, or
		// legacy prose whose link extract_url_from_payload() validates with the
		// URL-only sanitize_shared_url() (T10-S3-13 v1.1, F-14). Both return ''
		// for anything but a string, such as an array-shaped `?url[]=`. Core's
		// sanitizers don't fit here: sanitize_text_field() drops percent
		// escapes, and the KSES filter encodes the `&` a URL query needs.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Web Share Target spec: nonces don't apply to OS-initiated share intents.
		// Plugin Check doesn't know these two sanitizers, so each read below
		// carries its own InputNotSanitized ignore naming the one that runs.
		$title   = isset( $_POST['title'] ) && is_string( $_POST['title'] ) && '' !== $_POST['title']
			? Outpost_Source_Detector::sanitize_shared_text( wp_unslash( $_POST['title'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_text().
			: ( isset( $_GET['title'] ) ? Outpost_Source_Detector::sanitize_shared_text( wp_unslash( $_GET['title'] ) ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_text().
		$text    = isset( $_POST['text'] ) && is_string( $_POST['text'] ) && '' !== $_POST['text']
			? Outpost_Source_Detector::sanitize_shared_text( wp_unslash( $_POST['text'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_text().
			: ( isset( $_GET['text'] ) ? Outpost_Source_Detector::sanitize_shared_text( wp_unslash( $_GET['text'] ) ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_text().
		$url     = isset( $_POST['url'] ) && is_string( $_POST['url'] ) && '' !== $_POST['url']
			? Outpost_Source_Detector::sanitize_shared_url_field( wp_unslash( $_POST['url'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_url_field().
			: ( isset( $_GET['url'] ) ? Outpost_Source_Detector::sanitize_shared_url_field( wp_unslash( $_GET['url'] ) ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_shared_url_field().
		$variant = isset( $_GET['variant'] ) && is_string( $_GET['variant'] ) ? sanitize_key( wp_unslash( $_GET['variant'] ) ) : '';
		// phpcs:enable
		return array(
			'title'   => $title,
			'text'    => $text,
			'url'     => $url,
			'variant' => in_array( $variant, self::BOOKMARKLET_VARIANTS, true ) ? $variant : '',
		);
	}

	/**
	 * Whether the request carried at least one uploaded file — the Web
	 * Share Target Level 2 `files` param. The upload itself is never
	 * touched here; this only decides which composer tab opens.
	 *
	 * @return bool
	 */
	private static function has_shared_files(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Web Share Target spec; nonces don't apply to OS-initiated share intents.
		return ! empty( $_FILES );
	}

	/**
	 * Build the per-request context array. Telemetry-only — never
	 * branches dispatch logic.
	 *
	 * @return array<string,mixed>
	 */
	private static function build_context(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only User-Agent inspection; not authenticated state.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( Outpost_Request_Headers::server_string( 'REQUEST_METHOD' ) ) : 'GET';
		$ua     = isset( $_SERVER['HTTP_USER_AGENT'] ) ? Outpost_Request_Headers::server_string( 'HTTP_USER_AGENT' ) : '';
		// phpcs:enable
		$platform = 'unknown';
		if ( false !== stripos( $ua, 'iphone' ) || false !== stripos( $ua, 'ipad' ) ) {
			$platform = 'ios';
		} elseif ( false !== stripos( $ua, 'android' ) ) {
			$platform = 'android';
		}
		// Web Share Target spec; nonces don't apply to OS-initiated share intents.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$has_files = ! empty( $_FILES );
		return array(
			'method'    => 'POST' === $method ? 'POST' : 'GET',
			'platform'  => $platform,
			'shortcut'  => false,
			'has_files' => $has_files,
			'origin'    => 'share-target',
		);
	}

	/**
	 * The longest whole-character prefix of $value whose rawurlencode()
	 * form fits in $max_bytes.
	 *
	 * @param string $value     Text to shorten.
	 * @param int    $max_bytes Encoded-byte limit.
	 */
	private static function fit_encoded( string $value, int $max_bytes ): string {
		if ( $max_bytes <= 0 ) {
			return '';
		}
		if ( strlen( rawurlencode( $value ) ) <= $max_bytes ) {
			return $value;
		}
		$low  = 0;
		$high = mb_strlen( $value );
		while ( $low < $high ) {
			$mid = intdiv( $low + $high + 1, 2 );
			if ( strlen( rawurlencode( mb_substr( $value, 0, $mid ) ) ) <= $max_bytes ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}
		return mb_substr( $value, 0, $low );
	}

	/**
	 * Build a redirect URL for the share-text-only flow (Note mode
	 * with title + text pre-filled, no source URL).
	 *
	 * @param array<string,string> $payload The share payload.
	 * @return string
	 */
	private static function build_note_redirect( array $payload ): string {
		return Outpost_Source_Detector::COMPOSER_PATH . '?' . self::build_query( array( 'mode' => 'note' ), $payload );
	}

	/**
	 * Build a redirect URL for a bookmarklet: the Reply tab with the asked-for
	 * type, the page's address, its title and the selected text.
	 *
	 * @param array<string,string> $payload The share payload, with a known variant.
	 * @return string
	 */
	private static function build_bookmarklet_redirect( array $payload ): string {
		$args = array(
			'picker'  => 'reply',
			'default' => $payload['variant'],
			'url'     => $payload['url'],
		);
		return home_url( Outpost_Source_Detector::COMPOSER_PATH ) . '?' . self::build_query( $args, $payload );
	}

	/**
	 * Encode $args, then the shared title and text in what room is left.
	 *
	 * One encoded-byte budget covers the whole query (T10-S4-18): the title
	 * gets at most NOTE_TITLE_MAX_BYTES, the text the rest, each cut at a
	 * whole character so the composer gets valid UTF-8. $args are never cut;
	 * a long address can leave no room for the title or text.
	 *
	 * @param array<string,string> $args    Query args to send whole.
	 * @param array<string,string> $payload The share payload.
	 * @return string
	 */
	private static function build_query( array $args, array $payload ): string {
		$query = array();
		foreach ( $args as $key => $value ) {
			$query[] = rawurlencode( $key ) . '=' . rawurlencode( $value );
		}
		$budget = self::NOTE_QUERY_MAX_BYTES - strlen( implode( '&', $query ) . '&title=&text=' );
		$title  = rawurlencode( self::fit_encoded( $payload['title'], min( self::NOTE_TITLE_MAX_BYTES, $budget ) ) );
		$text   = rawurlencode( self::fit_encoded( $payload['text'], $budget - strlen( $title ) ) );
		if ( ! empty( $title ) ) {
			$query[] = 'title=' . $title;
		}
		if ( ! empty( $text ) ) {
			$query[] = 'text=' . $text;
		}
		return implode( '&', $query );
	}

	/**
	 * Test-only override for the redirect side-effect. When non-null,
	 * `redirect()` calls this with `(url, status)` instead of
	 * `wp_safe_redirect()`. Production never sets this; integration
	 * tests use it to capture the redirect URL without relying on the
	 * `wp_redirect` filter (which never fires under
	 * `OUTPOST_TESTING_PWA_SHELL` because `wp_safe_redirect()` is
	 * skipped — the failure mode that produced the
	 * 2026-05-09 review-theater incident).
	 *
	 * Pattern mirrors gotcha #10's `set_payload_source_for_tests` on
	 * the former `Outpost_Shortcut_Controller` (PR #74; removed in 1.0.27). See
	 * `docs/dev/integration-test-gotchas.md`.
	 *
	 * @var callable|null
	 */
	private static $redirect_callback_for_tests = null;

	/**
	 * Test seam: override the redirect side-effect. Pass null to clear
	 * (must be cleared in tearDown to avoid leakage across tests).
	 * Production code MUST NOT call this method.
	 *
	 * @param callable|null $callback Callable receiving (string $url, int $status).
	 */
	public static function set_redirect_callback_for_tests( ?callable $callback ): void {
		self::$redirect_callback_for_tests = $callback;
	}

	/**
	 * Send a redirect to the composer URL and halt the request.
	 *
	 * @param string $url Target URL.
	 */
	private static function redirect( string $url ): void {
		if ( null !== self::$redirect_callback_for_tests ) {
			call_user_func( self::$redirect_callback_for_tests, $url, 303 );
		} elseif ( ! defined( 'OUTPOST_TESTING_PWA_SHELL' ) ) {
			wp_safe_redirect( $url, 303 );
		}
		Outpost_PWA_Shell::halt();
	}
}
