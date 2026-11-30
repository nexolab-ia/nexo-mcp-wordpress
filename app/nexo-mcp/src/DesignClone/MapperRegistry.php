<?php
/**
 * Elección del traductor según el constructor activo.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use NexoDev\NexoMCP\Builders\BuilderRegistry;
use WP_Error;

/**
 * Orden fijo de S6: Elementor 4, Divi 5, Gutenberg.
 *
 * Las clases de `MAPPERS` que todavía no existen se omiten (`class_exists`), así que añadir `Divi5Mapper.php` o
 * `GutenbergMapper.php` basta para activarlas. Sin traductor usable responde `nexo_mcp_clone_builder_unsupported`
 * con los constructores detectados.
 */
final class MapperRegistry {

	/**
	 * Traductores por orden de preferencia.
	 *
	 * @var array<string, string>
	 */
	public const MAPPERS = array(
		'elementor4' => 'NexoDev\\NexoMCP\\DesignClone\\Elementor4Mapper',
		'divi5'      => 'NexoDev\\NexoMCP\\DesignClone\\Divi5Mapper',
		'gutenberg'  => 'NexoDev\\NexoMCP\\DesignClone\\GutenbergMapper',
	);

	/**
	 * Nombres legibles de los constructores que `BuilderRegistry` puede detectar.
	 *
	 * @var array<string, string>
	 */
	private const NAMES = array(
		'elementor' => 'Elementor',
		'divi'      => 'Divi 4',
		'divi5'     => 'Divi 5',
		'wpbakery'  => 'WPBakery',
		'flatsome'  => 'Flatsome',
		'gutenberg' => 'Gutenberg',
	);

	/**
	 * Constructores activos.
	 *
	 * @var callable(): array<int, string>
	 */
	private $active_slugs;

	/**
	 * Traductores propios (las pruebas); por slug. Lo que falte se crea desde `MAPPERS`.
	 *
	 * @var array<string, DesignMapper>
	 */
	private array $overrides;

	/**
	 * Construye el registro.
	 *
	 * @param (callable(): array<int, string>)|null $active_slugs Constructores activos (por defecto `BuilderRegistry::active_slugs()`).
	 * @param array<string, DesignMapper>           $mappers      Traductores que reemplazan a los de `MAPPERS` (el orden sigue siendo el fijo).
	 */
	public function __construct( ?callable $active_slugs = null, array $mappers = array() ) {
		$this->active_slugs = $active_slugs ?? array( BuilderRegistry::class, 'active_slugs' );
		$this->overrides    = $mappers;
	}

	/**
	 * Traductores existentes, en el orden fijo.
	 *
	 * @return array<string, DesignMapper>
	 */
	public function mappers(): array {
		$out = array();

		foreach ( self::MAPPERS as $slug => $class ) {
			if ( isset( $this->overrides[ $slug ] ) ) {
				$out[ $slug ] = $this->overrides[ $slug ];
				continue;
			}

			// Cada clase de MAPPERS implementa DesignMapper (lo prueba la suite).
			if ( ! class_exists( $class ) ) {
				continue;
			}

			$out[ $slug ] = new $class();
		}

		return $out;
	}

	/**
	 * Elige el traductor.
	 *
	 * @param string|null $builder Slug pedido (`elementor4`, `divi5`, `gutenberg`) o null para el primero usable.
	 * @return DesignMapper|WP_Error
	 */
	public function resolve( ?string $builder = null ) {
		$active  = array_values( array_map( 'strval', ( $this->active_slugs )() ) );
		$mappers = $this->mappers();

		if ( null !== $builder && '' !== $builder ) {
			if ( ! isset( self::MAPPERS[ $builder ] ) ) {
				return new WP_Error(
					'nexo_mcp_clone_builder_unsupported',
					sprintf(
						/* translators: 1: constructor pedido, 2: constructores admitidos. */
						__( 'El constructor «%1$s» no existe. Opciones: %2$s. No se escribió nada.', 'nexo-mcp' ),
						$builder,
						implode( ', ', array_keys( self::MAPPERS ) )
					)
				);
			}

			$mapper = $mappers[ $builder ] ?? null;

			if ( null !== $mapper && $this->usable( $mapper, $active ) ) {
				return $mapper;
			}

			return $this->unsupported( $active, $builder );
		}

		foreach ( $mappers as $mapper ) {
			if ( $this->usable( $mapper, $active ) ) {
				return $mapper;
			}
		}

		return $this->unsupported( $active, null );
	}

	/**
	 * Indica si el traductor sirve en este sitio.
	 *
	 * @param DesignMapper       $mapper Traductor.
	 * @param array<int, string> $active Constructores activos.
	 */
	private function usable( DesignMapper $mapper, array $active ): bool {
		return in_array( $mapper->builder_slug(), $active, true ) && $mapper->available();
	}

	/**
	 * Error con los constructores detectados.
	 *
	 * @param array<int, string> $active    Constructores activos.
	 * @param string|null        $requested Constructor pedido, si lo hubo.
	 */
	private function unsupported( array $active, ?string $requested ): WP_Error {
		$names     = array();
		$mappers   = $this->mappers();
		$elementor = $mappers['elementor4'] ?? null;

		foreach ( $active as $slug ) {
			$name = self::NAMES[ $slug ] ?? $slug;

			if ( 'elementor' === $slug && ( null === $elementor || ! $elementor->available() ) ) {
				$name = 'Elementor (sólo v3)';
			}

			$names[] = $name;
		}

		$detected  = array() === $names ? __( 'ninguno', 'nexo-mcp' ) : implode( ', ', $names );
		$supported = 'Elementor 4 (elementos atómicos), Divi 5, Gutenberg';

		$message = null === $requested
			? sprintf(
				/* translators: 1: constructores detectados, 2: constructores admitidos. */
				__( 'No se puede clonar el diseño: ningún constructor de este sitio está soportado. Detectado: %1$s. Se soporta: %2$s. No se escribió nada.', 'nexo-mcp' ),
				$detected,
				$supported
			)
			: sprintf(
				/* translators: 1: constructor pedido, 2: constructores detectados, 3: constructores admitidos. */
				__( 'No se puede clonar el diseño con «%1$s»: no está disponible en este sitio. Detectado: %2$s. Se soporta: %3$s. No se escribió nada.', 'nexo-mcp' ),
				$requested,
				$detected,
				$supported
			);

		return new WP_Error(
			'nexo_mcp_clone_builder_unsupported',
			$message,
			array( 'detected' => $names )
		);
	}
}
