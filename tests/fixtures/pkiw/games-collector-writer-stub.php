<?php
/**
 * Stand-in for Post Kinds' `PKIW\Integrations\Games_Collector_Writer`.
 *
 * Answers the way post-kinds-for-indieweb `2f979840` (#652) does, from its
 * `includes/integrations/class-games-collector-writer.php`:
 *
 * - `gate()` returns the first closed gate's `WP_Error`, or null.
 * - `create_draft()` checks the gates, then keys the write by rule 4,
 *   `(source, first ID or "title:" plus the lowercased title)`. A repeated
 *   key returns `existing` with the first record. A BGG `boardgame` or
 *   `boardgameexpansion` ID already in the catalog returns `match` and
 *   writes nothing, unless `new_copy` is true. A held key answers
 *   `pkiw_catalog_busy`.
 *
 * The stand-in holds its catalog in static arrays and never calls
 * WordPress, so a test can count the drafts it "created". Tests load it in
 * a separate process; the main test process never defines this class.
 *
 * @package Outpost\Tests
 */

declare(strict_types=1);

namespace PKIW\Integrations;

final class Games_Collector_Writer {

	// Closed gate, or null when every gate is open.
	public static ?\WP_Error $gate = null;

	// Number of `gate()` calls.
	public static int $gate_calls = 0;

	// Every request `create_draft()` received, in order.
	public static array $calls = array();

	// Rule-4 key → first record.
	public static array $keys = array();

	// BGG ID → oldest catalog record with it.
	public static array $catalog = array();

	// Drafts this stand-in created, by post ID.
	public static array $created = array();

	// Next post ID to hand out.
	public static int $next_id = 9000201;

	// Number of following calls that answer busy.
	public static int $busy = 0;

	/**
	 * Reset every static.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$gate       = null;
		self::$gate_calls = 0;
		self::$calls      = array();
		self::$keys       = array();
		self::$catalog    = array();
		self::$created    = array();
		self::$next_id    = 9000201;
		self::$busy       = 0;
	}

	/**
	 * @return \WP_Error|null
	 */
	public static function gate(): ?\WP_Error {
		++self::$gate_calls;
		return self::$gate;
	}

	/**
	 * @param array<string, mixed> $request Write request.
	 * @return array{status: string, post_id: int}|\WP_Error
	 */
	public static function create_draft( array $request ) {
		self::$calls[] = $request;
		if ( null !== self::$gate ) {
			return self::$gate;
		}
		if ( self::$busy > 0 ) {
			--self::$busy;
			return new \WP_Error( 'pkiw_catalog_busy', 'This catalog record is being created. Try again in a moment.', array( 'status' => 409 ) );
		}

		$ids   = is_array( $request['game_ref']['ids'] ?? null ) ? $request['game_ref']['ids'] : array();
		$first = $ids[0] ?? null;
		$work  = is_string( $first ) ? $first : ( is_array( $first ) ? implode( ':', $first ) : 'title:' . strtolower( (string) $request['title'] ) );
		$key   = 'uuid:' . strtolower( (string) $request['source'] ) . '|' . $work;

		if ( isset( self::$keys[ $key ] ) ) {
			return array(
				'status'  => 'existing',
				'post_id' => self::$keys[ $key ],
			);
		}

		$bgg = '';
		if ( 1 === preg_match( '/^bgg:(boardgame|boardgameexpansion):([1-9][0-9]*)$/', $work, $m ) ) {
			$bgg = $m[2];
		}
		if ( '' !== $bgg && true !== ( $request['new_copy'] ?? false ) && isset( self::$catalog[ $bgg ] ) ) {
			return array(
				'status'  => 'match',
				'post_id' => self::$catalog[ $bgg ],
			);
		}

		$post_id                   = self::$next_id++;
		self::$keys[ $key ]        = $post_id;
		self::$created[ $post_id ] = $request;
		if ( '' !== $bgg && ! isset( self::$catalog[ $bgg ] ) ) {
			self::$catalog[ $bgg ] = $post_id;
		}

		return array(
			'status'  => 'created',
			'post_id' => $post_id,
		);
	}
}
