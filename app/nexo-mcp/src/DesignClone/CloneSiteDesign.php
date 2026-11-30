<?php
/**
 * `clone-site-design`: analiza (o recibe) un diseño neutro y crea el borrador con el constructor activo.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * Orden: entrada (`url` XOR `design`) → diseño válido → constructor → lectura de la URL → página nueva en borrador (S3, S6).
 *
 * Con `design` se valida con {@see NeutralDesign::normalize()}. El constructor se elige antes de leer la URL, así un sitio sin
 * constructor soportado no sale a la red. No toca ningún ajuste global: devuelve la propuesta (S5).
 */
final class CloneSiteDesign {

	/**
	 * Lector de URL.
	 *
	 * @var callable(): SiteDesignReader
	 */
	private $reader;

	/**
	 * Registro de traductores.
	 *
	 * @var MapperRegistry
	 */
	private MapperRegistry $registry;

	/**
	 * Construye el servicio.
	 *
	 * @param callable(): SiteDesignReader $reader   Entrega el lector (se crea al usarse).
	 * @param MapperRegistry|null          $registry Registro de traductores.
	 */
	public function __construct( callable $reader, ?MapperRegistry $registry = null ) {
		$this->reader   = $reader;
		$this->registry = $registry ?? new MapperRegistry();
	}

	/**
	 * Ejecuta la herramienta.
	 *
	 * @param array<string, mixed> $input `{url?, design?, title?, builder?}`.
	 * @return array<string, mixed>|WP_Error
	 */
	public function run( array $input ) {
		$has_url    = array_key_exists( 'url', $input ) && null !== $input['url'];
		$has_design = array_key_exists( 'design', $input ) && null !== $input['design'];

		if ( $has_url === $has_design ) {
			return new WP_Error(
				'nexo_mcp_clone_input_invalid',
				$has_url
					? __( 'Indica sólo una de «url» o «design», no las dos. No se escribió nada.', 'nexo-mcp' )
					: __( 'Indica «url» (la web a clonar) o «design» (un diseño neutro de analyze-site-design). No se escribió nada.', 'nexo-mcp' )
			);
		}

		if ( $has_url && ( ! is_string( $input['url'] ) || '' === trim( $input['url'] ) ) ) {
			return new WP_Error( 'nexo_mcp_clone_input_invalid', __( '«url» debe ser un texto no vacío. No se escribió nada.', 'nexo-mcp' ) );
		}

		$title = $input['title'] ?? null;

		if ( null !== $title && ( ! is_string( $title ) || '' === trim( $title ) || mb_strlen( $title ) > 200 ) ) {
			return new WP_Error( 'nexo_mcp_clone_input_invalid', __( '«title» debe ser un texto de 1 a 200 caracteres. No se escribió nada.', 'nexo-mcp' ) );
		}

		$builder = $input['builder'] ?? null;

		if ( null !== $builder && ! is_string( $builder ) ) {
			return new WP_Error( 'nexo_mcp_clone_input_invalid', __( '«builder» debe ser un texto. No se escribió nada.', 'nexo-mcp' ) );
		}

		$design = null;

		if ( $has_design ) {
			$design = NeutralDesign::normalize( $input['design'] );

			if ( is_wp_error( $design ) ) {
				return $design;
			}
		}

		$mapper = $this->registry->resolve( $builder );

		if ( is_wp_error( $mapper ) ) {
			return $mapper;
		}

		$warnings = array();
		$stats    = array();

		if ( null === $design ) {
			$read = ( $this->reader )()->read( (string) $input['url'] );

			if ( is_wp_error( $read ) ) {
				return $read;
			}

			$design   = $read['design'];
			$warnings = $read['warnings'];
			$stats    = $read['stats'];
		}

		$page_title = null !== $title ? trim( $title ) : (string) ( $design['source']['title_placeholder'] ?? 'Página de ejemplo' );
		$created    = $mapper->create_draft( $design, $page_title );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return array(
			'post_id'                => $created['post_id'],
			'edit_url'               => $created['edit_url'],
			'builder'                => $created['builder'],
			'status'                 => 'draft',
			'warnings'               => array_merge( $warnings, $created['warnings'] ),
			'global_styles_proposal' => $mapper->global_styles_proposal( (array) ( $design['tokens'] ?? array() ) ),
			'stats'                  => array_merge(
				$stats,
				array(
					'sections' => count( (array) $design['sections'] ),
					'nodes'    => $created['stats']['nodes'],
					'dropped'  => $created['stats']['dropped'],
				)
			),
		);
	}
}
