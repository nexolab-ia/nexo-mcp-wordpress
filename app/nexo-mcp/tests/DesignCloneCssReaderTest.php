<?php
/**
 * Pruebas del lector de CSS del clonado: coste lineal y topes.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\CssReader;

/**
 * Formas hostiles al tope de 512 KB, tope de reglas y plazo.
 */
final class DesignCloneCssReaderTest extends NexoTestCase {

	/**
	 * Hoja hostil de la forma pedida (se arma al usarla: un data provider dejaría 2 MB vivos toda la suite).
	 *
	 * @param string $shape Forma.
	 */
	private function hostile( string $shape ): string {
		return array(
			'semicolons then one block'  => static fn(): string => str_repeat( ';', CssReader::MAX_BYTES - 20 ) . '.a{color:#112233}',
			'empty blocks, no semicolon' => static fn(): string => str_repeat( 'a{}', (int) ( CssReader::MAX_BYTES / 3 ) ),
			'unclosed blocks'            => static fn(): string => str_repeat( 'a{b:c;', (int) ( CssReader::MAX_BYTES / 6 ) ),
			'at-rules without block'     => static fn(): string => str_repeat( '@import x;', (int) ( ( CssReader::MAX_BYTES - 20 ) / 10 ) ) . '.a{color:#112233}',
		)[ $shape ]();
	}

	public function test_hostile_sheets_at_the_size_cap_are_read_in_linear_time(): void {
		foreach ( array( 'semicolons then one block', 'empty blocks, no semicolon', 'unclosed blocks', 'at-rules without block' ) as $shape ) {
			$css = $this->hostile( $shape );
			$this->assertLessThanOrEqual( CssReader::MAX_BYTES, strlen( $css ), $shape );
			$reader = new CssReader();

			$start = microtime( true );
			$reader->add( $css );
			$time = microtime( true ) - $start;
			unset( $css );

			$this->assertLessThan( 1.0, $time, $shape );
			$reader->computed( 'p', array( 'a' ), null );
			unset( $reader );
			gc_mem_caches();
		}
	}

	public function test_a_rule_after_semicolon_noise_still_applies(): void {
		$reader = new CssReader();
		$reader->add( str_repeat( ';', 1000 ) . '.a{color:#112233}' );

		$this->assertSame( '#112233', $reader->computed( 'p', array( 'a' ), null )['color'] );
	}

	public function test_parsing_stops_at_the_rule_cap(): void {
		$css = '';
		for ( $i = 0; $i < CssReader::MAX_RULES + 500; $i++ ) {
			$css .= '.c' . $i . '{color:#ff0000}';
		}
		$reader = new CssReader();
		$reader->add( $css );

		$this->assertSame( CssReader::MAX_RULES, $reader->rule_count() );
		$this->assertTrue( $reader->truncated() );
		$this->assertSame( '#ff0000', $reader->computed( 'p', array( 'c10' ), null )['color'] );
		$this->assertArrayNotHasKey( 'color', $reader->computed( 'p', array( 'c' . ( CssReader::MAX_RULES + 100 ) ), null ) );
	}

	public function test_a_sheet_after_the_cap_adds_nothing_and_is_cheap(): void {
		$reader = new CssReader();
		$reader->add( str_repeat( '.x{color:#ff0000}', CssReader::MAX_RULES ) );
		$start = microtime( true );
		$reader->add( str_repeat( '.y{color:#00ff00}', 20000 ) );

		$this->assertSame( CssReader::MAX_RULES, $reader->rule_count() );
		$this->assertLessThan( 0.5, microtime( true ) - $start );
	}

	public function test_an_expired_deadline_stops_the_parse_and_flags_it(): void {
		$css    = str_repeat( '.x{color:#ff0000}', 1000 );
		$checks = 0;
		$reader = new CssReader();
		$reader->add(
			$css,
			static function () use ( &$checks ): bool {
				return ++$checks > 2;
			}
		);

		$this->assertGreaterThan( 0, $reader->rule_count() );
		$this->assertLessThan( 1000, $reader->rule_count() );
		$this->assertTrue( $reader->truncated() );
		$this->assertTrue( $reader->expired() );
	}
}
