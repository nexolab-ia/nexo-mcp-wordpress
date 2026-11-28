<?php
/**
 * Desactivación: desprograma las tareas (S3) sin romper la purga OAuth existente.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Activation\Deactivator;
use NexoDev\NexoMCP\Maintenance\DataRetention;

final class PluginDeactivationTest extends NexoTestCase {

	public function test_deactivation_unschedules_cleanup_and_still_unschedules_oauth_purge(): void {
		\WP_Test_State::$cron = array(
			DataRetention::HOOK    => 111,
			'nexo_mcp_oauth_purge' => 222,
			'otro_plugin'          => 333,
		);

		Deactivator::deactivate();

		$this->assertFalse( \wp_next_scheduled( DataRetention::HOOK ) );
		$this->assertFalse( \wp_next_scheduled( 'nexo_mcp_oauth_purge' ) );
		$this->assertSame( 333, \wp_next_scheduled( 'otro_plugin' ) );
	}

	public function test_deactivation_without_scheduled_events_is_harmless(): void {
		Deactivator::deactivate();

		$this->assertSame( array(), \WP_Test_State::$cron );
	}
}
