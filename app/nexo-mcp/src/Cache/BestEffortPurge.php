<?php
/**
 * Purga de caché de página para escrituras que ya terminaron.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Cache;

use NexoDev\NexoMCP\Audit\AuditLogger;
use NexoDev\NexoMCP\Audit\AuditRepository;
use NexoDev\NexoMCP\Support\Settings;

/**
 * Llama a {@see CachePurger} desde una escritura de Divi que ya se hizo.
 *
 * La escritura ya está guardada cuando se purga, así que un fallo del plugin de caché no puede devolverla como error ni
 * tumbarla: se traga y queda en el historial como error. `CachePurger` respeta `cache_purge_enabled` y no llama a ningún proveedor si está apagado.
 */
final class BestEffortPurge {

	/**
	 * Purga lo correspondiente a una página.
	 *
	 * @param int $post_id Contenido modificado.
	 */
	public static function post( int $post_id ): void {
		try {
			( new CachePurger( new Settings() ) )->after_post_change( $post_id );
		} catch ( \Throwable $e ) {
			self::log_failure( array( 'post_id' => $post_id ), $e );
		}
	}

	/**
	 * Purga el sitio completo.
	 */
	public static function site(): void {
		try {
			( new CachePurger( new Settings() ) )->after_global_change();
		} catch ( \Throwable $e ) {
			self::log_failure( array( 'scope' => 'site' ), $e );
		}
	}

	/**
	 * Registra el fallo del plugin de caché. Si el registro también falla, se ignora: la escritura ya está hecha.
	 *
	 * @param array<string, int|string> $target Página o alcance purgado.
	 * @param \Throwable                $error  Excepción del plugin de caché.
	 */
	private static function log_failure( array $target, \Throwable $error ): void {
		try {
			( new AuditLogger( new AuditRepository() ) )->log(
				'cache-purge',
				'write',
				'error',
				$target,
				array( 'error' => $error->getMessage() )
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
