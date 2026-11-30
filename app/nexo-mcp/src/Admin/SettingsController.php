<?php
/**
 * Registro y validación de ajustes.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Admin;

use NexoDev\NexoMCP\OAuth\DiscoveryController;
use NexoDev\NexoMCP\Support\Settings;

/**
 * Registra los ajustes y aplica una allowlist estricta.
 */
final class SettingsController {

	public const GROUP = 'nexo_mcp_settings_group';

	/**
	 * Registra la opción mediante Settings API.
	 */
	public function register(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION_NAME,
			array(
				'type'              => 'object',
				'default'           => Settings::defaults(),
				'sanitize_callback' => array( $this, 'sanitize' ),
			)
		);
	}

	/**
	 * Sanitiza la política operativa recibida.
	 *
	 * @param mixed $input Valor recibido desde Settings API.
	 * @return array<string, bool|int|string>
	 */
	public function sanitize( $input ): array {
		if ( ! current_user_can( 'manage_options' ) || ! is_array( $input ) ) {
			add_settings_error(
				Settings::OPTION_NAME,
				'nexo_mcp_invalid_settings',
				__( 'No fue posible guardar la configuración.', 'nexo-mcp' ),
				'error'
			);

			return Settings::defaults();
		}

		$sanitized = Settings::defaults();

		$sanitized['server_enabled']                   = ! empty( $input['server_enabled'] );
		$sanitized['wordpress_tools_enabled']          = ! empty( $input['wordpress_tools_enabled'] );
		$sanitized['woocommerce_tools_enabled']        = class_exists( 'WooCommerce' )
			&& ! empty( $input['woocommerce_tools_enabled'] );
		$sanitized['content_tools_enabled']            = ! empty( $input['content_tools_enabled'] );
		$sanitized['seo_tools_enabled']                = ! empty( $input['seo_tools_enabled'] );
		$sanitized['appearance_tools_enabled']         = ! empty( $input['appearance_tools_enabled'] );
		$sanitized['builders_tools_enabled']           = ! empty( $input['builders_tools_enabled'] );
		$sanitized['design_system_tools_enabled']      = ! empty( $input['design_system_tools_enabled'] );
		$sanitized['builders_dynamic_enabled']         = ! empty( $input['builders_dynamic_enabled'] );
		$sanitized['builders_components_enabled']      = ! empty( $input['builders_components_enabled'] );
		$sanitized['divi_design_tools_enabled']        = ! empty( $input['divi_design_tools_enabled'] );
		$sanitized['divi_presets_tools_enabled']       = ! empty( $input['divi_presets_tools_enabled'] );
		$sanitized['divi_dynamic_tools_enabled']       = ! empty( $input['divi_dynamic_tools_enabled'] );
		$sanitized['divi_conditions_tools_enabled']    = ! empty( $input['divi_conditions_tools_enabled'] );
		$sanitized['divi_theme_builder_tools_enabled'] = ! empty( $input['divi_theme_builder_tools_enabled'] );
		$sanitized['divi_library_tools_enabled']       = ! empty( $input['divi_library_tools_enabled'] );
		$sanitized['maintenance_tools_enabled']        = ! empty( $input['maintenance_tools_enabled'] );
		$sanitized['extension_deletion_enabled']       = ! empty( $input['extension_deletion_enabled'] );
		$sanitized['publishing_enabled']               = ! empty( $input['publishing_enabled'] );
		$sanitized['destructive_enabled']              = ! empty( $input['destructive_enabled'] );
		$sanitized['read_only']                        = ! empty( $input['read_only'] );
		$sanitized['drafts_only']                      = ! empty( $input['drafts_only'] );
		$sanitized['working_copy_default']             = ! empty( $input['working_copy_default'] );
		$sanitized['cache_purge_enabled']              = ! empty( $input['cache_purge_enabled'] );
		$sanitized['enforce_connection_scopes']        = ! empty( $input['enforce_connection_scopes'] );
		$sanitized['delete_data_on_uninstall']         = ! empty( $input['delete_data_on_uninstall'] );

		// Sin el campo en la petición (otro formulario) se conserva lo guardado.
		$stored_retention                  = ( new Settings() )->get( 'audit_retention_days' );
		$sanitized['audit_retention_days'] = is_int( $stored_retention ) ? $stored_retention : 90;
		$retention_error                   = false;

		if ( array_key_exists( 'audit_retention_days', $input ) ) {
			$raw_days = $input['audit_retention_days'];
			$raw_days = is_string( $raw_days ) ? trim( $raw_days ) : $raw_days;

			if ( ( is_int( $raw_days ) || ( is_string( $raw_days ) && 1 === preg_match( '/^-?\d+$/', $raw_days ) ) )
				&& (int) $raw_days >= 7 && (int) $raw_days <= 3650 ) {
				$sanitized['audit_retention_days'] = (int) $raw_days;
			} else {
				$retention_error = true;
			}
		}

		$escrito = isset( $input['proxy_resource'] ) ? (string) $input['proxy_resource'] : '';
		$alias   = DiscoveryController::sanitize_resource_alias( wp_unslash( $escrito ) );

		// La casilla manda: desmarcarla borra la dirección aunque siga escrita en
		// el campo, para que apagar el túnel no dependa de acordarse de vaciarlo.
		$sanitized['proxy_resource'] = empty( $input['proxy_enabled'] ) ? '' : $alias;

		$proxy_error = '' !== trim( $escrito ) && '' === $alias && ! empty( $input['proxy_enabled'] );

		// Se avisan todos los campos inválidos a la vez: avisar sólo el primero obliga a guardar dos veces para ver el otro.
		if ( $proxy_error ) {
			add_settings_error(
				Settings::OPTION_NAME,
				'nexo_mcp_invalid_proxy_resource',
				__( 'La dirección del túnel o proxy no es válida y no se guardó. Debe ser una dirección HTTPS completa, sin parámetros y sin usuario ni contraseña.', 'nexo-mcp' ),
				'error'
			);
		}

		if ( $retention_error ) {
			add_settings_error(
				Settings::OPTION_NAME,
				'nexo_mcp_invalid_retention_days',
				__( 'Los días de retención del historial deben ser un número entero entre 7 y 3650. No se cambió ese valor.', 'nexo-mcp' ),
				'error'
			);
		}

		if ( $proxy_error || $retention_error ) {
			return $sanitized;
		}

		add_settings_error(
			Settings::OPTION_NAME,
			'nexo_mcp_settings_saved',
			__( 'Configuración guardada.', 'nexo-mcp' ),
			'updated'
		);

		return $sanitized;
	}
}
