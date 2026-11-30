<?php
/**
 * Pestaña Sistema: campos de retención y de borrado al desinstalar (S1, S3).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Support\Settings;

final class DashboardRetentionFieldsTest extends NexoTestCase {

	/**
	 * @param array<string, bool|int|string> $overrides Ajustes que cambian.
	 */
	private function render( array $overrides = array() ): string {
		$settings            = array_merge( Settings::defaults(), $overrides );
		$endpoint            = 'https://example.test/wp-json/nexo-mcp/v1/mcp';
		$is_https            = true;
		$is_local_http       = false;
		$is_server_ready     = true;
		$is_woocommerce      = false;
		$adapter_version     = '1';
		$audit_entries       = array();
		$registration        = ( new \NexoDev\NexoMCP\Registration\RegistrationState() )->all();
		$license_offline     = false;
		$license_grace_days  = 0;
		$license_plan_label  = 'Licencia activa';
		$license_sites_label = '';
		$report_builders     = array();
		$report_max_length   = 2000;
		$report_min_length   = 10;
		$oauth_connections   = array();
		$oauth_site_url      = 'https://example.test';
		$report_notice       = null;
		$update_available    = false;
		$api_configured      = true;
		$update_changelog    = array();
		$updates_url         = 'https://example.test/wp-admin/plugins.php';
		$update              = array(
			'version'    => '',
			'published'  => '',
			'checked_at' => '',
		);

		ob_start();
		require dirname( __DIR__ ) . '/src/Admin/views/dashboard.php';

		return (string) ob_get_clean();
	}

	private function system_panel( string $html ): string {
		$start = strpos( $html, 'id="nexo-mcp-panel-sistema"' );
		$this->assertNotFalse( $start );

		return substr( $html, (int) $start );
	}

	public function test_system_tab_has_retention_number_input_with_default_90(): void {
		$panel = $this->system_panel( $this->render() );

		$this->assertMatchesRegularExpression(
			'/<input[^>]*type="number"[^>]*name="nexo_mcp_settings\[audit_retention_days\]"[^>]*>/s',
			$panel
		);
		$this->assertStringContainsString( 'value="90"', $panel );
		$this->assertStringContainsString( 'min="7"', $panel );
		$this->assertStringContainsString( 'max="3650"', $panel );
	}

	public function test_retention_input_shows_the_stored_value(): void {
		$panel = $this->system_panel( $this->render( array( 'audit_retention_days' => 365 ) ) );

		$this->assertStringContainsString( 'value="365"', $panel );
	}

	public function test_system_tab_has_delete_on_uninstall_checkbox_off_by_default(): void {
		$panel = $this->system_panel( $this->render() );

		$this->assertStringContainsString( 'Borrar datos al desinstalar', $panel );
		$this->assertMatchesRegularExpression( '/<input[^>]*type="checkbox"[^>]*name="nexo_mcp_settings\[delete_data_on_uninstall\]"[^>]*>/s', $panel );
		$this->assertDoesNotMatchRegularExpression( '/name="nexo_mcp_settings\[delete_data_on_uninstall\]"[^>]*checked/s', $panel );
	}

	public function test_checkbox_is_checked_when_enabled(): void {
		$panel = $this->system_panel( $this->render( array( 'delete_data_on_uninstall' => true ) ) );

		$this->assertMatchesRegularExpression( '/name="nexo_mcp_settings\[delete_data_on_uninstall\]"[^>]*checked/s', $panel );
	}

	public function test_fields_belong_to_the_settings_form_so_saving_does_not_reset_other_settings(): void {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<form[^>]*id="nexo-mcp-settings-form"/', $html );
		$this->assertSame(
			3,
			substr_count( $this->system_panel( $html ), 'form="nexo-mcp-settings-form"' ),
			'Número, casilla y botón de guardar apuntan al formulario de ajustes.'
		);
	}
}
