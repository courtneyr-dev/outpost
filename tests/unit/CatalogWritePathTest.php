<?php
/**
 * Outpost's only catalog write path is Post Kinds' writer.
 *
 * Games Collector contract §3 (decision 10) and §5: Outpost writes no
 * `gc_game` post and no Games Collector meta. It calls
 * `PKIW\Integrations\Games_Collector_Writer` and nothing else. This test
 * reads every shipped PHP file as tokens and every shipped PWA and editor
 * script as text, so a comment that names the post type passes while code
 * that names it fails:
 *
 * 1. No PHP string literal or identifier names the `gc_game` post type or
 *    starts a `_gc_` meta key. Without either, no core write function can
 *    target a catalog record.
 * 2. Only `includes/class-collection-endpoint.php` names the writer class.
 * 3. No PWA or editor script contains either name at all.
 *
 * The runtime half (the endpoint calls `gate()` and `create_draft()` and no
 * core write function) is in CollectionEndpointTest.
 *
 * @package Outpost\Tests\Unit
 */

declare(strict_types=1);

namespace Outpost\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class CatalogWritePathTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/** The one file allowed to name the writer. */
	private const WRITER_CALLER = 'includes/class-collection-endpoint.php';

	/** Catalog names no Outpost code may carry. */
	private const CATALOG_PATTERN = '/gc_game|(?<![A-Za-z0-9])_gc_/';

	/**
	 * Shipped files under the given roots with the given extensions, test
	 * and story files excluded. Relative paths, sorted.
	 *
	 * @param array<int, string> $roots
	 * @param array<int, string> $extensions
	 * @return array<int, string>
	 */
	private static function files( array $roots, array $extensions ): array {
		$out = array();
		foreach ( $roots as $root ) {
			$path = self::ROOT . '/' . $root;
			if ( is_file( $path ) ) {
				$out[] = $root;
				continue;
			}
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, RecursiveDirectoryIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				$relative = $root . substr( $file->getPathname(), strlen( $path ) );
				if ( ! in_array( $file->getExtension(), $extensions, true ) ) {
					continue;
				}
				if ( 1 === preg_match( '/\.(test|stories)\.[a-z]+$/', $relative ) ) {
					continue;
				}
				$out[] = $relative;
			}
		}
		sort( $out );
		return $out;
	}

	/** @return array<int, string> */
	private static function php_files(): array {
		return self::files( array( 'outpost.php', 'uninstall.php', 'includes', 'admin' ), array( 'php' ) );
	}

	/**
	 * Code tokens (strings and identifiers) of a PHP file, comments left out.
	 *
	 * @return array<int, array{0: string, 1: int}> Token text and line.
	 */
	private static function code_tokens( string $relative ): array {
		$code   = (string) file_get_contents( self::ROOT . '/' . $relative );
		$tokens = array();
		foreach ( token_get_all( $code ) as $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_INLINE_HTML ), true ) ) {
				continue;
			}
			$tokens[] = array( $token[1], $token[2] );
		}
		return $tokens;
	}

	public function test_the_scan_reads_the_files_that_ship(): void {
		$php = self::php_files();
		$this->assertContains( 'outpost.php', $php );
		$this->assertContains( self::WRITER_CALLER, $php, 'The collection endpoint must be among the scanned files.' );
		$this->assertContains( 'includes/class-media-lookup-endpoint.php', $php );
		$this->assertGreaterThan( 100, count( $php ), 'Fewer PHP files than expected: the scan is not reading includes/.' );

		$scripts = self::files( array( 'pwa/src', 'src' ), array( 'ts', 'tsx', 'js', 'jsx' ) );
		$this->assertContains( 'pwa/src/lib/collection.ts', $scripts );
		$this->assertContains( 'pwa/src/components/add-to-collection.tsx', $scripts );
		$this->assertGreaterThan( 50, count( $scripts ) );
	}

	public function test_no_php_code_names_the_catalog_post_type_or_its_meta(): void {
		$hits = array();
		foreach ( self::php_files() as $file ) {
			foreach ( self::code_tokens( $file ) as [ $text, $line ] ) {
				if ( 1 === preg_match( self::CATALOG_PATTERN, $text ) ) {
					$hits[] = $file . ':' . $line . ' ' . $text;
				}
			}
		}
		$this->assertSame( array(), $hits, 'Outpost code must not name gc_game or a Games Collector meta key; call Post Kinds instead.' );
	}

	public function test_only_the_collection_endpoint_names_the_writer(): void {
		$named = array();
		foreach ( self::php_files() as $file ) {
			foreach ( self::code_tokens( $file ) as [ $text ] ) {
				if ( false !== strpos( $text, 'Games_Collector_Writer' ) ) {
					$named[ $file ] = true;
				}
			}
		}
		$this->assertSame( array( self::WRITER_CALLER ), array_keys( $named ) );
	}

	public function test_the_endpoint_calls_only_the_writers_gate_and_create_draft(): void {
		$tokens = self::code_tokens( self::WRITER_CALLER );
		$calls  = array();
		foreach ( $tokens as $i => [ $text ] ) {
			if ( '::' === $text && isset( $tokens[ $i - 1 ], $tokens[ $i + 1 ] ) && '$writer' === $tokens[ $i - 1 ][0] ) {
				$calls[] = $tokens[ $i + 1 ][0];
			}
		}
		sort( $calls );
		$this->assertSame( array( 'create_draft', 'gate' ), $calls );
	}

	public function test_no_pwa_or_editor_script_names_the_catalog(): void {
		$hits = array();
		foreach ( self::files( array( 'pwa/src', 'src' ), array( 'ts', 'tsx', 'js', 'jsx' ) ) as $file ) {
			foreach ( (array) file( self::ROOT . '/' . $file ) as $n => $line ) {
				if ( 1 === preg_match( self::CATALOG_PATTERN, (string) $line ) ) {
					$hits[] = $file . ':' . ( $n + 1 );
				}
			}
		}
		$this->assertSame( array(), $hits );
	}
}
