<?php
/**
 * Formato neutro de diseño del clonado: contrato entre el analizador y los traductores a cada constructor.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

// Las excepciones son internas: `normalize()` las captura y las devuelve como `WP_Error`; nunca se imprimen.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, Squiz.Commenting.FunctionCommentThrowTag.Missing

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * Diseño sin constructor, pequeño y serializable a JSON (S4, S7).
 *
 * Es el contrato que leen los traductores a Elementor 4, Divi 5 y Gutenberg. No contiene NADA del sitio de
 * origen salvo `source.url` (host + ruta, sin esquema, consulta ni fragmento): los textos son relleno, las imágenes
 * son marcadores y no hay enlaces. Todas las medidas son enteros en px y todos los colores `#rrggbb` en minúsculas.
 * `normalize()` valida de forma estricta (claves, tipos, rangos y topes desconocidos se rechazan) y devuelve la
 * forma canónica; es idempotente.
 *
 * Ejemplo:
 *
 *     {
 *       "version": 1,
 *       "source": { "url": "example.com/landing", "title_placeholder": "Página de ejemplo" },
 *       "tokens": {
 *         "colors": [ { "role": "primary", "value": "#1a73e8" }, { "role": "text", "value": "#222222" } ],
 *         "fonts":  [ { "role": "heading", "family": "Poppins", "weight": 700 }, { "role": "body", "family": "Inter" } ]
 *       },
 *       "sections": [ {
 *         "role": "hero",
 *         "layout": { "direction": "column", "columns": 1, "gap": 16, "align": "center",
 *                     "padding": { "top": 80, "right": 24, "bottom": 80, "left": 24 },
 *                     "background": { "color": "#1a73e8" } },
 *         "children": [
 *           { "type": "heading", "level": 1, "text": "Lorem ipsum dolor", "style": { "color": "#ffffff", "font_size": 48 } },
 *           { "type": "text", "text": "Lorem ipsum dolor sit amet." },
 *           { "type": "button", "text": "Lorem ipsum", "style": { "background": "#ff6b35", "radius": 6 } },
 *           { "type": "image", "alt": "Imagen de ejemplo", "placeholder": true, "width": 320, "height": 200 },
 *           { "type": "container", "layout": { "direction": "row", "columns": 3, "gap": 24 }, "children": [ { "type": "divider" } ] },
 *           { "type": "spacer", "height": 24 }
 *         ]
 *       } ]
 *     }
 *
 * Reglas:
 * - `layout`: `direction` row|column (por defecto column), `columns` 1..12 (por defecto 1), opcionales `gap`
 *   (px), `padding` ({top,right,bottom,left}, las cuatro), `align` left|center|right (alineación del contenido) y
 *   `background` ({color} o {image_placeholder: true}).
 * - `style` (en cualquier nodo salvo `spacer`; todas las claves opcionales): `color`, `background` (hex),
 *   `font_size` (px), `font_weight` (100..900 de a 100), `text_align` left|center|right|justify, `padding`,
 *   `margin` ({top,right,bottom,left}) y `radius` (px).
 * - Nodos: `heading{level 1..6,text}`, `text{text}`, `button{text}`, `image{alt,placeholder:true,width?,height?}`,
 *   `container{layout,children}`, `divider`, `spacer{height}`.
 * - Roles de sección: header, hero, features, content, cta, testimonials, footer, generic. Roles de color:
 *   primary, secondary, accent, text, background, surface, muted. Roles de fuente: heading, body.
 * - `background` lleva `color` o `image_placeholder`, nunca los dos. Los textos (`text`, `alt`, `title_placeholder`) no admiten
 *   caracteres de control (C0/C1, saltos y tabuladores incluidos) ni marcas de dirección bidi. `family` es un nombre de
 *   fuente: letras, espacios y guiones, hasta 4 palabras y 40 caracteres. `source.url` admite hosts con guion bajo e IPv6 entre corchetes.
 * - Topes: profundidad 6 (una sección tiene hijos de profundidad 1), 40 secciones, 400 nodos, textos de 500 caracteres.
 *
 * Un diseño inválido devuelve `nexo_mcp_clone_design_invalid`: mensaje «ruta: motivo» y `data.path`.
 */
final class NeutralDesign {

	public const VERSION      = 1;
	public const MAX_DEPTH    = 6;
	public const MAX_SECTIONS = 40;
	public const MAX_NODES    = 400;
	public const MAX_TEXT     = 500;
	public const MAX_COLORS   = 12;
	public const MAX_FONTS    = 6;

	public const SECTION_ROLES = array( 'header', 'hero', 'features', 'content', 'cta', 'testimonials', 'footer', 'generic' );
	public const COLOR_ROLES   = array( 'primary', 'secondary', 'accent', 'text', 'background', 'surface', 'muted' );
	public const FONT_ROLES    = array( 'heading', 'body' );
	public const NODE_TYPES    = array( 'heading', 'text', 'button', 'image', 'container', 'divider', 'spacer' );

	private const ALIGN      = array( 'left', 'center', 'right' );
	private const TEXT_ALIGN = array( 'left', 'center', 'right', 'justify' );
	private const SIDES      = array( 'top', 'right', 'bottom', 'left' );

	/**
	 * Nodos contados mientras se valida.
	 *
	 * @var int
	 */
	private int $nodes = 0;

	/**
	 * Valida y normaliza un diseño.
	 *
	 * @param mixed $design Diseño decodificado de JSON.
	 * @return array<string, mixed>|WP_Error Forma canónica o `nexo_mcp_clone_design_invalid`.
	 */
	public static function normalize( $design ) {
		try {
			return ( new self() )->design( $design );
		} catch ( NeutralDesignException $e ) {
			return new WP_Error(
				'nexo_mcp_clone_design_invalid',
				$e->path . ': ' . $e->getMessage(),
				array( 'path' => $e->path )
			);
		}
	}

	/**
	 * Valida el diseño completo.
	 *
	 * @param mixed $in Diseño.
	 * @return array<string, mixed>
	 */
	private function design( $in ): array {
		$in = $this->object( $in, '', array( 'version', 'source', 'tokens', 'sections' ), array( 'version', 'source', 'sections' ) );

		if ( self::VERSION !== $in['version'] ) {
			throw new NeutralDesignException( 'version', 'debe ser 1.' );
		}

		$out = array(
			'version' => self::VERSION,
			'source'  => $this->source( $in['source'] ),
			'tokens'  => $this->tokens(
				$in['tokens'] ?? array(
					'colors' => array(),
					'fonts'  => array(),
				)
			),
		);

		$sections = $this->list( $in['sections'], 'sections', 1, self::MAX_SECTIONS );

		$out['sections'] = array();
		foreach ( $sections as $i => $section ) {
			$out['sections'][] = $this->section( $section, 'sections.' . $i );
		}

		return $out;
	}

	/**
	 * Valida el origen.
	 *
	 * @param mixed $in Origen.
	 * @return array{url: string, title_placeholder: string}
	 */
	private function source( $in ): array {
		$in  = $this->object( $in, 'source', array( 'url', 'title_placeholder' ), array( 'url', 'title_placeholder' ) );
		$url = $this->string( $in['url'], 'source.url', 1, 300 );

		// Sólo host + ruta: sin esquema, usuario, consulta ni fragmento.
		if ( ! preg_match( '#^(\[[0-9a-f:.]+\]|[a-z0-9._\-]+)(:[0-9]{1,5})?(/[^\s?\#@:]*)?\z#i', $url ) ) {
			throw new NeutralDesignException( 'source.url', 'debe ser host y ruta, sin esquema, consulta ni fragmento.' );
		}

		return array(
			'url'               => $url,
			'title_placeholder' => $this->string( $in['title_placeholder'], 'source.title_placeholder', 1, 120 ),
		);
	}

	/**
	 * Valida los tokens de color y fuente.
	 *
	 * @param mixed $in Tokens.
	 * @return array{colors: list<array<string, mixed>>, fonts: list<array<string, mixed>>}
	 */
	private function tokens( $in ): array {
		$in     = $this->object( $in, 'tokens', array( 'colors', 'fonts' ), array() );
		$colors = array();
		$fonts  = array();

		foreach ( $this->list( $in['colors'] ?? array(), 'tokens.colors', 0, self::MAX_COLORS ) as $i => $color ) {
			$path     = 'tokens.colors.' . $i;
			$color    = $this->object( $color, $path, array( 'role', 'value' ), array( 'role', 'value' ) );
			$colors[] = array(
				'role'  => $this->enum( $color['role'], $path . '.role', self::COLOR_ROLES ),
				'value' => $this->hex( $color['value'], $path . '.value' ),
			);
		}

		foreach ( $this->list( $in['fonts'] ?? array(), 'tokens.fonts', 0, self::MAX_FONTS ) as $i => $font ) {
			$path  = 'tokens.fonts.' . $i;
			$font  = $this->object( $font, $path, array( 'role', 'family', 'weight' ), array( 'role', 'family' ) );
			$entry = array(
				'role'   => $this->enum( $font['role'], $path . '.role', self::FONT_ROLES ),
				'family' => $this->family( $font['family'], $path . '.family' ),
			);
			if ( array_key_exists( 'weight', $font ) ) {
				$entry['weight'] = $this->weight( $font['weight'], $path . '.weight' );
			}
			$fonts[] = $entry;
		}

		return array(
			'colors' => $colors,
			'fonts'  => $fonts,
		);
	}

	/**
	 * Valida o arma una sección.
	 *
	 * @param mixed  $in   Sección.
	 * @param string $path Ruta.
	 * @return array<string, mixed>
	 */
	private function section( $in, string $path ): array {
		$in = $this->object( $in, $path, array( 'role', 'layout', 'children' ), array( 'role', 'children' ) );

		$out = array(
			'role'   => $this->enum( $in['role'], $path . '.role', self::SECTION_ROLES ),
			'layout' => $this->layout( $in['layout'] ?? array(), $path . '.layout' ),
		);

		$out['children'] = $this->nodes( $in['children'], $path . '.children', 1 );

		return $out;
	}

	/**
	 * Valida una lista de nodos.
	 *
	 * @param mixed  $in    Lista de nodos.
	 * @param string $path  Ruta.
	 * @param int    $depth Profundidad de estos nodos (los de una sección valen 1).
	 * @return list<array<string, mixed>>
	 */
	private function nodes( $in, string $path, int $depth ): array {
		if ( $depth > self::MAX_DEPTH ) {
			throw new NeutralDesignException( $path, 'supera la profundidad máxima de ' . self::MAX_DEPTH . '.' );
		}

		$out = array();
		foreach ( $this->list( $in, $path, 0, self::MAX_NODES ) as $i => $node ) {
			$out[] = $this->node( $node, $path . '.' . $i, $depth );
		}

		return $out;
	}

	/**
	 * Valida un nodo.
	 *
	 * @param mixed  $in    Nodo.
	 * @param string $path  Ruta.
	 * @param int    $depth Profundidad.
	 * @return array<string, mixed>
	 */
	private function node( $in, string $path, int $depth ): array {
		if ( ++$this->nodes > self::MAX_NODES ) {
			throw new NeutralDesignException( 'sections', 'supera el máximo de ' . self::MAX_NODES . ' nodos.' );
		}

		if ( ! is_array( $in ) || ! isset( $in['type'] ) ) {
			throw new NeutralDesignException( $path . '.type', 'es obligatorio.' );
		}

		$type  = $this->enum( $in['type'], $path . '.type', self::NODE_TYPES );
		$spec  = array(
			'heading'   => array( array( 'level', 'text' ), array( 'level', 'text' ) ),
			'text'      => array( array( 'text' ), array( 'text' ) ),
			'button'    => array( array( 'text' ), array( 'text' ) ),
			'image'     => array( array( 'alt', 'placeholder', 'width', 'height' ), array( 'alt', 'placeholder' ) ),
			'container' => array( array( 'layout', 'children' ), array( 'children' ) ),
			'divider'   => array( array(), array() ),
			'spacer'    => array( array( 'height' ), array( 'height' ) ),
		)[ $type ];
		$style = 'spacer' === $type ? array() : array( 'style' );
		$in    = $this->object( $in, $path, array_merge( array( 'type' ), $spec[0], $style ), array_merge( array( 'type' ), $spec[1] ) );
		$out   = array( 'type' => $type );

		switch ( $type ) {
			case 'heading':
				$out['level'] = $this->int( $in['level'], $path . '.level', 1, 6 );
				$out['text']  = $this->string( $in['text'], $path . '.text', 1, self::MAX_TEXT );
				break;
			case 'text':
			case 'button':
				$out['text'] = $this->string( $in['text'], $path . '.text', 1, self::MAX_TEXT );
				break;
			case 'image':
				$out['alt'] = $this->string( $in['alt'], $path . '.alt', 0, 120 );
				if ( true !== $in['placeholder'] ) {
					throw new NeutralDesignException( $path . '.placeholder', 'debe ser true: las imágenes son marcadores.' );
				}
				$out['placeholder'] = true;
				foreach ( array( 'width', 'height' ) as $dim ) {
					if ( array_key_exists( $dim, $in ) ) {
						$out[ $dim ] = $this->int( $in[ $dim ], $path . '.' . $dim, 1, 5000 );
					}
				}
				break;
			case 'container':
				$out['layout']   = $this->layout( $in['layout'] ?? array(), $path . '.layout' );
				$out['children'] = $this->nodes( $in['children'], $path . '.children', $depth + 1 );
				break;
			case 'spacer':
				$out['height'] = $this->int( $in['height'], $path . '.height', 0, 1000 );
				break;
		}

		if ( array_key_exists( 'style', $in ) ) {
			$out['style'] = $this->style( $in['style'], $path . '.style' );
		}

		return $out;
	}

	/**
	 * Valida o calcula el layout.
	 *
	 * @param mixed  $in   Layout.
	 * @param string $path Ruta.
	 * @return array<string, mixed>
	 */
	private function layout( $in, string $path ): array {
		$in  = $this->object( $in, $path, array( 'direction', 'columns', 'gap', 'padding', 'align', 'background' ), array() );
		$out = array(
			'direction' => array_key_exists( 'direction', $in ) ? $this->enum( $in['direction'], $path . '.direction', array( 'row', 'column' ) ) : 'column',
			'columns'   => array_key_exists( 'columns', $in ) ? $this->int( $in['columns'], $path . '.columns', 1, 12 ) : 1,
		);

		if ( array_key_exists( 'gap', $in ) ) {
			$out['gap'] = $this->int( $in['gap'], $path . '.gap', 0, 500 );
		}
		if ( array_key_exists( 'padding', $in ) ) {
			$out['padding'] = $this->box( $in['padding'], $path . '.padding' );
		}
		if ( array_key_exists( 'align', $in ) ) {
			$out['align'] = $this->enum( $in['align'], $path . '.align', self::ALIGN );
		}
		if ( array_key_exists( 'background', $in ) ) {
			$bg = $this->object( $in['background'], $path . '.background', array( 'color', 'image_placeholder' ), array() );
			if ( array_key_exists( 'color', $bg ) && array_key_exists( 'image_placeholder', $bg ) ) {
				throw new NeutralDesignException( $path . '.background', 'pide color (#hex) o image_placeholder: true, no los dos.' );
			}
			if ( array_key_exists( 'color', $bg ) ) {
				$out['background'] = array( 'color' => $this->hex( $bg['color'], $path . '.background.color' ) );
			} elseif ( true === ( $bg['image_placeholder'] ?? null ) ) {
				$out['background'] = array( 'image_placeholder' => true );
			} else {
				throw new NeutralDesignException( $path . '.background', 'pide color (#hex) o image_placeholder: true.' );
			}
		}

		return $out;
	}

	/**
	 * Valida un estilo.
	 *
	 * @param mixed  $in   Estilo.
	 * @param string $path Ruta.
	 * @return array<string, mixed>
	 */
	private function style( $in, string $path ): array {
		$in  = $this->object( $in, $path, array( 'color', 'background', 'font_size', 'font_weight', 'text_align', 'padding', 'margin', 'radius' ), array() );
		$out = array();

		if ( array_key_exists( 'color', $in ) ) {
			$out['color'] = $this->hex( $in['color'], $path . '.color' );
		}
		if ( array_key_exists( 'font_size', $in ) ) {
			$out['font_size'] = $this->int( $in['font_size'], $path . '.font_size', 1, 400 );
		}
		if ( array_key_exists( 'font_weight', $in ) ) {
			$out['font_weight'] = $this->weight( $in['font_weight'], $path . '.font_weight' );
		}
		if ( array_key_exists( 'text_align', $in ) ) {
			$out['text_align'] = $this->enum( $in['text_align'], $path . '.text_align', self::TEXT_ALIGN );
		}
		if ( array_key_exists( 'background', $in ) ) {
			$out['background'] = $this->hex( $in['background'], $path . '.background' );
		}
		foreach ( array( 'padding', 'margin' ) as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$out[ $key ] = $this->box( $in[ $key ], $path . '.' . $key );
			}
		}
		if ( array_key_exists( 'radius', $in ) ) {
			$out['radius'] = $this->int( $in['radius'], $path . '.radius', 0, 999 );
		}

		return $out;
	}

	/**
	 * Valida una caja de cuatro lados.
	 *
	 * @param mixed  $in   Caja.
	 * @param string $path Ruta.
	 * @return array{top: int, right: int, bottom: int, left: int}
	 */
	private function box( $in, string $path ): array {
		$in  = $this->object( $in, $path, self::SIDES, self::SIDES );
		$out = array();
		foreach ( self::SIDES as $side ) {
			$out[ $side ] = $this->int( $in[ $side ], $path . '.' . $side, 0, 2000 );
		}

		return $out;
	}

	/**
	 * Objeto con claves conocidas.
	 *
	 * @param mixed              $in       Valor.
	 * @param string             $path     Ruta.
	 * @param array<int, string> $allowed  Claves admitidas.
	 * @param array<int, string> $required Claves obligatorias.
	 * @return array<string, mixed>
	 */
	private function object( $in, string $path, array $allowed, array $required ): array {
		if ( ! is_array( $in ) || ( array() !== $in && array_is_list( $in ) ) ) {
			throw new NeutralDesignException( '' === $path ? 'design' : $path, 'debe ser un objeto.' );
		}

		foreach ( array_keys( $in ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				throw new NeutralDesignException( ( '' === $path ? '' : $path . '.' ) . $key, 'clave no admitida.' );
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $in ) ) {
				throw new NeutralDesignException( ( '' === $path ? '' : $path . '.' ) . $key, 'es obligatorio.' );
			}
		}

		return $in;
	}

	/**
	 * Valida una lista.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 * @param int    $min  Mínimo de elementos.
	 * @param int    $max  Máximo de elementos.
	 * @return list<mixed>
	 */
	private function list( $in, string $path, int $min, int $max ): array {
		if ( ! is_array( $in ) || ! array_is_list( $in ) ) {
			throw new NeutralDesignException( $path, 'debe ser una lista.' );
		}
		if ( count( $in ) < $min ) {
			throw new NeutralDesignException( $path, 'no puede estar vacío.' );
		}
		if ( count( $in ) > $max ) {
			throw new NeutralDesignException( $path, 'supera el máximo de ' . $max . ' elementos.' );
		}

		return $in;
	}

	/**
	 * Valida un texto.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 * @param int    $min  Longitud mínima.
	 * @param int    $max  Longitud máxima.
	 */
	private function string( $in, string $path, int $min, int $max ): string {
		if ( ! is_string( $in ) ) {
			throw new NeutralDesignException( $path, 'debe ser texto.' );
		}
		// Sin controles C0/C1 (ni saltos ni tabuladores) ni marcas de dirección bidi.
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $in ) || ! preg_match( '//u', $in ) || 1 === preg_match( '/[\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $in ) ) {
			throw new NeutralDesignException( $path, 'tiene caracteres no válidos.' );
		}

		$length = mb_strlen( $in );
		if ( $length < $min || $length > $max ) {
			throw new NeutralDesignException( $path, 'debe tener entre ' . $min . ' y ' . $max . ' caracteres.' );
		}

		return $in;
	}

	/**
	 * Valida un entero.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 * @param int    $min  Mínimo.
	 * @param int    $max  Máximo.
	 */
	private function int( $in, string $path, int $min, int $max ): int {
		if ( ! is_int( $in ) || $in < $min || $in > $max ) {
			throw new NeutralDesignException( $path, 'debe ser un entero entre ' . $min . ' y ' . $max . '.' );
		}

		return $in;
	}

	/**
	 * Valida un valor de una lista cerrada.
	 *
	 * @param mixed              $in      Valor.
	 * @param string             $path    Ruta.
	 * @param array<int, string> $allowed Valores.
	 */
	private function enum( $in, string $path, array $allowed ): string {
		if ( ! is_string( $in ) || ! in_array( $in, $allowed, true ) ) {
			throw new NeutralDesignException( $path, 'debe ser uno de: ' . implode( ', ', $allowed ) . '.' );
		}

		return $in;
	}

	/**
	 * Color `#rgb` o `#rrggbb` a `#rrggbb` en minúsculas.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 */
	private function hex( $in, string $path ): string {
		if ( ! is_string( $in ) || ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})\z/i', $in ) ) {
			throw new NeutralDesignException( $path, 'debe ser un color hex (#rgb o #rrggbb).' );
		}

		$hex = strtolower( substr( $in, 1 ) );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return '#' . $hex;
	}

	/**
	 * Valida un peso de fuente.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 */
	private function weight( $in, string $path ): int {
		$weight = $this->int( $in, $path, 100, 900 );
		if ( 0 !== $weight % 100 ) {
			throw new NeutralDesignException( $path, 'debe ser 100, 200… 900.' );
		}

		return $weight;
	}

	/**
	 * Valida una familia de fuente.
	 *
	 * @param mixed  $in   Valor.
	 * @param string $path Ruta.
	 */
	private function family( $in, string $path ): string {
		$family = $this->string( $in, $path, 1, 40 );
		if ( ! preg_match( '/^\p{L}[\p{L} \-]*\z/u', $family ) || count( explode( ' ', $family ) ) > 4 || str_contains( $family, '  ' ) || str_ends_with( $family, ' ' ) ) {
			throw new NeutralDesignException( $path, 'debe ser un nombre de fuente: sólo letras, espacios y guiones, hasta 4 palabras y 40 caracteres.' );
		}

		return $family;
	}
}
