<?php
/**
 * Fallo al fijar la conexión a la IP validada.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

/**
 * Se lanza desde la acción `http_api_curl` para abortar la petición ANTES de enviarla.
 *
 * @internal
 */
final class PinFailure extends \RuntimeException {
}
