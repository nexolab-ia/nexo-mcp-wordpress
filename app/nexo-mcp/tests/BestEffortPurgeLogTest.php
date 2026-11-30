<?php
/**
 * Una purga de caché que falla después de una escritura de Divi no tumba la escritura, pero queda en el historial.
 *
 * Corre en un proceso aparte porque el doble de WP Rocket es global.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Cache\BestEffortPurge;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class BestEffortPurgeLogTest extends NexoTestCase {

	/**
	 * @return list<array<string, mixed>>
	 */
	private function cache_errors(): array {
		return array_values(
			array_filter(
				\WP_Test_State::$audit,
				static fn ( array $row ): bool => 'cache-purge' === ( $row['tool'] ?? '' )
			)
		);
	}

	public function test_a_page_purge_that_throws_is_swallowed_and_logged_as_an_error(): void {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Doble de WP Rocket en un proceso aparte.
			'function rocket_clean_post( $id ) { throw new \RuntimeException( "rocket caído" ); }'
		);

		BestEffortPurge::post( 42 );

		$errors = $this->cache_errors();
		$this->assertCount( 1, $errors );
		$this->assertSame( 'error', $errors[0]['status'] );
		$this->assertStringContainsString( '42', (string) $errors[0]['parameter_summary'] );
		$this->assertStringContainsString( 'rocket caído', (string) $errors[0]['result_summary'] );
	}

	public function test_a_site_purge_that_throws_is_swallowed_and_logged_as_an_error(): void {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Doble de WP Rocket en un proceso aparte.
			'function rocket_clean_domain() { throw new \RuntimeException( "rocket caído" ); }'
		);

		BestEffortPurge::site();

		$errors = $this->cache_errors();
		$this->assertCount( 1, $errors );
		$this->assertSame( 'error', $errors[0]['status'] );
		$this->assertStringContainsString( 'site', (string) $errors[0]['parameter_summary'] );
	}

	public function test_a_successful_purge_logs_nothing(): void {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Doble de WP Rocket en un proceso aparte.
			'function rocket_clean_post( $id ) {}
			 function rocket_clean_domain() {}'
		);

		BestEffortPurge::post( 42 );
		BestEffortPurge::site();

		$this->assertSame( array(), \WP_Test_State::$audit );
	}
}
