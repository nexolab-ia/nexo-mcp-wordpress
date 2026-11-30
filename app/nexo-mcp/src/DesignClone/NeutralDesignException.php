<?php
/**
 * Error de validación del diseño neutro.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

/**
 * Lleva la ruta del campo que falló; `NeutralDesign::normalize()` la convierte en `WP_Error`.
 *
 * @internal
 */
final class NeutralDesignException extends \RuntimeException {

	/**
	 * Ruta con puntos del campo inválido.
	 *
	 * @var string
	 */
	public string $path;

	/**
	 * Constructor.
	 *
	 * @param string $path    Ruta del campo (`sections.0.children.1.type`).
	 * @param string $message Motivo, sin la ruta.
	 */
	public function __construct( string $path, string $message ) {
		parent::__construct( $message );
		$this->path = $path;
	}
}
