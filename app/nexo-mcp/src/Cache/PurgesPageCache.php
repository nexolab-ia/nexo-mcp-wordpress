<?php
/**
 * Marca de adaptador que ya avisa a los plugins de caché de página.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Cache;

/**
 * Un adaptador con esta marca purga la caché de página dentro de su `flush()` (por página o global, según lo escrito).
 *
 * Quien ya llamó a ese `flush()` no vuelve a purgar la misma página: sería trabajo repetido contra el plugin de caché.
 */
interface PurgesPageCache {
}
