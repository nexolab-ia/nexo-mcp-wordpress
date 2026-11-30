<?php
/**
 * Tarea diaria de limpieza: retención de auditoría (S1) y límites de uso vencidos (S2).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Maintenance\DataRetention;
use NexoDev\NexoMCP\Support\Settings;

final class AuditRetentionCleanupTest extends NexoTestCase {

	private function at( int $days_ago, int $extra_seconds = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - ( $days_ago * DAY_IN_SECONDS ) + $extra_seconds );
	}

	private function set_retention( int $days ): void {
		\update_option( Settings::OPTION_NAME, array( 'audit_retention_days' => $days ) );
	}

	/**
	 * @return list<string>
	 */
	private function audit_tools(): array {
		return array_map( static fn ( array $row ): string => (string) $row['tool'], \WP_Test_State::$audit );
	}

	public function test_default_retention_is_90_days(): void {
		$this->assertSame( 90, Settings::defaults()['audit_retention_days'] );

		\WP_Test_State::$audit = array(
			array( 'tool' => 'old', 'occurred_at' => $this->at( 91 ) ),
			array( 'tool' => 'new', 'occurred_at' => $this->at( 89 ) ),
		);

		DataRetention::run();

		$this->assertSame( array( 'new' ), $this->audit_tools() );
	}

	public function test_a_stored_retention_below_the_minimum_keeps_at_least_7_days(): void {
		$this->set_retention( 3 );
		\WP_Test_State::$audit = array(
			array( 'tool' => 'old', 'occurred_at' => $this->at( 8 ) ),
			array( 'tool' => 'kept', 'occurred_at' => $this->at( 5 ) ),
		);

		DataRetention::run();

		$this->assertSame( array( 'kept' ), $this->audit_tools() );
	}

	public function test_a_stored_retention_above_the_maximum_keeps_at_most_3650_days(): void {
		$this->set_retention( 99999 );
		\WP_Test_State::$audit = array(
			array( 'tool' => 'old', 'occurred_at' => $this->at( 3651 ) ),
			array( 'tool' => 'kept', 'occurred_at' => $this->at( 3649 ) ),
		);

		DataRetention::run();

		$this->assertSame( array( 'kept' ), $this->audit_tools() );
	}

	public function test_audit_rows_older_than_n_days_are_deleted_and_newer_kept(): void {
		$this->set_retention( 30 );
		\WP_Test_State::$audit = array(
			array( 'tool' => 'old-a', 'occurred_at' => $this->at( 31 ) ),
			array( 'tool' => 'old-b', 'occurred_at' => $this->at( 400 ) ),
			array( 'tool' => 'recent', 'occurred_at' => $this->at( 29 ) ),
			array( 'tool' => 'today', 'occurred_at' => $this->at( 0 ) ),
		);

		DataRetention::run();

		$this->assertSame( array( 'recent', 'today' ), $this->audit_tools() );
	}

	public function test_deletion_is_batched_and_clears_more_rows_than_one_batch(): void {
		$this->set_retention( 7 );
		$total = ( DataRetention::BATCH * 2 ) + 5;
		for ( $i = 0; $i < $total; $i++ ) {
			\WP_Test_State::$audit[] = array( 'tool' => 'old', 'occurred_at' => $this->at( 100 ) );
		}
		\WP_Test_State::$audit[] = array( 'tool' => 'keep', 'occurred_at' => $this->at( 1 ) );

		DataRetention::run();

		$this->assertSame( array( 'keep' ), $this->audit_tools() );
	}

	public function test_expired_rate_limits_are_deleted_and_live_ones_kept(): void {
		\WP_Test_State::$rate_hits    = array( 'expired' => 3, 'live' => 4 );
		\WP_Test_State::$rate_expires = array(
			'expired' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			'live'    => gmdate( 'Y-m-d H:i:s', time() + 600 ),
		);

		DataRetention::run();

		$this->assertSame( array( 'live' => 4 ), \WP_Test_State::$rate_hits );
		$this->assertSame( array( 'live' ), array_keys( \WP_Test_State::$rate_expires ) );
	}

	public function test_a_failed_delete_is_logged_as_an_error_and_the_other_table_is_still_cleaned(): void {
		$real            = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() extends \WPDB_Test_Double {
			/** @var string */
			public $last_error = 'Lock wait timeout exceeded';

			public function query( $sql ) {
				if ( str_contains( (string) $sql, 'nexo_mcp_audit_log' ) ) {
					return false;
				}

				return parent::query( $sql );
			}
		};

		try {
			\WP_Test_State::$audit        = array( array( 'tool' => 'old', 'occurred_at' => $this->at( 200 ) ) );
			\WP_Test_State::$rate_hits    = array( 'expired' => 3 );
			\WP_Test_State::$rate_expires = array( 'expired' => gmdate( 'Y-m-d H:i:s', time() - 60 ) );

			DataRetention::run();
		} finally {
			$GLOBALS['wpdb'] = $real;
		}

		$this->assertSame( array( 'old', 'data-cleanup' ), $this->audit_tools() );
		$logged = \WP_Test_State::$audit[1];
		$this->assertSame( 'error', $logged['status'] );
		$this->assertStringContainsString( 'nexo_mcp_audit_log', (string) $logged['parameter_summary'] );
		$this->assertStringContainsString( 'Lock wait timeout exceeded', (string) $logged['result_summary'] );
		$this->assertSame( array(), \WP_Test_State::$rate_hits, 'la tabla de límites se limpia igual' );
	}

	public function test_a_successful_cleanup_logs_nothing(): void {
		\WP_Test_State::$audit = array( array( 'tool' => 'new', 'occurred_at' => $this->at( 1 ) ) );

		DataRetention::run();

		$this->assertSame( array( 'new' ), $this->audit_tools() );
	}

	public function test_register_schedules_daily_event_once_and_callback_runs_cleanup(): void {
		$retention = new DataRetention();
		$retention->register();
		$first = \wp_next_scheduled( DataRetention::HOOK );
		$this->assertNotFalse( $first );

		\WP_Test_State::$cron[ DataRetention::HOOK ] = 12345;
		$retention->register();
		$this->assertSame( 12345, \wp_next_scheduled( DataRetention::HOOK ), 'No reprograma si ya existe.' );

		$this->assertCount( 1, \WP_Test_State::$actions[ DataRetention::HOOK ] );
		\WP_Test_State::$audit = array( array( 'tool' => 'old', 'occurred_at' => $this->at( 200 ) ) );
		( \WP_Test_State::$actions[ DataRetention::HOOK ][0] )();
		$this->assertSame( array(), \WP_Test_State::$audit );
	}
}
