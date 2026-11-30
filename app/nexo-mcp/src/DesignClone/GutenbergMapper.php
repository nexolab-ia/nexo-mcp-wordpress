<?php
/**
 * Traductor del diseño neutro a bloques del núcleo de WordPress (Gutenberg).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * Serializa el diseño como bloques `core/*` con atributos y HTML que el editor de bloques da por válidos.
 *
 * - sección → `core/group` (flex o constrained, relleno y fondo en `style`; `header`/`footer` como `tagName`);
 * - contenedor con `columns` > 1 → `core/columns` con tantos `core/column`; si no, `core/group` flex;
 * - `heading` → `core/heading`, `text` → `core/paragraph`, `button` → `core/buttons` > `core/button` SIN enlace,
 *   `image` → `core/image` SIN `src` (el editor muestra su marcador), `divider` → `core/separator`, `spacer` → `core/spacer`.
 * - Colores `#rrggbb` y medidas en px sólo por el atributo `style` del bloque; todo texto escapado.
 *
 * No hay herramienta del conector que escriba `theme.json` ni los estilos globales del tema de bloques, así que la
 * propuesta de estilos globales no trae llamadas que ejecutar: indica cómo aplicarla en el Editor del sitio.
 * La página se inserta con `wp_insert_post` (borrador nuevo): no existe un creador de bloques que reutilizar, y el
 * HTML ya sale escapado de aquí (el saneador del contenido de `create-page` lo deformaría).
 */
final class GutenbergMapper implements DesignMapper {

	private const FALLBACK_TITLE = 'Diseño clonado';
	private const HEX            = '/^#[0-9a-fA-F]{6}$/';

	/**
	 * Advertencias de la llamada en curso.
	 *
	 * @var list<array{source: string, message: string}>
	 */
	private array $warnings = array();

	/**
	 * Nodos convertidos.
	 *
	 * @var int
	 */
	private int $nodes = 0;

	/**
	 * Nodos omitidos.
	 *
	 * @var int
	 */
	private int $dropped = 0;

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'gutenberg';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Gutenberg (bloques del núcleo)';
	}

	/**
	 * {@inheritDoc}
	 */
	public function builder_slug(): string {
		return 'gutenberg';
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return function_exists( 'register_block_type' ) && function_exists( 'parse_blocks' ) && function_exists( 'serialize_block' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $design Diseño neutro normalizado.
	 * @param string               $title  Título.
	 */
	public function create_draft( array $design, string $title ) {
		if ( ! $this->available() ) {
			return new WP_Error(
				'nexo_mcp_clone_builder_unsupported',
				__( 'El editor de bloques no está disponible en este sitio. No se escribió nada.', 'nexo-mcp' )
			);
		}

		$this->warnings = array();
		$this->nodes    = 0;
		$this->dropped  = 0;
		$blocks         = array();

		foreach ( is_array( $design['sections'] ?? null ) ? $design['sections'] : array() as $index => $section ) {
			if ( ! is_array( $section ) ) {
				++$this->dropped;
				$this->warn( sprintf( 'sections[%d]: se omitió la sección (no es un objeto).', (int) $index ) );
				continue;
			}

			$blocks[] = $this->section( $section, 'sections[' . (int) $index . ']' );
		}

		if ( array() === $blocks ) {
			return new WP_Error(
				'nexo_mcp_clone_empty_design',
				__( 'El diseño no tiene secciones que convertir: no se creó nada.', 'nexo-mcp' ),
				array( 'warnings' => $this->warnings )
			);
		}

		$clean   = sanitize_text_field( $title );
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => '' === $clean ? self::FALLBACK_TITLE : $clean,
					'post_content' => serialize_blocks( $blocks ),
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return array(
			'post_id'  => (int) $post_id,
			'edit_url' => admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' ),
			'builder'  => $this->slug(),
			'warnings' => $this->warnings,
			'stats'    => array(
				'nodes'   => $this->nodes,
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

		foreach ( is_array( $tokens['colors'] ?? null ) ? $tokens['colors'] : array() as $color ) {
			if ( is_array( $color ) && is_string( $color['role'] ?? null ) && is_string( $color['value'] ?? null ) ) {
				$colors[] = array(
					'role'  => $color['role'],
					'value' => $color['value'],
				);
			}
		}

		foreach ( is_array( $tokens['fonts'] ?? null ) ? $tokens['fonts'] : array() as $font ) {
			if ( is_array( $font ) && is_string( $font['role'] ?? null ) && is_string( $font['family'] ?? null ) ) {
				$item = array(
					'role'   => $font['role'],
					'family' => $font['family'],
				);

				if ( isset( $font['weight'] ) && is_int( $font['weight'] ) ) {
					$item['weight'] = $font['weight'];
				}

				$fonts[] = $item;
			}
		}

		return array(
			'builder' => $this->slug(),
			'colors'  => $colors,
			'fonts'   => $fonts,
			'apply'   => array(),
			'note'    => 'El conector no tiene herramientas que escriban theme.json ni los estilos globales de un tema de bloques: no hay llamadas que ejecutar. Para aplicar esta propuesta, abre Apariencia › Editor › Estilos (Site Editor › Styles) y ajusta los colores y la tipografía a mano. No se cambió ningún ajuste.',
		);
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
	 * Arma un bloque.
	 *
	 * @param string                           $name     Nombre (`core/group`).
	 * @param array<string, mixed>             $attrs    Atributos.
	 * @param string                           $open     HTML antes de los hijos.
	 * @param string                           $close    HTML después de los hijos.
	 * @param array<int, array<string, mixed>> $children Bloques hijos.
	 * @return array<string, mixed>
	 */
	private function block( string $name, array $attrs, string $open, string $close = '', array $children = array() ): array {
		$content = array( $open );

		foreach ( $children as $unused ) {
			$content[] = null;
		}

		$content[] = $close;

		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $children,
			'innerHTML'    => $open . $close,
			'innerContent' => $content,
		);
	}

	/**
	 * Sección neutra → grupo raíz.
	 *
	 * @param array<string, mixed> $section Sección.
	 * @param string               $path    Ruta para los mensajes.
	 * @return array<string, mixed>
	 */
	private function section( array $section, string $path ): array {
		++$this->nodes;

		$role   = (string) ( $section['role'] ?? 'generic' );
		$layout = is_array( $section['layout'] ?? null ) ? $section['layout'] : array();
		$tag    = in_array( $role, array( 'header', 'footer' ), true ) ? $role : 'div';
		$inner  = $this->children( is_array( $section['children'] ?? null ) ? $section['children'] : array(), $path );

		if ( (int) ( $layout['columns'] ?? 1 ) > 1 ) {
			// Relleno y fondo van sólo en el grupo exterior: en `core/columns` se aplicarían dos veces.
			$bare = $layout;
			unset( $bare['padding'], $bare['background'] );
			$columns = $this->columns( $bare, array(), $inner );
			$inner   = array( $columns );
			// El grupo ya no reparte: lo hace `core/columns`.
			$layout['direction'] = 'column';
		}

		return $this->group( $layout, array(), $inner, $tag );
	}

	/**
	 * Convierte hijos neutros en bloques.
	 *
	 * @param array<int, mixed> $children Hijos.
	 * @param string            $path     Ruta.
	 * @return array<int, array<string, mixed>>
	 */
	private function children( array $children, string $path ): array {
		$out = array();

		foreach ( array_values( $children ) as $index => $child ) {
			$where = $path . '.children[' . $index . ']';

			if ( ! is_array( $child ) ) {
				++$this->dropped;
				$this->warn( sprintf( '%s: se omitió el nodo (no es un objeto).', $where ) );
				continue;
			}

			$block = $this->node( $child, $where );

			if ( null === $block ) {
				++$this->dropped;
				$this->warn( sprintf( '%s: se omitió el nodo de tipo «%s» (no se puede convertir a bloques).', $where, $this->plain( $child['type'] ?? '?' ) ) );
				continue;
			}

			++$this->nodes;
			$out[] = $block;
		}

		return $out;
	}

	/**
	 * Texto corto y seguro para un mensaje.
	 *
	 * @param mixed $value Valor.
	 */
	private function plain( $value ): string {
		return is_string( $value ) ? substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $value ) ?? '', 0, 30 ) : '?';
	}

	/**
	 * Nodo neutro → bloque.
	 *
	 * @param array<string, mixed> $node  Nodo.
	 * @param string               $where Ruta.
	 * @return array<string, mixed>|null
	 */
	private function node( array $node, string $where ): ?array {
		$style = is_array( $node['style'] ?? null ) ? $node['style'] : array();
		$text  = esc_html( (string) ( $node['text'] ?? '' ) );

		switch ( $node['type'] ?? '' ) {
			case 'heading':
				return $this->heading( $node, $style, $text );

			case 'text':
				return $this->paragraph( $style, $text );

			case 'button':
				return $this->button( $style, $text );

			case 'image':
				return $this->image( $node );

			case 'divider':
				return $this->block( 'core/separator', array(), '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );

			case 'spacer':
				$height = $this->px( $node['height'] ?? 0 );

				return $this->block(
					'core/spacer',
					array( 'height' => $height ),
					'<div style="height:' . esc_attr( $height ) . '" aria-hidden="true" class="wp-block-spacer"></div>'
				);

			case 'container':
				$layout   = is_array( $node['layout'] ?? null ) ? $node['layout'] : array();
				$children = $this->children( is_array( $node['children'] ?? null ) ? $node['children'] : array(), $where );

				return (int) ( $layout['columns'] ?? 1 ) > 1
					? $this->columns( $layout, $style, $children )
					: $this->group( $layout, $style, $children, 'div' );
		}

		return null;
	}

	/**
	 * Entero en px como texto («24px»), nunca negativo.
	 *
	 * @param mixed $value Valor.
	 */
	private function px( $value ): string {
		return max( 0, min( 10000, (int) ( is_numeric( $value ) ? $value : 0 ) ) ) . 'px';
	}

	/**
	 * Estilo neutro → atributo `style`, clases y CSS en línea del bloque.
	 *
	 * @param array<string, mixed> $style Estilo neutro.
	 * @return array{attrs: array<string, mixed>, classes: list<string>, css: string}
	 */
	private function style( array $style ): array {
		$attrs   = array();
		$classes = array();
		$css     = array();

		if ( is_string( $style['color'] ?? null ) && 1 === preg_match( self::HEX, $style['color'] ) ) {
			$attrs['color']['text'] = $style['color'];
			$classes[]              = 'has-text-color';
			$css[]                  = 'color:' . $style['color'];
		}

		if ( is_string( $style['background'] ?? null ) && 1 === preg_match( self::HEX, $style['background'] ) ) {
			$attrs['color']['background'] = $style['background'];
			$classes[]                    = 'has-background';
			$css[]                        = 'background-color:' . $style['background'];
		}

		if ( isset( $style['radius'] ) ) {
			$attrs['border']['radius'] = $this->px( $style['radius'] );
			$css[]                     = 'border-radius:' . $this->px( $style['radius'] );
		}

		if ( isset( $style['font_size'] ) ) {
			$attrs['typography']['fontSize'] = $this->px( $style['font_size'] );
			$css[]                           = 'font-size:' . $this->px( $style['font_size'] );
		}

		if ( isset( $style['font_weight'] ) && is_numeric( $style['font_weight'] ) ) {
			$weight                            = (string) max( 100, min( 900, (int) $style['font_weight'] ) );
			$attrs['typography']['fontWeight'] = $weight;
			$css[]                             = 'font-weight:' . $weight;
		}

		foreach ( array( 'padding', 'margin' ) as $kind ) {
			if ( is_array( $style[ $kind ] ?? null ) ) {
				foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
					$value                              = $this->px( $style[ $kind ][ $side ] ?? 0 );
					$attrs['spacing'][ $kind ][ $side ] = $value;
					$css[]                              = $kind . '-' . $side . ':' . $value;
				}
			}
		}

		return array(
			'attrs'   => $attrs,
			'classes' => $classes,
			'css'     => implode( ';', $css ),
		);
	}

	/**
	 * Atributo HTML `class="..."` (vacío si no hay clases).
	 *
	 * @param array<int, string> $classes Clases.
	 */
	private function class_attr( array $classes ): string {
		return ' class="' . esc_attr( implode( ' ', $classes ) ) . '"';
	}

	/**
	 * Atributo HTML `style="..."` (vacío si no hay CSS).
	 *
	 * @param string $css CSS.
	 */
	private function style_attr( string $css ): string {
		return '' === $css ? '' : ' style="' . esc_attr( $css ) . '"';
	}

	/**
	 * Alineación de texto → atributo y clase.
	 *
	 * @param array<string, mixed> $style Estilo neutro.
	 * @return string|null `left|center|right|justify` o null.
	 */
	private function text_align( array $style ): ?string {
		$align = $style['text_align'] ?? null;

		return is_string( $align ) && in_array( $align, array( 'left', 'center', 'right' ), true ) ? $align : null;
	}

	/**
	 * Grupo con diseño flex o constrained.
	 *
	 * @param array<string, mixed>             $layout   Diseño neutro.
	 * @param array<string, mixed>             $style    Estilo del nodo.
	 * @param array<int, array<string, mixed>> $children Bloques hijos.
	 * @param string                           $tag      Etiqueta HTML.
	 * @return array<string, mixed>
	 */
	private function group( array $layout, array $style, array $children, string $tag ): array {
		$row     = 'row' === ( $layout['direction'] ?? 'column' );
		$align   = is_string( $layout['align'] ?? null ) && in_array( $layout['align'], array( 'left', 'center', 'right' ), true ) ? $layout['align'] : null;
		$merged  = $style;
		$padding = $layout['padding'] ?? null;

		if ( is_array( $padding ) ) {
			$merged['padding'] = $padding;
		}

		if ( is_array( $layout['background'] ?? null ) && is_string( $layout['background']['color'] ?? null ) ) {
			$merged['background'] = $layout['background']['color'];
		}

		$parts = $this->style( $merged );
		$attrs = array();

		if ( 'div' !== $tag ) {
			$attrs['tagName'] = $tag;
		}

		if ( array() !== $parts['attrs'] ) {
			$attrs['style'] = $parts['attrs'];
		}

		if ( isset( $layout['gap'] ) ) {
			$attrs['style']['spacing']['blockGap'] = $this->px( $layout['gap'] );
		}

		if ( $row ) {
			$attrs['layout'] = array(
				'type'        => 'flex',
				'flexWrap'    => 'nowrap',
				'orientation' => 'horizontal',
			) + ( null === $align ? array() : array( 'justifyContent' => $align ) );
		} elseif ( null !== $align ) {
			$attrs['layout'] = array(
				'type'           => 'flex',
				'orientation'    => 'vertical',
				'justifyContent' => $align,
			);
		} else {
			$attrs['layout'] = array( 'type' => 'constrained' );
		}

		$classes = array_merge( array( 'wp-block-group' ), $parts['classes'] );

		return $this->block(
			'core/group',
			$attrs,
			'<' . $tag . $this->class_attr( $classes ) . $this->style_attr( $parts['css'] ) . '>',
			'</' . $tag . '>',
			$children
		);
	}

	/**
	 * `core/columns` con `columns` columnas; los hijos se reparten por turnos.
	 *
	 * @param array<string, mixed>             $layout   Diseño neutro.
	 * @param array<string, mixed>             $style    Estilo del nodo.
	 * @param array<int, array<string, mixed>> $children Bloques hijos.
	 * @return array<string, mixed>
	 */
	private function columns( array $layout, array $style, array $children ): array {
		$count  = max( 2, min( 12, (int) ( $layout['columns'] ?? 2 ) ) );
		$merged = $style;

		if ( is_array( $layout['padding'] ?? null ) ) {
			$merged['padding'] = $layout['padding'];
		}

		if ( is_array( $layout['background'] ?? null ) && is_string( $layout['background']['color'] ?? null ) ) {
			$merged['background'] = $layout['background']['color'];
		}

		$parts = $this->style( $merged );
		$attrs = array();

		if ( array() !== $parts['attrs'] ) {
			$attrs['style'] = $parts['attrs'];
		}

		if ( isset( $layout['gap'] ) ) {
			$gap                                   = $this->px( $layout['gap'] );
			$attrs['style']['spacing']['blockGap'] = array(
				'top'  => $gap,
				'left' => $gap,
			);
		}

		$buckets = array_fill( 0, $count, array() );

		foreach ( array_values( $children ) as $index => $child ) {
			$buckets[ $index % $count ][] = $child;
		}

		$cols = array();

		foreach ( $buckets as $bucket ) {
			$cols[] = $this->block( 'core/column', array(), '<div class="wp-block-column">', '</div>', $bucket );
		}

		$classes = array_merge( array( 'wp-block-columns' ), $parts['classes'] );

		return $this->block(
			'core/columns',
			$attrs,
			'<div' . $this->class_attr( $classes ) . $this->style_attr( $parts['css'] ) . '>',
			'</div>',
			$cols
		);
	}

	/**
	 * Título.
	 *
	 * @param array<string, mixed> $node  Nodo.
	 * @param array<string, mixed> $style Estilo.
	 * @param string               $text  Texto ya escapado.
	 * @return array<string, mixed>
	 */
	private function heading( array $node, array $style, string $text ): array {
		$level   = max( 1, min( 6, (int) ( $node['level'] ?? 2 ) ) );
		$parts   = $this->style( $style );
		$align   = $this->text_align( $style );
		$attrs   = array();
		$classes = array( 'wp-block-heading' );

		if ( 2 !== $level ) {
			$attrs['level'] = $level;
		}

		if ( null !== $align ) {
			$attrs['textAlign'] = $align;
			$classes[]          = 'has-text-align-' . $align;
		}

		if ( array() !== $parts['attrs'] ) {
			$attrs['style'] = $parts['attrs'];
		}

		$classes = array_merge( $classes, $parts['classes'] );

		return $this->block(
			'core/heading',
			$attrs,
			'<h' . $level . $this->class_attr( $classes ) . $this->style_attr( $parts['css'] ) . '>' . $text . '</h' . $level . '>'
		);
	}

	/**
	 * Párrafo.
	 *
	 * @param array<string, mixed> $style Estilo.
	 * @param string               $text  Texto ya escapado.
	 * @return array<string, mixed>
	 */
	private function paragraph( array $style, string $text ): array {
		$parts   = $this->style( $style );
		$align   = $this->text_align( $style );
		$attrs   = array();
		$classes = array();

		if ( null !== $align ) {
			$attrs['align'] = $align;
			$classes[]      = 'has-text-align-' . $align;
		}

		if ( array() !== $parts['attrs'] ) {
			$attrs['style'] = $parts['attrs'];
		}

		$classes = array_merge( $classes, $parts['classes'] );

		return $this->block(
			'core/paragraph',
			$attrs,
			'<p' . ( array() === $classes ? '' : $this->class_attr( $classes ) ) . $this->style_attr( $parts['css'] ) . '>' . $text . '</p>'
		);
	}

	/**
	 * Botón sin enlace dentro de `core/buttons`.
	 *
	 * @param array<string, mixed> $style Estilo.
	 * @param string               $text  Texto ya escapado.
	 * @return array<string, mixed>
	 */
	private function button( array $style, string $text ): array {
		$parts = $this->style( $style );
		$attrs = array();

		if ( array() !== $parts['attrs'] ) {
			$attrs['style'] = $parts['attrs'];
		}

		$classes = array_merge( array( 'wp-block-button__link' ), $parts['classes'], array( 'wp-element-button' ) );
		$button  = $this->block(
			'core/button',
			$attrs,
			'<div class="wp-block-button"><a' . $this->class_attr( $classes ) . $this->style_attr( $parts['css'] ) . '>' . $text . '</a></div>'
		);

		return $this->block( 'core/buttons', array(), '<div class="wp-block-buttons">', '</div>', array( $button ) );
	}

	/**
	 * Imagen de ejemplo: figura sin `src`.
	 *
	 * @param array<string, mixed> $node Nodo.
	 * @return array<string, mixed>
	 */
	private function image( array $node ): array {
		$attrs = array();
		$css   = array();

		if ( isset( $node['width'] ) ) {
			$attrs['width'] = $this->px( $node['width'] );
			$css[]          = 'width:' . $attrs['width'];
		}

		if ( isset( $node['height'] ) ) {
			$attrs['height'] = $this->px( $node['height'] );
			$css[]           = 'height:' . $attrs['height'];
		}

		return $this->block(
			'core/image',
			$attrs,
			'<figure class="wp-block-image"><img alt="' . esc_attr( 'Imagen de ejemplo' ) . '"' . $this->style_attr( implode( ';', $css ) ) . '/></figure>'
		);
	}
}
