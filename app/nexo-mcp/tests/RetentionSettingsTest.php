<?php
/**
 * Ajustes de retención y de borrado al desinstalar (S1, S3).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Admin\SettingsController;
use NexoDev\NexoMCP\Support\Settings;

final class RetentionSettingsTest extends NexoTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_Test_State::$caps['manage_options'] = true;
	}

	/**
	 * @param array<string, mixed> $input Entrada del formulario.
	 * @return array<string, bool|int|string>
	 */
	private function sanitize( array $input ): array {
		return ( new SettingsController() )->sanitize( $input );
	}

	/**
	 * @return list<string>
	 */
	private function error_codes(): array {
		return array_map( static fn ( array $e ): string => $e['code'], \WP_Test_State::$settings_errors );
	}

	public function test_defaults_are_90_days_and_delete_on_uninstall_off(): void {
		$defaults = Settings::defaults();

		$this->assertSame( 90, $defaults['audit_retention_days'] );
		$this->assertFalse( $defaults['delete_data_on_uninstall'] );
	}

	/**
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public static function valid_values(): array {
		return array(
			'minimo'       => array( 7, 7 ),
			'maximo'       => array( 3650, 3650 ),
			'cadena'       => array( '30', 30 ),
			'con espacios' => array( ' 120 ', 120 ),
		);
	}

	/**
	 * @dataProvider valid_values
	 * @param mixed $raw      Valor recibido.
	 * @param int   $expected Valor guardado.
	 */
	public function test_valid_retention_is_saved( $raw, int $expected ): void {
		$result = $this->sanitize( array( 'audit_retention_days' => $raw ) );

		$this->assertSame( $expected, $result['audit_retention_days'] );
		$this->assertSame( array( 'nexo_mcp_settings_saved' ), $this->error_codes() );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_values(): array {
		return array(
			'bajo'         => array( 6 ),
			'cero'         => array( 0 ),
			'negativo'     => array( -5 ),
			'alto'         => array( 3651 ),
			'texto'        => array( 'abc' ),
			'decimal'      => array( '30.5' ),
			'vacio'        => array( '' ),
			'mezcla'       => array( '30 dias' ),
			'arreglo'      => array( array( '30' ) ),
		);
	}

	/**
	 * @dataProvider invalid_values
	 * @param mixed $raw Valor recibido.
	 */
	public function test_invalid_retention_is_rejected_and_stored_value_is_unchanged( $raw ): void {
		\update_option( Settings::OPTION_NAME, array( 'audit_retention_days' => 45 ) );

		$result = $this->sanitize( array( 'audit_retention_days' => $raw ) );

		$this->assertSame( 45, $result['audit_retention_days'] );
		$this->assertSame( array( 'nexo_mcp_invalid_retention_days' ), $this->error_codes() );
		$this->assertSame( array( 'audit_retention_days' => 45 ), \get_option( Settings::OPTION_NAME ), 'sanitize no escribe la opción.' );
	}

	public function test_invalid_proxy_and_invalid_retention_show_both_errors(): void {
		\update_option( Settings::OPTION_NAME, array( 'audit_retention_days' => 45 ) );

		$result = $this->sanitize(
			array(
				'audit_retention_days' => '3',
				'proxy_enabled'        => '1',
				'proxy_resource'       => 'http://no-es-https',
			)
		);

		$this->assertSame( 45, $result['audit_retention_days'] );
		$this->assertSame( '', $result['proxy_resource'] );
		$this->assertSame( array( 'nexo_mcp_invalid_proxy_resource', 'nexo_mcp_invalid_retention_days' ), $this->error_codes() );
	}

	public function test_invalid_retention_without_stored_value_falls_back_to_90(): void {
		$result = $this->sanitize( array( 'audit_retention_days' => 'abc' ) );

		$this->assertSame( 90, $result['audit_retention_days'] );
	}

	public function test_missing_retention_field_keeps_stored_value_without_error(): void {
		\update_option( Settings::OPTION_NAME, array( 'audit_retention_days' => 45 ) );

		$result = $this->sanitize( array( 'server_enabled' => '1' ) );

		$this->assertSame( 45, $result['audit_retention_days'] );
		$this->assertSame( array( 'nexo_mcp_settings_saved' ), $this->error_codes() );
	}

	public function test_delete_on_uninstall_checkbox_is_saved_and_defaults_off(): void {
		$this->assertTrue( $this->sanitize( array( 'delete_data_on_uninstall' => '1' ) )['delete_data_on_uninstall'] );
		$this->assertFalse( $this->sanitize( array( 'audit_retention_days' => '90' ) )['delete_data_on_uninstall'] );
	}

	public function test_other_settings_sanitize_is_unchanged(): void {
		$result = $this->sanitize(
			array(
				'server_enabled'      => '1',
				'read_only'           => '1',
				'cache_purge_enabled' => '1',
				'proxy_enabled'       => '1',
				'proxy_resource'      => 'https://tunel.example.com/v1/mcp',
			)
		);

		$this->assertTrue( $result['server_enabled'] );
		$this->assertTrue( $result['read_only'] );
		$this->assertTrue( $result['cache_purge_enabled'] );
		$this->assertFalse( $result['destructive_enabled'] );
		$this->assertFalse( $result['maintenance_tools_enabled'] );
		$this->assertSame( 'https://tunel.example.com/v1/mcp', $result['proxy_resource'] );
		$this->assertSame( 90, $result['audit_retention_days'] );
	}

	public function test_without_permission_nothing_changes(): void {
		\WP_Test_State::$caps = array();
		\update_option( Settings::OPTION_NAME, array( 'audit_retention_days' => 45 ) );

		$result = $this->sanitize( array( 'audit_retention_days' => '10' ) );

		$this->assertSame( Settings::defaults(), $result );
		$this->assertSame( array( 'nexo_mcp_invalid_settings' ), $this->error_codes() );
	}
}
