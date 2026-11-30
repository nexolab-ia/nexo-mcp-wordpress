<?php
/**
 * Limpieza diaria de tablas que de otro modo crecen sin límite.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Maintenance;

use NexoDev\NexoMCP\Audit\AuditLogger;
use NexoDev\NexoMCP\Audit\AuditRepository;
use NexoDev\NexoMCP\Support\Settings;

/**
 * Borra, en lotes acotados, la auditoría más vieja que la retención configurada
 * y los límites de uso (`nexo_mcp_rate_limits`) ya vencidos.
 */
final class DataRetention {

	public const HOOK = 'nexo_mcp_data_cleanup';

	/**
	 * Filas por DELETE: acota el bloqueo de la tabla en sitios con mucho historial.
	 */
	public const BATCH = 1000;

	/**
	 * Tope de lotes por tabla y ejecución; lo que sobre se borra al día siguiente.
	 */
	private const MAX_BATCHES = 100;

	/**
	 * Programa la tarea (idempotente, también tras una actualización) y engancha la limpieza.
	 */
	public function register(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}

		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Quita la tarea programada (desactivación).
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );

		if ( false !== $timestamp ) {
			wp_unschedule_event( (int) $timestamp, self::HOOK );
		}
	}

	/**
	 * Ejecuta la limpieza completa.
	 */
	public static function run(): void {
		$days = (int) ( new Settings() )->get( 'audit_retention_days' );

		// Un valor editado a mano en la base fuera del rango del panel (7-3650) se acota en vez de borrar de más.
		if ( $days < 1 ) {
			$days = 90;
		}

		$days = max( 7, min( 3650, $days ) );

		self::purge_before( 'nexo_mcp_audit_log', 'occurred_at', gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) ) );
		self::purge_before( 'nexo_mcp_rate_limits', 'expires_at', gmdate( 'Y-m-d H:i:s', time() ) );
	}

	/**
	 * Borra por lotes las filas con la columna de fecha anterior al corte.
	 *
	 * @param string $table  Tabla propia, sin prefijo.
	 * @param string $column `occurred_at` o `expires_at`.
	 * @param string $cutoff Fecha UTC `Y-m-d H:i:s`.
	 */
	private static function purge_before( string $table, string $column, string $cutoff ): void {
		global $wpdb;

		$name = $wpdb->prefix . $table;

		for ( $batch = 0; $batch < self::MAX_BATCHES; $batch++ ) {
			if ( 'expires_at' === $column ) {
				$sql = $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s LIMIT %d', $name, $cutoff, self::BATCH );
			} else {
				$sql = $wpdb->prepare( 'DELETE FROM %i WHERE occurred_at < %s LIMIT %d', $name, $cutoff, self::BATCH );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Tabla propia; $sql preparado arriba.
			$deleted = $wpdb->query( $sql );

			if ( false === $deleted ) {
				self::log_failure( $table, (string) ( $wpdb->last_error ?? '' ) );

				return;
			}

			if ( ! is_int( $deleted ) || $deleted < self::BATCH ) {
				return;
			}
		}
	}

	/**
	 * Deja en el historial que una limpieza no se pudo hacer: la tarea corre sin nadie mirando y, si no, el fallo no
	 * dejaría rastro. Un fallo al registrar tampoco frena la limpieza de la otra tabla.
	 *
	 * @param string $table Tabla propia, sin prefijo.
	 * @param string $error Mensaje de la base de datos.
	 */
	private static function log_failure( string $table, string $error ): void {
		try {
			( new AuditLogger( new AuditRepository() ) )->log(
				'data-cleanup',
				'admin',
				'error',
				array( 'table' => $table ),
				array( 'error' => '' !== $error ? $error : 'DELETE failed' )
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
