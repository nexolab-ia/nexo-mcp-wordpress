<?php
/**
 * Traductor del diseño neutro a Elementor 4 (elementos atómicos).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use NexoDev\NexoMCP\Builders\ElementorDesignSystem;
use NexoDev\NexoMCP\Builders\ElementorPageCreator;
use NexoDev\NexoMCP\Builders\ElementorSchemaGuard;
use NexoDev\NexoMCP\Builders\ElementorTreeValidator;
use WP_Error;

/**
 * Arma el árbol atómico de `create-elementor-page` y lo guarda con {@see ElementorPageCreator}.
 *
 * - sección → `e-flexbox` (dirección, separación, relleno, fondo y alineación como estilo local);
 * - `container` → `e-flexbox`; `spacer` → `e-div-block` con alto;
 * - `heading` → `e-heading` (etiqueta h1-h6), `text` → `e-paragraph`, `button` → `e-button`, `divider` → `e-divider`;
 * - `image` → `e-image` SIN origen (Elementor muestra su imagen de ejemplo): el validador sólo admite adjuntos y el
 *   diseño no lleva ninguno; el ancho y el alto van como estilo.
 * - Los botones no llevan enlace: el validador rechaza `#` y S4 prohíbe los enlaces del origen.
 *
 * Cada nodo se comprueba con el validador antes de armar la página: sin estilos si fallan sólo ellos, y fuera (con una
 * advertencia) si sigue fallando; también se omiten los que pasan el tope de {@see ElementorTreeValidator::MAX_NODES}.
 * La validación completa, el borrador y el deshacer son los de {@see ElementorPageCreator}.
 */
final class Elementor4Mapper implements DesignMapper {

	private const STYLE_ID     = 'nexoclone';
	private const TITLE_PREFIX = 'Clon: ';

	/**
	 * Creador de páginas.
	 *
	 * @var ElementorPageCreator
	 */
	private ElementorPageCreator $creator;

	/**
	 * Guarda de esquema.
	 *
	 * @var ElementorSchemaGuard
	 */
	private ElementorSchemaGuard $guard;

	/**
	 * Advertencias de la llamada en curso.
	 *
	 * @var list<array{source: string, message: string}>
	 */
	private array $warnings = array();

	/**
	 * Nodos omitidos en la llamada en curso.
	 *
	 * @var int
	 */
	private int $dropped = 0;

	/**
	 * Nodos que caben todavía.
	 *
	 * @var int
	 */
	private int $budget = 0;

	/**
	 * Si algún nodo se omitió por el tope de elementos.
	 *
	 * @var bool
	 */
	private bool $capped = false;

	/**
	 * Construye el traductor.
	 *
	 * @param ElementorPageCreator|null $creator Creador (las pruebas ponen uno con una guarda de doble).
	 * @param ElementorSchemaGuard|null $guard   Guarda de esquema (la misma del creador).
	 */
	public function __construct( ?ElementorPageCreator $creator = null, ?ElementorSchemaGuard $guard = null ) {
		if ( null === $guard ) {
			$design    = new ElementorDesignSystem();
			$guard     = new ElementorSchemaGuard( $design );
			$creator ??= new ElementorPageCreator( $design, $guard );
		}

		$this->guard   = $guard;
		$this->creator = $creator ?? new ElementorPageCreator( null, $guard );
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'elementor4';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Elementor 4';
	}

	/**
	 * {@inheritDoc}
	 */
	public function builder_slug(): string {
		return 'elementor';
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return true === $this->guard->require_v4();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $design Diseño neutro normalizado.
	 * @param string               $title  Título.
	 */
	public function create_draft( array $design, string $title ) {
		$ready = $this->guard->require_v4();

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$this->warnings = array();
		$this->dropped  = 0;
		$this->budget   = ElementorTreeValidator::MAX_NODES;
		$this->capped   = false;
		$validator      = $this->guard->validator();
		$tree           = array();

		foreach ( is_array( $design['sections'] ?? null ) ? $design['sections'] : array() as $index => $section ) {
			$node = $this->section( (array) $section );
			$kept = $this->prune( $validator, $node, true, 'sections[' . $index . ']' );

			if ( null !== $kept ) {
				$tree[] = $kept;
			}
		}

		if ( $this->was_capped() ) {
			$this->warn( sprintf( 'Se omitieron elementos por el tope de %d de Elementor.', ElementorTreeValidator::MAX_NODES ) );
		}

		if ( array() === $tree ) {
			return new WP_Error(
				'nexo_mcp_clone_empty_design',
				__( 'Elementor rechazó todas las secciones del diseño: no se creó nada.', 'nexo-mcp' ),
				array( 'warnings' => $this->warnings )
			);
		}

		$created = $this->creator->create(
			array(
				'title'    => $title,
				'elements' => $tree,
			)
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return array(
			'post_id'  => (int) $created['id'],
			'edit_url' => (string) ( $created['edit_url'] ?? '' ),
			'builder'  => $this->slug(),
			'warnings' => $this->warnings,
			'stats'    => array(
				'nodes'   => (int) ( $created['nodes'] ?? 0 ),
				'dropped' => $this->dropped,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $tokens `design.tokens`.
	 */
	public function global_styles_proposal( array $tokens ): array {
		$colors = array();
		$fonts  = array();
		$kit    = array();
		$typo   = array();

		foreach ( is_array( $tokens['colors'] ?? null ) ? $tokens['colors'] : array() as $color ) {
			if ( is_array( $color ) && is_string( $color['role'] ?? null ) && is_string( $color['value'] ?? null ) ) {
				$colors[] = array(
					'role'  => $color['role'],
					'value' => $color['value'],
				);
				$kit[]    = array(
					'title' => self::TITLE_PREFIX . $color['role'],
					'color' => $color['value'],
				);
			}
		}

		foreach ( is_array( $tokens['fonts'] ?? null ) ? $tokens['fonts'] : array() as $font ) {
			if ( is_array( $font ) && is_string( $font['role'] ?? null ) && is_string( $font['family'] ?? null ) ) {
				$fonts[] = array(
					'role'   => $font['role'],
					'family' => $font['family'],
				);
				$item    = array(
					'title'                  => self::TITLE_PREFIX . $font['role'],
					'typography_typography'  => 'custom',
					'typography_font_family' => $font['family'],
				);

				if ( isset( $font['weight'] ) && is_int( $font['weight'] ) && $font['weight'] >= 100 && $font['weight'] <= 900 ) {
					$item['typography_font_weight'] = (string) $font['weight'];
				}

				$typo[] = $item;
			}
		}

		$arguments = array();

		if ( array() !== $kit ) {
			$arguments['colors'] = $kit;
		}

		if ( array() !== $typo ) {
			$arguments['typography'] = $typo;
		}

		return array(
			'builder' => $this->slug(),
			'colors'  => $colors,
			'fonts'   => $fonts,
			'apply'   => array() === $arguments
				? array()
				: array(
					array(
						'tool'      => 'nexo-mcp/update-kit-globals',
						'arguments' => $arguments,
					),
				),
			'note'    => 'Se aplica sólo si el usuario lo confirma',
		);
	}

	/**
	 * Si algún nodo se omitió por el tope de elementos en la llamada en curso.
	 */
	private function was_capped(): bool {
		return $this->capped;
	}

	/**
	 * Comprueba un nodo y sus hijos; devuelve lo que se queda.
	 *
	 * @param ElementorTreeValidator $validator Validador.
	 * @param array<string, mixed>   $node      Nodo.
	 * @param bool                   $root      Si cuelga de la raíz de la página.
	 * @param string                 $path      Ruta en el diseño, para los mensajes.
	 * @return array<string, mixed>|null
	 */
	private function prune( ElementorTreeValidator $validator, array $node, bool $root, string $path ): ?array {
		if ( $this->budget <= 0 ) {
			$this->capped = true;
			++$this->dropped;

			return null;
		}

		$children = is_array( $node['elements'] ?? null ) ? $node['elements'] : array();
		$probe    = $node;
		unset( $probe['elements'] );

		$problem = $this->problem( $validator, $probe, $root );

		if ( null !== $problem && ( isset( $probe['styles'] ) || isset( $probe['settings']['classes'] ) ) ) {
			unset( $probe['styles'], $probe['settings']['classes'] );

			if ( isset( $probe['settings'] ) && array() === $probe['settings'] ) {
				unset( $probe['settings'] );
			}

			$retry = $this->problem( $validator, $probe, $root );

			if ( null === $retry ) {
				$this->warn( sprintf( '%s: se omitieron los estilos (%s).', $path, $problem ) );
				$node    = $probe;
				$problem = null;
			}
		}

		if ( null !== $problem ) {
			++$this->dropped;
			$this->warn( sprintf( '%s: se omitió el elemento %s (%s).', $path, (string) ( $node['type'] ?? '?' ), $problem ) );

			return null;
		}

		--$this->budget;

		$kept = array();

		foreach ( $children as $index => $child ) {
			$result = $this->prune( $validator, (array) $child, false, $path . '.children[' . $index . ']' );

			if ( null !== $result ) {
				$kept[] = $result;
			}
		}

		if ( array() !== $kept ) {
			$node['elements'] = $kept;
		} else {
			unset( $node['elements'] );
		}

		return $node;
	}

	/**
	 * Motivo por el que el validador rechaza el nodo (sin hijos), o null.
	 *
	 * @param ElementorTreeValidator $validator Validador.
	 * @param array<string, mixed>   $probe     Nodo sin hijos.
	 * @param bool                   $root      Si cuelga de la raíz.
	 */
	private function problem( ElementorTreeValidator $validator, array $probe, bool $root ): ?string {
		$list   = $root ? array( $probe ) : array(
			array(
				'type'     => 'e-flexbox',
				'elements' => array( $probe ),
			),
		);
		$result = $validator->validate( $list );

		return is_wp_error( $result ) ? $result->get_error_message() : null;
	}

	/**
	 * Registra una advertencia.
	 *
	 * @param string $message Mensaje.
	 */
	private function warn( string $message ): void {
		$this->warnings[] = array(
			'source'  => $this->slug(),
			'message' => $message,
		);
	}

	/**
	 * Sección neutra → contenedor raíz.
	 *
	 * @param array<string, mixed> $section Sección.
	 * @return array<string, mixed>
	 */
	private function section( array $section ): array {
		$role = (string) ( $section['role'] ?? 'generic' );
		$tag  = array(
			'header' => 'header',
			'footer' => 'footer',
			'hero'   => 'section',
		)[ $role ] ?? ( 'generic' === $role ? 'div' : 'section' );

		return $this->container( (array) ( $section['layout'] ?? array() ), array(), (array) ( $section['children'] ?? array() ), $tag );
	}

	/**
	 * Contenedor con su diseño y sus hijos.
	 *
	 * @param array<string, mixed> $layout   Diseño.
	 * @param array<string, mixed> $style    Estilo del nodo.
	 * @param array<int, mixed>    $children Hijos neutros.
	 * @param string|null          $tag      Etiqueta HTML.
	 * @return array<string, mixed>
	 */
	private function container( array $layout, array $style, array $children, ?string $tag = null ): array {
		$direction = 'row' === ( $layout['direction'] ?? 'column' ) ? 'row' : 'column';
		$props     = array( 'flex-direction' => $this->prop( 'string', $direction ) );

		if ( isset( $layout['gap'] ) ) {
			$props['gap'] = $this->size( (int) $layout['gap'] );
		}

		if ( isset( $layout['align'] ) ) {
			$map = array(
				'left'   => 'flex-start',
				'center' => 'center',
				'right'  => 'flex-end',
			);
			$props[ 'row' === $direction ? 'justify-content' : 'align-items' ] = $this->prop( 'string', $map[ $layout['align'] ] ?? 'flex-start' );
		}

		if ( is_array( $layout['padding'] ?? null ) ) {
			$props['padding'] = $this->box( $layout['padding'] );
		}

		if ( is_array( $layout['background'] ?? null ) && is_string( $layout['background']['color'] ?? null ) ) {
			$props['background'] = $this->background( $layout['background']['color'] );
		}

		$node = $this->node( 'e-flexbox', array(), $props + $this->style_props( $style ) );

		if ( null !== $tag ) {
			$node['settings']['tag'] = $this->prop( 'string', $tag );
		}

		$node['elements'] = array();

		foreach ( $children as $child ) {
			if ( is_array( $child ) ) {
				$node['elements'][] = $this->child( $child );
			}
		}

		return $node;
	}

	/**
	 * Nodo hijo neutro → nodo atómico.
	 *
	 * @param array<string, mixed> $child Nodo neutro.
	 * @return array<string, mixed>
	 */
	private function child( array $child ): array {
		$style = is_array( $child['style'] ?? null ) ? $child['style'] : array();
		$text  = esc_html( (string) ( $child['text'] ?? '' ) );

		switch ( $child['type'] ?? '' ) {
			case 'heading':
				$level = max( 1, min( 6, (int) ( $child['level'] ?? 2 ) ) );

				return $this->node(
					'e-heading',
					array(
						'title' => $this->prop( 'escaped-html', $text ),
						'tag'   => $this->prop( 'string', 'h' . $level ),
					),
					$this->style_props( $style )
				);

			case 'text':
				return $this->node( 'e-paragraph', array( 'paragraph' => $this->prop( 'escaped-html', $text ) ), $this->style_props( $style ) );

			case 'button':
				return $this->node( 'e-button', array( 'text' => $this->prop( 'escaped-html', $text ) ), $this->style_props( $style ) );

			case 'image':
				$props = $this->style_props( $style );

				if ( isset( $child['width'] ) ) {
					$props['width'] = $this->size( (int) $child['width'] );
				}

				if ( isset( $child['height'] ) ) {
					$props['height'] = $this->size( (int) $child['height'] );
				}

				return $this->node( 'e-image', array(), $props );

			case 'divider':
				return $this->node( 'e-divider', array(), $this->style_props( $style ) );

			case 'spacer':
				return $this->node( 'e-div-block', array(), array( 'height' => $this->size( (int) ( $child['height'] ?? 0 ) ) ) );

			case 'container':
				return $this->container(
					(array) ( $child['layout'] ?? array() ),
					$style,
					(array) ( $child['children'] ?? array() )
				);
		}

		// El esquema neutro es cerrado; llegar aquí es un diseño no normalizado: el validador lo rechaza y se omite.
		return array( 'type' => 'e-unknown' );
	}

	/**
	 * Arma un nodo con su estilo local.
	 *
	 * @param string               $type     Tipo atómico.
	 * @param array<string, mixed> $settings Ajustes.
	 * @param array<string, mixed> $props    Propiedades de estilo.
	 * @return array<string, mixed>
	 */
	private function node( string $type, array $settings, array $props ): array {
		$node = array( 'type' => $type );

		if ( array() !== $props ) {
			$settings['classes'] = $this->prop( 'classes', array( self::STYLE_ID ) );
			$node['styles']      = array(
				self::STYLE_ID => array(
					'id'       => self::STYLE_ID,
					'type'     => 'class',
					'label'    => 'nexo-clone',
					'variants' => array(
						array(
							'meta'       => array(
								'breakpoint' => 'desktop',
								'state'      => null,
							),
							'props'      => $props,
							'custom_css' => null,
						),
					),
				),
			);
		}

		if ( array() !== $settings ) {
			$node['settings'] = $settings;
		}

		return $node;
	}

	/**
	 * Estilo neutro → propiedades de estilo de Elementor.
	 *
	 * @param array<string, mixed> $style Estilo neutro.
	 * @return array<string, mixed>
	 */
	private function style_props( array $style ): array {
		$props = array();

		if ( isset( $style['color'] ) ) {
			$props['color'] = $this->prop( 'color', (string) $style['color'] );
		}

		if ( isset( $style['background'] ) ) {
			$props['background'] = $this->background( (string) $style['background'] );
		}

		if ( isset( $style['font_size'] ) ) {
			$props['font-size'] = $this->size( (int) $style['font_size'] );
		}

		if ( isset( $style['font_weight'] ) ) {
			$props['font-weight'] = $this->prop( 'string', (string) $style['font_weight'] );
		}

		if ( isset( $style['text_align'] ) ) {
			$align               = array(
				'left'  => 'start',
				'right' => 'end',
			);
			$props['text-align'] = $this->prop( 'string', $align[ $style['text_align'] ] ?? (string) $style['text_align'] );
		}

		if ( is_array( $style['padding'] ?? null ) ) {
			$props['padding'] = $this->box( $style['padding'] );
		}

		if ( is_array( $style['margin'] ?? null ) ) {
			$props['margin'] = $this->box( $style['margin'] );
		}

		if ( isset( $style['radius'] ) ) {
			$props['border-radius'] = $this->size( (int) $style['radius'] );
		}

		return $props;
	}

	/**
	 * Prop atómico.
	 *
	 * @param string $type  `$$type`.
	 * @param mixed  $value Valor.
	 * @return array<string, mixed>
	 */
	private function prop( string $type, $value ): array {
		return array(
			'$$type' => $type,
			'value'  => $value,
		);
	}

	/**
	 * Tamaño en px.
	 *
	 * @param int $px Píxeles.
	 * @return array<string, mixed>
	 */
	private function size( int $px ): array {
		return $this->prop(
			'size',
			array(
				'size' => $px,
				'unit' => 'px',
			)
		);
	}

	/**
	 * Caja de cuatro lados.
	 *
	 * @param array<string, mixed> $box top/right/bottom/left en px.
	 * @return array<string, mixed>
	 */
	private function box( array $box ): array {
		return $this->prop(
			'dimensions',
			array(
				'block-start'  => $this->size( (int) ( $box['top'] ?? 0 ) ),
				'inline-end'   => $this->size( (int) ( $box['right'] ?? 0 ) ),
				'block-end'    => $this->size( (int) ( $box['bottom'] ?? 0 ) ),
				'inline-start' => $this->size( (int) ( $box['left'] ?? 0 ) ),
			)
		);
	}

	/**
	 * Fondo de color.
	 *
	 * @param string $hex Color `#rrggbb`.
	 * @return array<string, mixed>
	 */
	private function background( string $hex ): array {
		return $this->prop( 'background', array( 'color' => $this->prop( 'color', $hex ) ) );
	}
}
