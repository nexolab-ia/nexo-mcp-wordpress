<?php
/**
 * Traductor del diseño neutro a Divi 5.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use NexoDev\NexoMCP\Builders\Divi5ContentWriter;
use NexoDev\NexoMCP\Builders\Divi5PageCreator;
use NexoDev\NexoMCP\Builders\DiviTreeValidator;
use WP_Error;

/**
 * Arma el árbol de `create-divi-page` y lo guarda con {@see Divi5PageCreator} (validación, borrador y deshacer).
 *
 * - sección → `divi/section` con filas (`divi/row`) y columnas (`divi/column`): `layout.columns` (1 a 6, columnas iguales)
 *   es el número de columnas de la fila y los hijos se reparten por turnos. Con una sola columna, cada `container`
 *   hijo abre su propia fila; en una celda los contenedores se aplanan (Divi no anida filas);
 * - `heading` → `divi/heading` (h1-h6), `text` → `divi/text`, `button` → `divi/button`, `image` → `divi/image`,
 *   `divider` → `divi/divider`, `spacer` → `divi/divider` sin línea y con relleno (el espaciador de Divi);
 * - los botones no llevan enlace (S4: ningún enlace del origen; se omite `linkUrl`) y las
 *   imágenes no llevan `src`: Divi muestra su marcador;
 * - el estilo neutro pasa a atributos locales de escritorio: fondo, relleno, margen, color, tamaño, peso y alineación del
 *   texto. Lo que Divi no admite en el catálogo (`gap`, `radius`, ancho y alto de imagen) no se traduce.
 *
 * Cada nodo se comprueba con el validador: sin estilos si fallan sólo ellos, y fuera (con una advertencia) si sigue
 * fallando; también se omiten los que pasan el tope de {@see DiviTreeValidator::MAX_NODES}.
 */
final class Divi5Mapper implements DesignMapper {

	private const MAX_COLUMNS = 6;

	private const COLUMN_TYPES = array(
		1 => '4_4',
		2 => '1_2',
		3 => '1_3',
		4 => '1_4',
		5 => '1_5',
		6 => '1_6',
	);

	private const TITLE_PREFIX = 'Clon: ';

	/**
	 * Creador de páginas.
	 *
	 * @var Divi5PageCreator
	 */
	private Divi5PageCreator $creator;

	/**
	 * Validador de nodos.
	 *
	 * @var DiviTreeValidator
	 */
	private DiviTreeValidator $validator;

	/**
	 * Indica si Divi 5 está instalado: fn(): bool.
	 *
	 * @var callable
	 */
	private $divi5_active;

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
	 * Nodos de Divi que caben todavía.
	 *
	 * @var int
	 */
	private int $budget = 0;

	/**
	 * Nodos de Divi conservados.
	 *
	 * @var int
	 */
	private int $kept = 0;

	/**
	 * Si algún nodo se omitió por el tope de elementos.
	 *
	 * @var bool
	 */
	private bool $capped = false;

	/**
	 * Si ya se avisó de que había columnas de más.
	 *
	 * @var bool
	 */
	private bool $columns_warned = false;

	/**
	 * Construye el traductor.
	 *
	 * @param Divi5PageCreator|null  $creator      Creador (las pruebas ponen uno con dobles).
	 * @param DiviTreeValidator|null $validator    Validador de nodos (el mismo del creador).
	 * @param callable|null          $divi5_active fn(): bool. Por omisión, Divi 5 instalado.
	 */
	public function __construct( ?Divi5PageCreator $creator = null, ?DiviTreeValidator $validator = null, ?callable $divi5_active = null ) {
		$this->validator    = $validator ?? new DiviTreeValidator();
		$this->creator      = $creator ?? new Divi5PageCreator( $this->validator, $divi5_active );
		$this->divi5_active = $divi5_active ?? array( Divi5ContentWriter::class, 'divi5_installed' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'divi5';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Divi 5';
	}

	/**
	 * {@inheritDoc}
	 */
	public function builder_slug(): string {
		return 'divi5';
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return true === (bool) ( $this->divi5_active )();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $design Diseño neutro normalizado.
	 * @param string               $title  Título.
	 */
	public function create_draft( array $design, string $title ) {
		if ( ! $this->available() ) {
			return Divi5ContentWriter::required_error();
		}

		$this->warnings       = array();
		$this->dropped        = 0;
		$this->kept           = 0;
		$this->budget         = DiviTreeValidator::MAX_NODES;
		$this->capped         = false;
		$this->columns_warned = false;
		$tree                 = array();

		foreach ( is_array( $design['sections'] ?? null ) ? $design['sections'] : array() as $index => $section ) {
			$kept = $this->prune( $this->section( (array) $section ), 'divi/placeholder', 'sections[' . $index . ']' );

			if ( null !== $kept ) {
				$tree[] = $kept;
			}
		}

		if ( $this->was_capped() ) {
			$this->warn( sprintf( 'Se omitieron elementos por el tope de %d de Divi.', DiviTreeValidator::MAX_NODES ) );
		}

		if ( array() === $tree ) {
			return new WP_Error(
				'nexo_mcp_clone_empty_design',
				__( 'Divi 5 rechazó todas las secciones del diseño: no se creó nada.', 'nexo-mcp' ),
				array( 'warnings' => $this->warnings )
			);
		}

		$created = $this->creator->create(
			array(
				'title'    => $title,
				'sections' => $tree,
			)
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$id      = (int) $created['id'];
		$preview = (string) ( $created['preview_url'] ?? '' );

		return array(
			'post_id'  => $id,
			'edit_url' => '' !== $preview ? add_query_arg( 'et_fb', '1', $preview ) : admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'builder'  => $this->slug(),
			'warnings' => $this->warnings,
			'stats'    => array(
				'nodes'   => $this->kept,
				'dropped' => $this->dropped,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Los colores del Customizer (`accent`, `secondary_accent`, `header`, `font`, `link`) y las fuentes van a
	 * `set-divi-typography`; todos los colores del diseño van además como colores globales (`set-divi-global-color`).
	 *
	 * @param array<string, mixed> $tokens `design.tokens`.
	 */
	public function global_styles_proposal( array $tokens ): array {
		$colors    = array();
		$fonts     = array();
		$apply     = array();
		$by_role   = array();
		$customize = array(
			'primary'   => array( 'accent' ),
			'secondary' => array( 'secondary_accent' ),
			'text'      => array( 'font', 'header' ),
			'accent'    => array( 'link' ),
		);

		foreach ( is_array( $tokens['colors'] ?? null ) ? $tokens['colors'] : array() as $color ) {
			if ( is_array( $color ) && is_string( $color['role'] ?? null ) && is_string( $color['value'] ?? null ) ) {
				$colors[]                  = array(
					'role'  => $color['role'],
					'value' => $color['value'],
				);
				$by_role[ $color['role'] ] = $color['value'];
				$apply[]                   = array(
					'tool'      => 'nexo-mcp/set-divi-global-color',
					'arguments' => array(
						'label' => self::TITLE_PREFIX . $color['role'],
						'color' => $color['value'],
					),
				);
			}
		}

		$typography = array();

		foreach ( is_array( $tokens['fonts'] ?? null ) ? $tokens['fonts'] : array() as $font ) {
			if ( ! is_array( $font ) || ! is_string( $font['role'] ?? null ) || ! is_string( $font['family'] ?? null ) ) {
				continue;
			}

			$fonts[] = array(
				'role'   => $font['role'],
				'family' => $font['family'],
			);
			$prefix  = 'heading' === $font['role'] ? 'heading' : ( 'body' === $font['role'] ? 'body' : '' );

			if ( '' === $prefix ) {
				continue;
			}

			$typography[ $prefix . '_font' ] = $font['family'];

			if ( isset( $font['weight'] ) && is_int( $font['weight'] ) && $font['weight'] >= 100 && $font['weight'] <= 900 ) {
				$typography[ $prefix . '_font_weight' ] = $font['weight'];
			}
		}

		$customizer = array();

		foreach ( $customize as $role => $names ) {
			if ( isset( $by_role[ $role ] ) ) {
				foreach ( $names as $name ) {
					$customizer[ $name ] = $by_role[ $role ];
				}
			}
		}

		if ( array() !== $customizer ) {
			$typography['colors'] = $customizer;
		}

		if ( array() !== $typography ) {
			$apply[] = array(
				'tool'      => 'nexo-mcp/set-divi-typography',
				'arguments' => $typography,
			);
		}

		return array(
			'builder' => $this->slug(),
			'colors'  => $colors,
			'fonts'   => $fonts,
			'apply'   => $apply,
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
	 * @param array<string, mixed> $node        Nodo (con `fallback`: atributos de contenido sin estilo).
	 * @param string               $parent_type Tipo del padre.
	 * @param string               $path        Ruta en el diseño, para los mensajes.
	 * @return array<string, mixed>|null
	 */
	private function prune( array $node, string $parent_type, string $path ): ?array {
		if ( $this->budget <= 0 ) {
			$this->capped = true;
			++$this->dropped;

			return null;
		}

		$children = is_array( $node['children'] ?? null ) ? $node['children'] : array();
		$fallback = is_array( $node['fallback'] ?? null ) ? $node['fallback'] : null;
		$probe    = array( 'type' => $node['type'] );

		if ( isset( $node['attrs'] ) ) {
			$probe['attrs'] = $node['attrs'];
		}

		$problem = $this->problem( $probe, $parent_type );
		$attrs   = $node['attrs'] ?? null;

		if ( null !== $problem && null !== $attrs && $fallback !== $attrs ) {
			$retry = array( 'type' => $node['type'] );

			if ( array() !== $fallback && null !== $fallback ) {
				$retry['attrs'] = $fallback;
			}

			if ( null === $this->problem( $retry, $parent_type ) ) {
				$this->warn( sprintf( '%s: se omitieron los estilos (%s).', $path, $problem ) );
				$attrs   = $retry['attrs'] ?? null;
				$problem = null;
			}
		}

		if ( null !== $problem ) {
			++$this->dropped;
			$this->warn( sprintf( '%s: se omitió el módulo %s (%s).', $path, (string) $node['type'], $problem ) );

			return null;
		}

		--$this->budget;
		++$this->kept;

		$out = array( 'type' => $node['type'] );

		if ( null !== $attrs && array() !== $attrs ) {
			$out['attrs'] = $attrs;
		}

		$list = array();

		foreach ( $children as $index => $child ) {
			$result = $this->prune( (array) $child, (string) $node['type'], $path . '.children[' . $index . ']' );

			if ( null !== $result ) {
				$list[] = $result;
			}
		}

		// Una estructura sin nada dentro no aporta nada: se omite con sus huecos.
		if ( array() === $list && in_array( $node['type'], array( 'divi/section', 'divi/row', 'divi/column' ), true ) ) {
			--$this->kept;
			++$this->budget;
			++$this->dropped;
			$this->warn( sprintf( '%s: se omitió el módulo %s (quedó vacío).', $path, (string) $node['type'] ) );

			return null;
		}

		if ( array() !== $list ) {
			$out['children'] = $list;
		}

		return $out;
	}

	/**
	 * Motivo por el que el validador rechaza el nodo (sin hijos), o null.
	 *
	 * @param array<string, mixed> $probe       Nodo sin hijos.
	 * @param string               $parent_type Tipo del padre.
	 */
	private function problem( array $probe, string $parent_type ): ?string {
		$result = $this->validator->validate_tree( array( $probe ), $parent_type );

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
	 * Sección neutra → `divi/section`.
	 *
	 * @param array<string, mixed> $section Sección.
	 * @return array<string, mixed>
	 */
	private function section( array $section ): array {
		$layout = (array) ( $section['layout'] ?? array() );
		$design = $this->layout_attrs( $layout );
		$rows   = $this->flow( $layout, (array) ( $section['children'] ?? array() ), false );
		$meta   = array();

		$this->put( $meta, 'module.meta.adminLabel', (string) ( $section['role'] ?? 'generic' ) );

		return $this->module( 'divi/section', array_replace_recursive( $meta, $design ), $rows );
	}

	/**
	 * Hijos de un contenedor → filas.
	 *
	 * Con una columna, cada `container` hijo abre sus filas y los demás nodos seguidos comparten una; con más, una sola
	 * fila reparte todos los hijos.
	 *
	 * @param array<string, mixed> $layout   Diseño del contenedor.
	 * @param array<int, mixed>    $children Hijos neutros.
	 * @param bool                 $decorate Si el fondo y el relleno del contenedor van en cada fila.
	 * @return list<array<string, mixed>>
	 */
	private function flow( array $layout, array $children, bool $decorate ): array {
		$children = array_values( array_filter( $children, 'is_array' ) );

		if ( array() === $children ) {
			return array();
		}

		$design  = $decorate ? $this->layout_attrs( $layout ) : array();
		$align   = isset( $layout['align'] ) ? (string) $layout['align'] : null;
		$columns = $this->columns( (int) ( $layout['columns'] ?? 1 ) );

		if ( $columns > 1 ) {
			return array( $this->row( $columns, $children, $design, $align ) );
		}

		$rows = array();
		$run  = array();

		foreach ( $children as $child ) {
			if ( 'container' !== ( $child['type'] ?? '' ) ) {
				$run[] = $child;
				continue;
			}

			if ( array() !== $run ) {
				$rows[] = $this->row( 1, $run, $design, $align );
				$run    = array();
			}

			$inner = $this->flow_container( $child, $align );
			array_push( $rows, ...$inner );
		}

		if ( array() !== $run ) {
			$rows[] = $this->row( 1, $run, $design, $align );
		}

		return $rows;
	}

	/**
	 * Un `container` a nivel de fila → sus filas (con su estilo).
	 *
	 * @param array<string, mixed> $container Nodo neutro.
	 * @param string|null          $inherited Alineación heredada.
	 * @return list<array<string, mixed>>
	 */
	private function flow_container( array $container, ?string $inherited ): array {
		$layout = (array) ( $container['layout'] ?? array() );
		$style  = is_array( $container['style'] ?? null ) ? $container['style'] : array();

		if ( ! isset( $layout['align'] ) && null !== $inherited ) {
			$layout['align'] = $inherited;
		}

		if ( ! isset( $layout['background'] ) && isset( $style['background'] ) ) {
			$layout['background'] = array( 'color' => $style['background'] );
		}

		if ( ! isset( $layout['padding'] ) && isset( $style['padding'] ) ) {
			$layout['padding'] = $style['padding'];
		}

		return $this->flow( $layout, (array) ( $container['children'] ?? array() ), true );
	}

	/**
	 * Fila con `$columns` columnas iguales; los hijos se reparten por turnos.
	 *
	 * @param int                  $columns  Columnas pedidas.
	 * @param array<int, mixed>    $children Hijos neutros.
	 * @param array<string, mixed> $design   Atributos de la fila.
	 * @param string|null          $align    Alineación del contenido.
	 * @return array<string, mixed>
	 */
	private function row( int $columns, array $children, array $design, ?string $align ): array {
		$used  = max( 1, min( $columns, count( $children ) ) );
		$cells = array_fill( 0, $used, array() );

		foreach ( array_values( $children ) as $i => $child ) {
			foreach ( $this->leaves( (array) $child, $align ) as $leaf ) {
				$cells[ $i % $used ][] = $leaf;
			}
		}

		$cols = array();

		foreach ( $cells as $leaves ) {
			$attrs = array();
			$this->put( $attrs, 'module.advanced.type', self::COLUMN_TYPES[ $used ] );
			$cols[] = $this->module( 'divi/column', $attrs, $leaves );
		}

		return $this->module( 'divi/row', $design, $cols );
	}

	/**
	 * Columnas de Divi para las pedidas (tope de 6).
	 *
	 * @param int $requested Columnas del diseño.
	 */
	private function columns( int $requested ): int {
		if ( $requested > self::MAX_COLUMNS ) {
			if ( ! $this->columns_warned ) {
				$this->warn( sprintf( 'Divi admite hasta %d columnas iguales por fila: se usaron %d.', self::MAX_COLUMNS, self::MAX_COLUMNS ) );
				$this->columns_warned = true;
			}

			return self::MAX_COLUMNS;
		}

		return max( 1, $requested );
	}

	/**
	 * Módulos de contenido de un nodo neutro; los contenedores se aplanan.
	 *
	 * @param array<string, mixed> $node  Nodo neutro.
	 * @param string|null          $align Alineación heredada.
	 * @return list<array<string, mixed>>
	 */
	private function leaves( array $node, ?string $align ): array {
		if ( 'container' === ( $node['type'] ?? '' ) ) {
			$layout = (array) ( $node['layout'] ?? array() );
			$align  = isset( $layout['align'] ) ? (string) $layout['align'] : $align;
			$out    = array();

			foreach ( (array) ( $node['children'] ?? array() ) as $child ) {
				if ( is_array( $child ) ) {
					array_push( $out, ...$this->leaves( $child, $align ) );
				}
			}

			return $out;
		}

		return array( $this->leaf( $node, $align ) );
	}

	/**
	 * Nodo neutro de contenido → módulo.
	 *
	 * @param array<string, mixed> $child Nodo neutro.
	 * @param string|null          $align Alineación del contenedor.
	 * @return array<string, mixed>
	 */
	private function leaf( array $child, ?string $align ): array {
		$style = is_array( $child['style'] ?? null ) ? $child['style'] : array();

		if ( ! isset( $style['text_align'] ) && null !== $align ) {
			$style['text_align'] = $align;
		}

		$text    = (string) ( $child['text'] ?? '' );
		$content = array();
		$design  = array();

		switch ( $child['type'] ?? '' ) {
			case 'heading':
				$type = 'divi/heading';
				$this->put( $content, 'title.innerContent', $text );
				$font = $this->font( $style );
				$this->put_font( $design, 'title.decoration.font.font', $font + array( 'headingLevel' => 'h' . max( 1, min( 6, (int) ( $child['level'] ?? 2 ) ) ) ) );
				$this->spacing( $design, $style, 'module.decoration.spacing' );
				$this->background( $design, $style );
				break;

			case 'text':
				$type = 'divi/text';
				$this->put( $content, 'content.innerContent', '<p>' . esc_html( $text ) . '</p>' );
				$font = $this->font( $style );
				unset( $font['textAlign'] );
				$this->put_font( $design, 'content.decoration.bodyFont.body.font', $font );

				if ( isset( $style['text_align'] ) ) {
					$this->put( $design, 'module.advanced.text.text', array( 'orientation' => (string) $style['text_align'] ) );
				}

				$this->spacing( $design, $style, 'module.decoration.spacing' );
				$this->background( $design, $style );
				break;

			case 'button':
				$type = 'divi/button';
				// Sin `linkUrl`: S4 prohíbe los enlaces del origen.
				$this->put( $content, 'button.innerContent', array( 'text' => $text ) );
				$font = $this->font( $style );
				unset( $font['textAlign'] );
				$this->put_font( $design, 'button.decoration.font.font', $font );

				if ( isset( $style['background'] ) ) {
					$this->put( $design, 'button.decoration.background', array( 'color' => (string) $style['background'] ) );
				}

				if ( in_array( $style['text_align'] ?? null, array( 'left', 'center', 'right' ), true ) ) {
					$this->put( $design, 'module.advanced.alignment', (string) $style['text_align'] );
				}

				$this->spacing( $design, $style, 'module.decoration.spacing' );
				break;

			case 'image':
				$type = 'divi/image';
				// Sin `src`: Divi muestra su marcador y ninguna imagen del origen llega a la página.
				$this->put( $content, 'image.innerContent', array( 'alt' => (string) ( $child['alt'] ?? '' ) ) );

				if ( in_array( $style['text_align'] ?? null, array( 'left', 'center', 'right' ), true ) ) {
					$this->put( $design, 'module.advanced.align', (string) $style['text_align'] );
				}

				$this->spacing( $design, $style, 'module.advanced.spacing' );
				$this->background( $design, $style );
				break;

			case 'divider':
				$type = 'divi/divider';
				$line = array( 'show' => 'on' );
				$tint = $style['color'] ?? ( $style['background'] ?? null );

				if ( is_string( $tint ) ) {
					$line['color'] = $tint;
				}

				$this->put( $design, 'divider.advanced.line', $line );
				$this->spacing( $design, $style, 'module.decoration.spacing' );
				break;

			case 'spacer':
				$type = 'divi/divider';
				$this->put( $design, 'divider.advanced.line', array( 'show' => 'off' ) );
				$this->put( $design, 'module.decoration.spacing', array( 'padding' => array( 'top' => max( 0, (int) ( $child['height'] ?? 0 ) ) . 'px' ) ) );
				break;

			default:
				// El esquema neutro es cerrado; un tipo desconocido es un diseño no normalizado: el validador lo rechaza.
				$type = 'divi/unknown';
		}

		$node             = $this->module( $type, array_replace_recursive( $content, $design ), array() );
		$node['fallback'] = $content;

		return $node;
	}

	/**
	 * Arma un módulo.
	 *
	 * @param string                           $type     Nombre de bloque.
	 * @param array<string, mixed>             $attrs    Atributos.
	 * @param array<int, array<string, mixed>> $children Hijos.
	 * @return array<string, mixed>
	 */
	private function module( string $type, array $attrs, array $children ): array {
		$node = array( 'type' => $type );

		if ( array() !== $attrs ) {
			$node['attrs'] = $attrs;
		}

		if ( array() !== $children ) {
			$node['children'] = $children;
		}

		return $node;
	}

	/**
	 * Atributos de una sección o fila a partir del diseño (fondo y relleno).
	 *
	 * @param array<string, mixed> $layout Diseño neutro.
	 * @return array<string, mixed>
	 */
	private function layout_attrs( array $layout ): array {
		$attrs = array();

		if ( is_array( $layout['background'] ?? null ) && is_string( $layout['background']['color'] ?? null ) ) {
			$this->put( $attrs, 'module.decoration.background', array( 'color' => $layout['background']['color'] ) );
		}

		if ( is_array( $layout['padding'] ?? null ) ) {
			$this->put( $attrs, 'module.decoration.spacing', array( 'padding' => $this->box( $layout['padding'] ) ) );
		}

		return $attrs;
	}

	/**
	 * Tipografía neutra → objeto de fuente de Divi.
	 *
	 * @param array<string, mixed> $style Estilo neutro.
	 * @return array<string, string>
	 */
	private function font( array $style ): array {
		$font = array();

		if ( isset( $style['font_size'] ) ) {
			$font['size'] = (int) $style['font_size'] . 'px';
		}

		if ( isset( $style['font_weight'] ) ) {
			$font['weight'] = (string) (int) $style['font_weight'];
		}

		if ( isset( $style['color'] ) ) {
			$font['color'] = (string) $style['color'];
		}

		if ( isset( $style['text_align'] ) ) {
			$font['textAlign'] = (string) $style['text_align'];
		}

		return $font;
	}

	/**
	 * Escribe la fuente si trae algo.
	 *
	 * @param array<string, mixed>  $attrs Atributos.
	 * @param string                $path  Ruta.
	 * @param array<string, string> $font Fuente.
	 */
	private function put_font( array &$attrs, string $path, array $font ): void {
		if ( array() !== $font ) {
			$this->put( $attrs, $path, $font );
		}
	}

	/**
	 * Relleno y margen del estilo.
	 *
	 * @param array<string, mixed> $attrs Atributos.
	 * @param array<string, mixed> $style Estilo neutro.
	 * @param string               $path  Ruta del espaciado del módulo.
	 */
	private function spacing( array &$attrs, array $style, string $path ): void {
		$value = array();

		if ( is_array( $style['padding'] ?? null ) ) {
			$value['padding'] = $this->box( $style['padding'] );
		}

		if ( is_array( $style['margin'] ?? null ) ) {
			$value['margin'] = $this->box( $style['margin'] );
		}

		if ( array() !== $value ) {
			$this->put( $attrs, $path, $value );
		}
	}

	/**
	 * Fondo de color del estilo.
	 *
	 * @param array<string, mixed> $attrs Atributos.
	 * @param array<string, mixed> $style Estilo neutro.
	 */
	private function background( array &$attrs, array $style ): void {
		if ( isset( $style['background'] ) ) {
			$this->put( $attrs, 'module.decoration.background', array( 'color' => (string) $style['background'] ) );
		}
	}

	/**
	 * Caja de cuatro lados en px.
	 *
	 * @param array<string, mixed> $box top/right/bottom/left.
	 * @return array<string, string>
	 */
	private function box( array $box ): array {
		return array(
			'top'    => (int) ( $box['top'] ?? 0 ) . 'px',
			'right'  => (int) ( $box['right'] ?? 0 ) . 'px',
			'bottom' => (int) ( $box['bottom'] ?? 0 ) . 'px',
			'left'   => (int) ( $box['left'] ?? 0 ) . 'px',
		);
	}

	/**
	 * Guarda un valor de escritorio en la ruta de atributos (`a.b.c` → `a.b.c.desktop.value`).
	 *
	 * @param array<string, mixed> $attrs Atributos.
	 * @param string               $path  Ruta.
	 * @param mixed                $value Valor.
	 */
	private function put( array &$attrs, string $path, $value ): void {
		$cursor = &$attrs;

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! isset( $cursor[ $key ] ) || ! is_array( $cursor[ $key ] ) ) {
				$cursor[ $key ] = array();
			}

			$cursor = &$cursor[ $key ];
		}

		$cursor = array( 'desktop' => array( 'value' => $value ) );
	}
}
