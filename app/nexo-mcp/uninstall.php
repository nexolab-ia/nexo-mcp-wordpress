<?php
/**
 * Desinstalación deliberadamente conservadora.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$nexo_mcp_remove_everything = defined( 'NEXO_MCP_REMOVE_DATA' ) && true === NEXO_MCP_REMOVE_DATA;

/*
 * Casilla «Borrar datos al desinstalar» (Sistema): apagada por defecto. Se lee
 * antes de borrar las opciones porque vive en `nexo_mcp_settings`.
 */
$nexo_mcp_drop_tables = static function (): void {
	$settings = get_option( 'nexo_mcp_settings', array() );

	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	global $wpdb;

	foreach ( array( 'audit_log', 'rate_limits', 'oauth_clients', 'oauth_codes', 'oauth_tokens' ) as $nexo_mcp_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Tablas propias del plugin; nombre fijo y escapado con %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'nexo_mcp_' . $nexo_mcp_table ) );
	}
};

if ( ! $nexo_mcp_remove_everything ) {
	// Sin la constante no se borran opciones; sólo la casilla puede quitar las tablas.
	if ( is_multisite() ) {
		$nexo_mcp_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $nexo_mcp_ids as $nexo_mcp_site_id ) {
			switch_to_blog( (int) $nexo_mcp_site_id );
			$nexo_mcp_drop_tables();
			restore_current_blog();
		}
	} else {
		$nexo_mcp_drop_tables();
	}

	return;
}

$nexo_mcp_remove_options = static function (): void {
	delete_option( 'nexo_mcp_settings' );
	delete_option( 'nexo_mcp_version' );
	delete_option( 'nexo_mcp_registration' );
	delete_option( 'nexo_mcp_update' );
	delete_option( 'nexo_mcp_seo_settings' );
	delete_option( 'nexo_mcp_maintenance_lock' );
};

if ( is_multisite() ) {
	$nexo_mcp_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $nexo_mcp_site_ids as $nexo_mcp_site_id ) {
		switch_to_blog( (int) $nexo_mcp_site_id );
		$nexo_mcp_drop_tables();
		$nexo_mcp_remove_options();
		restore_current_blog();
	}
} else {
	$nexo_mcp_drop_tables();
	$nexo_mcp_remove_options();
}
