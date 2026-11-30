<?php
/**
 * Desinstalación: casilla «Borrar datos al desinstalar» (S3).
 *
 * Cada prueba corre en su propio proceso porque `uninstall.php` depende de
 * constantes que no se pueden volver a indefinir.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

final class DataUninstallTest extends NexoTestCase {

	private const TABLES = array(
		'wp_nexo_mcp_audit_log',
		'wp_nexo_mcp_rate_limits',
		'wp_nexo_mcp_oauth_clients',
		'wp_nexo_mcp_oauth_codes',
		'wp_nexo_mcp_oauth_tokens',
	);

	private function uninstall( bool $remove_data, bool $delete_tables ): void {
		define( 'WP_UNINSTALL_PLUGIN', 'nexo-mcp/nexo-mcp.php' );
		if ( $remove_data ) {
			define( 'NEXO_MCP_REMOVE_DATA', true );
		}
		\update_option( 'nexo_mcp_settings', array( 'delete_data_on_uninstall' => $delete_tables ) );
		\update_option( 'nexo_mcp_version', '1.0.0' );

		require dirname( __DIR__ ) . '/uninstall.php';
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkbox_off_without_constant_does_nothing(): void {
		$this->uninstall( false, false );

		$this->assertSame( array(), \WP_Test_State::$dropped_tables );
		$this->assertSame( '1.0.0', \get_option( 'nexo_mcp_version' ) );
		$this->assertNotFalse( \get_option( 'nexo_mcp_settings' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkbox_off_with_constant_removes_options_but_never_drops_tables(): void {
		$this->uninstall( true, false );

		$this->assertSame( array(), \WP_Test_State::$dropped_tables );
		$this->assertFalse( \get_option( 'nexo_mcp_settings' ) );
		$this->assertFalse( \get_option( 'nexo_mcp_version' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkbox_on_drops_exactly_the_five_tables_and_still_removes_options(): void {
		$this->uninstall( true, true );

		$this->assertSame( self::TABLES, \WP_Test_State::$dropped_tables );
		$this->assertFalse( \get_option( 'nexo_mcp_settings' ) );
		$this->assertFalse( \get_option( 'nexo_mcp_version' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkbox_on_drops_tables_even_without_the_constant_and_leaves_options(): void {
		$this->uninstall( false, true );

		$this->assertSame( self::TABLES, \WP_Test_State::$dropped_tables );
		$this->assertSame( '1.0.0', \get_option( 'nexo_mcp_version' ) );
	}
}
