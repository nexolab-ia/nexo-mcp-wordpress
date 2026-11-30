<?php
/**
 * Lector de CSS mínimo y seguro para el clonado de diseño.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

/**
 * Lee hojas de estilos y resuelve el estilo de un elemento sin ejecutar ni pedir nada.
 *
 * Es deliberadamente pequeño: no es un motor de CSS. Alcance y límites:
 * - Selectores simples: `tag`, `.clase`, `#id` y compuestos sin espacios (`tag.clase`, `.a.b`, `tag#id`), y listas
 *   separadas por coma. Se ignoran los descendientes (`a b`), hijos (`>`), hermanos (`+`, `~`), atributos (`[x]`),
 *   pseudo-clases y pseudo-elementos (`:hover`, `::before`), `*` y todo lo que no encaje.
 * - Sólo se lee el CSS base: cualquier `@media`, `@supports`, `@font-face`, `@keyframes` o similar se salta entero y
 *   `@import` no se sigue. `!important` se descarta sin cambiar el orden (gana por especificidad y orden en la hoja).
 * - Cascada: especificidad (id 100, clase 10, etiqueta 1) y orden; el atributo `style` gana a todo. Sin herencia.
 * - Variables: `--x` declaradas en `:root`/`html`, y `var(--x[, respaldo])` (sin anidar más de dos niveles).
 * - Propiedades leídas: color, background(-color/-image), font-family/size/weight, text-align, padding/margin
 *   (y sus lados), border-radius, display, flex-direction, grid-template-columns, gap, width, height.
 * - Unidades: px, rem/em (×16) y pt; porcentajes, vw, calc(), etc. se descartan. Colores: hex, rgb[a], hsl[a] y
 *   nombres básicos; la transparencia total se ignora.
 * - Topes: 512 KB por hoja, 2500 reglas en total; una variable de más de 256 bytes se ignora, un valor admite hasta 32
 *   `var()` y no puede pasar de 512 bytes ya expandido (si no, se descarta la declaración); la familia de fuente sólo
 *   admite forma de nombre de fuente (ver `font_name()`).
 *
 * @internal
 */
final class CssReader {

	public const MAX_BYTES = 524288;
	public const MAX_RULES = 2500;

	private const MAX_VAR_BYTES   = 256;
	private const MAX_VALUE_BYTES = 512;
	private const MAX_VAR_USES    = 32;
	private const MAX_MEMO        = 5000;

	private const PROPS = array(
		'color',
		'background',
		'background-color',
		'background-image',
		'font-family',
		'font-size',
		'font-weight',
		'text-align',
		'padding',
		'padding-top',
		'padding-right',
		'padding-bottom',
		'padding-left',
		'margin',
		'margin-top',
		'margin-right',
		'margin-bottom',
		'margin-left',
		'border-radius',
		'display',
		'flex-direction',
		'grid-template-columns',
		'gap',
		'column-gap',
		'grid-gap',
		'width',
		'height',
	);

	private const GENERIC_FAMILIES = array(
		'serif',
		'sans-serif',
		'monospace',
		'cursive',
		'fantasy',
		'system-ui',
		'ui-serif',
		'ui-sans-serif',
		'ui-monospace',
		'ui-rounded',
		'-apple-system',
		'blinkmacsystemfont',
		'inherit',
		'initial',
		'unset',
		'revert',
	);

	private const NAMED = array(
		'black'   => '#000000',
		'white'   => '#ffffff',
		'red'     => '#ff0000',
		'green'   => '#008000',
		'blue'    => '#0000ff',
		'yellow'  => '#ffff00',
		'orange'  => '#ffa500',
		'purple'  => '#800080',
		'pink'    => '#ffc0cb',
		'brown'   => '#a52a2a',
		'gray'    => '#808080',
		'grey'    => '#808080',
		'silver'  => '#c0c0c0',
		'navy'    => '#000080',
		'teal'    => '#008080',
		'maroon'  => '#800000',
		'lime'    => '#00ff00',
		'olive'   => '#808000',
		'aqua'    => '#00ffff',
		'cyan'    => '#00ffff',
		'fuchsia' => '#ff00ff',
		'magenta' => '#ff00ff',
	);

	/**
	 * Reglas en orden de aparición.
	 *
	 * @var list<array{tag: ?string, classes: list<string>, id: ?string, spec: int, decls: list<array{0: string, 1: string}>}>
	 */
	private array $rules = array();

	/**
	 * Índices de reglas por su clave más específica: `#id`, `.clase` o `tag`.
	 *
	 * @var array<string, list<int>>
	 */
	private array $buckets = array();

	/**
	 * Variables `--x`.
	 *
	 * @var array<string, string>
	 */
	private array $vars = array();

	/**
	 * Si se recortó alguna hoja o la cantidad de reglas.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Si se cortó por el plazo.
	 *
	 * @var bool
	 */
	private bool $expired = false;

	/**
	 * Estilos ya resueltos por firma de elemento.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $memo = array();

	/**
	 * Cantidad de reglas leídas.
	 */
	public function rule_count(): int {
		return count( $this->rules );
	}

	/**
	 * Si se recortó alguna hoja o la cantidad de reglas.
	 */
	public function truncated(): bool {
		return $this->truncated;
	}

	/**
	 * Lee una hoja de estilos y la suma a las anteriores (las posteriores ganan a igual especificidad).
	 *
	 * Una sola pasada: la posición del próximo `{` y del próximo `;` se guarda y sólo se vuelve a buscar cuando
	 * quedó atrás (si ya no hay más, no se vuelve a buscar). Se detiene al llegar a `MAX_RULES` y, si se pasa
	 * `$expired`, apenas ese plazo se agota (se consulta cada 64 bloques); en ambos casos `truncated()` queda en true.
	 *
	 * @param string                  $css     CSS.
	 * @param (callable(): bool)|null $expired Devuelve true cuando se acabó el tiempo.
	 */
	public function add( string $css, ?callable $expired = null ): void {
		$this->memo = array();

		if ( strlen( $css ) > self::MAX_BYTES ) {
			$css             = substr( $css, 0, self::MAX_BYTES );
			$this->truncated = true;
		}

		$css  = (string) preg_replace( '#/\*.*?(\*/|$)#s', '', $css );
		$len  = strlen( $css );
		$pos  = 0;
		$open = -1;
		$semi = -1;
		$step = 0;

		while ( $pos < $len ) {
			if ( count( $this->rules ) >= self::MAX_RULES ) {
				$this->truncated = true;
				return;
			}
			if ( 0 === $step % 64 && null !== $expired && $expired() ) {
				$this->truncated = true;
				$this->expired   = true;
				return;
			}
			++$step;

			if ( $open < $pos ) {
				$found = strpos( $css, '{', $pos );
				$open  = false === $found ? PHP_INT_MAX : $found;
			}
			if ( $semi < $pos ) {
				$found = strpos( $css, ';', $pos );
				$semi  = false === $found ? PHP_INT_MAX : $found;
			}

			if ( PHP_INT_MAX === $open ) {
				break;
			}

			// Regla `@x ...;` sin bloque (@import, @charset): se salta.
			if ( $semi < $open ) {
				$pos = $semi + 1;
				continue;
			}

			$prelude = trim( substr( $css, $pos, $open - $pos ) );
			$close   = $this->block_end( $css, $open );
			$body    = substr( $css, $open + 1, $close - $open - 1 );
			$pos     = $close + 1;

			// Cualquier at-rule (@media, @font-face…) se salta con su bloque.
			if ( '' === $prelude || '@' === $prelude[0] ) {
				continue;
			}

			$this->add_rule( $prelude, $body );
		}
	}

	/**
	 * Si la lectura se cortó por el plazo.
	 */
	public function expired(): bool {
		return $this->expired;
	}

	/**
	 * Estilo resuelto de un elemento.
	 *
	 * @param string             $tag     Etiqueta en minúsculas.
	 * @param array<int, string> $classes Clases.
	 * @param string|null        $id      Id.
	 * @param string             $inline  Atributo `style`.
	 * @return array<string, mixed> Claves presentes sólo si el estilo las declara y se pudieron resolver:
	 *     color, background (hex), bg_image (true), font_family, font_size, font_weight, text_align (left|center|right|justify),
	 *     padding, margin ({top,right,bottom,left}), radius, display, direction, columns, gap, width, height (enteros en px).
	 */
	public function computed( string $tag, array $classes, ?string $id, string $inline = '' ): array {
		$signature = $tag . '|' . implode( ' ', $classes ) . '|' . (string) $id . '|' . $inline;

		if ( isset( $this->memo[ $signature ] ) ) {
			return $this->memo[ $signature ];
		}

		$raw = array();

		foreach ( $this->matching( $tag, $classes, $id ) as $index ) {
			foreach ( $this->rules[ $index ]['decls'] as $decl ) {
				$this->apply( $raw, $decl[0], $decl[1] );
			}
		}

		if ( '' !== trim( $inline ) ) {
			foreach ( $this->declarations( $inline ) as $decl ) {
				$this->apply( $raw, $decl[0], $decl[1] );
			}
		}

		$typed = $this->typed( $raw );

		if ( count( $this->memo ) < self::MAX_MEMO && strlen( $signature ) <= 512 ) {
			$this->memo[ $signature ] = $typed;
		}

		return $typed;
	}

	/**
	 * Convierte un color CSS a `#rrggbb`.
	 *
	 * @param string $value Valor.
	 */
	public static function to_hex( string $value ): ?string {
		$value = strtolower( trim( $value ) );

		if ( preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m ) ) {
			$hex = $m[1];
			if ( strlen( $hex ) <= 4 ) {
				$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] . ( isset( $hex[3] ) ? $hex[3] . $hex[3] : '' );
			}
			if ( 8 === strlen( $hex ) && '00' === substr( $hex, 6 ) ) {
				return null;
			}

			return '#' . substr( $hex, 0, 6 );
		}

		if ( preg_match( '/^rgba?\(\s*([\d.]+%?)\s*[,\s]\s*([\d.]+%?)\s*[,\s]\s*([\d.]+%?)\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)$/', $value, $m ) ) {
			if ( isset( $m[4] ) && 0.0 === (float) $m[4] ) {
				return null;
			}
			$out = '#';
			for ( $i = 1; $i <= 3; $i++ ) {
				$n    = str_ends_with( $m[ $i ], '%' ) ? (float) $m[ $i ] * 2.55 : (float) $m[ $i ];
				$out .= sprintf( '%02x', max( 0, min( 255, (int) round( $n ) ) ) );
			}

			return $out;
		}

		if ( preg_match( '/^hsla?\(\s*([\d.]+)(?:deg)?\s*[,\s]\s*([\d.]+)%\s*[,\s]\s*([\d.]+)%\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)$/', $value, $m ) ) {
			if ( isset( $m[4] ) && 0.0 === (float) $m[4] ) {
				return null;
			}

			return self::hsl_to_hex( (float) $m[1], (float) $m[2] / 100, (float) $m[3] / 100 );
		}

		return self::NAMED[ $value ] ?? null;
	}

	/**
	 * Primer color reconocible dentro de un valor (útil para `background` y degradados).
	 *
	 * @param string $value Valor.
	 */
	public static function first_color( string $value ): ?string {
		$value = (string) preg_replace( '/url\([^)]*\)/i', ' ', $value );

		if ( ! preg_match_all( '/#[0-9a-f]{3,8}\b|(?:rgba?|hsla?)\([^)]*\)|[a-z]+/i', $value, $m ) ) {
			return null;
		}

		foreach ( $m[0] as $token ) {
			$hex = self::to_hex( $token );
			if ( null !== $hex ) {
				return $hex;
			}
		}

		return null;
	}

	/**
	 * Longitud a px entero (px, rem, em, pt; `0` sin unidad).
	 *
	 * @param string $value Valor.
	 */
	public static function to_px( string $value ): ?int {
		if ( ! preg_match( '/^(-?\d*\.?\d+)(px|rem|em|pt)?$/i', trim( $value ), $m ) ) {
			return null;
		}

		$n    = (float) $m[1];
		$unit = strtolower( $m[2] ?? '' );

		if ( '' === $unit && 0.0 !== $n ) {
			return null;
		}

		$factor = array(
			'rem' => 16.0,
			'em'  => 16.0,
			'pt'  => 4 / 3,
		)[ $unit ] ?? 1.0;

		return (int) round( $n * $factor );
	}

	/**
	 * Familia de fuente con forma de nombre de fuente, o una genérica.
	 *
	 * Sólo letras (unicode), espacios y guiones, hasta 4 palabras y 40 caracteres. Un candidato con dígitos, puntos,
	 * guiones bajos, `@`, `:` u otra cosa se descarta entero (no se «limpia»): así un texto del sitio de origen metido en
	 * `font-family` no llega al diseño. Si no queda ninguno se usa la palabra genérica declarada (`monospace`, `serif`;
	 * `cursive`/`fantasy` cuentan como `serif`) o `sans-serif`.
	 *
	 * @param string $value Valor.
	 */
	public static function font_name( string $value ): string {
		$generic = 'sans-serif';

		foreach ( explode( ',', $value ) as $candidate ) {
			$name = trim( $candidate, " \t\n\r\"'" );
			$key  = strtolower( $name );

			if ( in_array( $key, array( 'monospace', 'ui-monospace' ), true ) ) {
				$generic = 'monospace';
			} elseif ( in_array( $key, array( 'serif', 'ui-serif', 'cursive', 'fantasy' ), true ) && 'monospace' !== $generic ) {
				$generic = 'serif';
			}

			if ( '' === $name || in_array( $key, self::GENERIC_FAMILIES, true ) ) {
				continue;
			}
			if ( strlen( $name ) <= 80 && mb_strlen( $name ) <= 40 && 1 === preg_match( '/^\p{L}[\p{L} \-]*\z/u', $name ) && count( explode( ' ', $name ) ) <= 4 && ! str_contains( $name, '  ' ) ) {
				return $name;
			}
		}

		return $generic;
	}

	/**
	 * Posición de la llave que cierra el bloque abierto en `$open`.
	 *
	 * @param string $css  CSS.
	 * @param int    $open Posición de `{`.
	 */
	private function block_end( string $css, int $open ): int {
		$depth = 0;
		$len   = strlen( $css );

		for ( $i = $open; $i < $len; $i++ ) {
			if ( '{' === $css[ $i ] ) {
				++$depth;
			} elseif ( '}' === $css[ $i ] && 0 === --$depth ) {
				return $i;
			}
		}

		return $len;
	}

	/**
	 * Agrega las reglas de un bloque.
	 *
	 * @param string $selectors Lista de selectores.
	 * @param string $body      Declaraciones.
	 */
	private function add_rule( string $selectors, string $body ): void {
		$decls = $this->declarations( $body );

		foreach ( explode( ',', $selectors ) as $selector ) {
			$selector = trim( $selector );

			if ( ':root' === $selector || 'html' === $selector ) {
				foreach ( $this->raw_declarations( $body ) as $decl ) {
					if ( str_starts_with( $decl[0], '--' ) && strlen( $decl[1] ) <= self::MAX_VAR_BYTES ) {
						$this->vars[ $decl[0] ] = $decl[1];
					}
				}
			}

			$parsed = $this->selector( $selector );

			if ( null === $parsed || array() === $decls ) {
				continue;
			}
			if ( count( $this->rules ) >= self::MAX_RULES ) {
				$this->truncated = true;
				return;
			}

			$parsed['decls']         = $decls;
			$this->rules[]           = $parsed;
			$key                     = null !== $parsed['id'] ? '#' . $parsed['id'] : ( array() !== $parsed['classes'] ? '.' . $parsed['classes'][0] : (string) $parsed['tag'] );
			$this->buckets[ $key ][] = count( $this->rules ) - 1;
		}
	}

	/**
	 * Selector simple o null si no se admite.
	 *
	 * @param string $selector Selector.
	 * @return array{tag: ?string, classes: list<string>, id: ?string, spec: int}|null
	 */
	private function selector( string $selector ): ?array {
		if ( ! preg_match( '/^([a-z][a-z0-9]*)?((?:[.#][a-z0-9_-]+)*)$/i', $selector, $m ) || ( '' === $m[1] && '' === $m[2] ) ) {
			return null;
		}

		$tag     = '' === $m[1] ? null : strtolower( $m[1] );
		$classes = array();
		$id      = null;
		$spec    = null === $tag ? 0 : 1;

		preg_match_all( '/([.#])([a-z0-9_-]+)/i', $m[2], $parts, PREG_SET_ORDER );

		foreach ( $parts as $part ) {
			if ( '.' === $part[1] ) {
				$classes[] = $part[2];
				$spec     += 10;
			} elseif ( null === $id ) {
				$id    = $part[2];
				$spec += 100;
			} else {
				return null;
			}
		}

		return array(
			'tag'     => $tag,
			'classes' => $classes,
			'id'      => $id,
			'spec'    => $spec,
		);
	}

	/**
	 * Declaraciones admitidas (propiedad en minúsculas, sin `!important`).
	 *
	 * @param string $body Cuerpo del bloque o atributo `style`.
	 * @return list<array{0: string, 1: string}>
	 */
	private function declarations( string $body ): array {
		return array_values(
			array_filter(
				$this->raw_declarations( $body ),
				static fn( array $d ): bool => in_array( $d[0], self::PROPS, true )
			)
		);
	}

	/**
	 * Todas las declaraciones de un bloque.
	 *
	 * @param string $body Cuerpo.
	 * @return list<array{0: string, 1: string}>
	 */
	private function raw_declarations( string $body ): array {
		$out   = array();
		$parts = array();
		$buf   = '';
		$depth = 0;
		$quote = '';

		for ( $i = 0, $n = strlen( $body ); $i < $n; $i++ ) {
			$ch = $body[ $i ];

			if ( '' !== $quote ) {
				$quote = $ch === $quote ? '' : $quote;
			} elseif ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
			} elseif ( '(' === $ch ) {
				++$depth;
			} elseif ( ')' === $ch ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( ';' === $ch && 0 === $depth ) {
				$parts[] = $buf;
				$buf     = '';
				continue;
			}

			$buf .= $ch;
		}
		$parts[] = $buf;

		foreach ( $parts as $part ) {
			$colon = strpos( $part, ':' );
			if ( false === $colon ) {
				continue;
			}

			$prop  = strtolower( trim( substr( $part, 0, $colon ) ) );
			$value = trim( (string) preg_replace( '/!\s*important\s*$/i', '', trim( substr( $part, $colon + 1 ) ) ) );

			if ( '' !== $prop && '' !== $value && preg_match( '/^-{0,2}[a-z][a-z0-9-]*$/', $prop ) ) {
				$out[] = array( $prop, $value );
			}
		}

		return $out;
	}

	/**
	 * Reglas que le aplican a un elemento, de menor a mayor especificidad (y por orden).
	 *
	 * @param string             $tag     Etiqueta.
	 * @param array<int, string> $classes Clases.
	 * @param string|null        $id      Id.
	 * @return list<int>
	 */
	private function matching( string $tag, array $classes, ?string $id ): array {
		$keys = array( $tag );
		foreach ( $classes as $class ) {
			$keys[] = '.' . $class;
		}
		if ( null !== $id && '' !== $id ) {
			$keys[] = '#' . $id;
		}

		$found = array();
		foreach ( $keys as $key ) {
			foreach ( $this->buckets[ $key ] ?? array() as $index ) {
				$rule = $this->rules[ $index ];

				if ( ( null === $rule['tag'] || $rule['tag'] === $tag )
					&& array() === array_diff( $rule['classes'], $classes )
					&& ( null === $rule['id'] || $rule['id'] === $id ) ) {
					$found[ $index ] = $rule['spec'];
				}
			}
		}

		// `asort` es estable: a igual especificidad se conserva el orden de aparición.
		ksort( $found );
		asort( $found );

		return array_keys( $found );
	}

	/**
	 * Aplica una declaración al estilo crudo, resolviendo variables y expandiendo atajos.
	 *
	 * @param array<string, string> $raw   Estilo crudo.
	 * @param string                $prop  Propiedad.
	 * @param string                $value Valor.
	 */
	private function apply( array &$raw, string $prop, string $value ): void {
		$resolved = $this->resolve_vars( $value );

		// Valor que no se puede expandir dentro de los topes: se descarta la declaración.
		if ( null === $resolved ) {
			return;
		}

		$value = $resolved;

		switch ( $prop ) {
			case 'background':
				$raw['background-color'] = self::first_color( $value ) ?? '';
				$raw['background-image'] = preg_match( '/url\(/i', $value ) ? 'url' : '';
				break;
			case 'background-image':
				$raw[ $prop ] = preg_match( '/url\(/i', $value ) ? 'url' : '';
				break;
			case 'padding':
			case 'margin':
				$sides = self::words( $value );
				if ( count( $sides ) < 1 || count( $sides ) > 4 ) {
					break;
				}
				$map = array(
					1 => array( 0, 0, 0, 0 ),
					2 => array( 0, 1, 0, 1 ),
					3 => array( 0, 1, 2, 1 ),
					4 => array( 0, 1, 2, 3 ),
				)[ count( $sides ) ];
				foreach ( array( 'top', 'right', 'bottom', 'left' ) as $i => $side ) {
					$raw[ $prop . '-' . $side ] = $sides[ $map[ $i ] ];
				}
				break;
			case 'border-radius':
				$raw[ $prop ] = (string) strtok( $value, ' ' );
				break;
			case 'gap':
			case 'column-gap':
			case 'grid-gap':
				$raw['gap'] = (string) strtok( $value, ' ' );
				break;
			default:
				$raw[ $prop ] = $value;
		}
	}

	/**
	 * Resuelve las variables var().
	 *
	 * @param string $value Valor con posibles `var(--x[, respaldo])`.
	 * @return string|null Valor expandido, o null si supera los topes.
	 */
	private function resolve_vars( string $value ): ?string {
		if ( strlen( $value ) > self::MAX_VALUE_BYTES * 4 && false !== stripos( $value, 'var(' ) ) {
			return null;
		}

		$uses = 0;

		for ( $pass = 0; $pass < 2; $pass++ ) {
			if ( false === stripos( $value, 'var(' ) ) {
				break;
			}

			$value = (string) preg_replace_callback(
				'/var\(\s*(--[a-z0-9_-]+)\s*(?:,\s*([^()]*))?\)/i',
				function ( array $m ) use ( &$uses ): string {
					++$uses;

					return $uses > self::MAX_VAR_USES ? '' : ( $this->vars[ $m[1] ] ?? ( $m[2] ?? '' ) );
				},
				$value
			);

			if ( $uses > self::MAX_VAR_USES || strlen( $value ) > self::MAX_VALUE_BYTES ) {
				return null;
			}
		}

		return $value;
	}

	/**
	 * Convierte el estilo crudo a valores tipados.
	 *
	 * @param array<string, string> $raw Estilo crudo.
	 * @return array<string, mixed>
	 */
	private function typed( array $raw ): array {
		$out = array();

		$color = isset( $raw['color'] ) ? self::first_color( $raw['color'] ) : null;
		if ( null !== $color ) {
			$out['color'] = $color;
		}

		$background = isset( $raw['background-color'] ) ? self::first_color( $raw['background-color'] ) : null;
		if ( null !== $background ) {
			$out['background'] = $background;
		}
		if ( 'url' === ( $raw['background-image'] ?? '' ) ) {
			$out['bg_image'] = true;
		}

		if ( isset( $raw['font-family'] ) ) {
			$out['font_family'] = self::font_name( $raw['font-family'] );
		}

		$size = isset( $raw['font-size'] ) ? self::to_px( $raw['font-size'] ) : null;
		if ( null !== $size && $size >= 6 && $size <= 200 ) {
			$out['font_size'] = $size;
		}

		$weight = isset( $raw['font-weight'] ) ? self::weight( $raw['font-weight'] ) : null;
		if ( null !== $weight ) {
			$out['font_weight'] = $weight;
		}

		$align = strtolower( $raw['text-align'] ?? '' );
		$align = array(
			'start' => 'left',
			'end'   => 'right',
		)[ $align ] ?? $align;
		if ( in_array( $align, array( 'left', 'center', 'right', 'justify' ), true ) ) {
			$out['text_align'] = $align;
		}

		foreach ( array( 'padding', 'margin' ) as $box ) {
			$sides = $this->box( $raw, $box );
			if ( null !== $sides ) {
				$out[ $box ] = $sides;
			}
		}

		$radius = isset( $raw['border-radius'] ) ? self::to_px( $raw['border-radius'] ) : null;
		if ( null !== $radius && $radius >= 0 ) {
			$out['radius'] = min( 999, $radius );
		}

		$display = strtolower( $raw['display'] ?? '' );
		if ( '' !== $display ) {
			$out['display'] = $display;
		}
		if ( isset( $raw['flex-direction'] ) ) {
			$out['direction'] = str_starts_with( strtolower( $raw['flex-direction'] ), 'column' ) ? 'column' : 'row';
		}
		if ( isset( $raw['grid-template-columns'] ) ) {
			$columns = self::grid_columns( $raw['grid-template-columns'] );
			if ( null !== $columns ) {
				$out['columns'] = $columns;
			}
		}

		$gap = isset( $raw['gap'] ) ? self::to_px( $raw['gap'] ) : null;
		if ( null !== $gap && $gap >= 0 ) {
			$out['gap'] = min( 500, $gap );
		}

		foreach ( array( 'width', 'height' ) as $dim ) {
			$px = isset( $raw[ $dim ] ) ? self::to_px( $raw[ $dim ] ) : null;
			if ( null !== $px && $px > 0 && $px <= 5000 ) {
				$out[ $dim ] = $px;
			}
		}

		return $out;
	}

	/**
	 * Valida una caja de cuatro lados.
	 *
	 * @param array<string, string> $raw Estilo crudo.
	 * @param string                $box `padding` o `margin`.
	 * @return array{top: int, right: int, bottom: int, left: int}|null
	 */
	private function box( array $raw, string $box ): ?array {
		$out  = array();
		$seen = false;

		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			$value = $raw[ $box . '-' . $side ] ?? null;
			$px    = null === $value ? null : self::to_px( $value );
			$seen  = $seen || null !== $value;

			$out[ $side ] = max( 0, min( 2000, $px ?? 0 ) );
		}

		return $seen ? $out : null;
	}

	/**
	 * Valida un peso de fuente.
	 *
	 * @param string $value Valor.
	 */
	private static function weight( string $value ): ?int {
		$value = strtolower( trim( $value ) );

		$named = array(
			'normal'  => 400,
			'bold'    => 700,
			'bolder'  => 700,
			'lighter' => 300,
		);
		if ( isset( $named[ $value ] ) ) {
			return $named[ $value ];
		}

		return preg_match( '/^[1-9]00$/', $value ) ? (int) $value : null;
	}

	/**
	 * Cantidad de columnas de `grid-template-columns`.
	 *
	 * @param string $value Valor.
	 */
	private static function grid_columns( string $value ): ?int {
		if ( preg_match( '/^repeat\(\s*(\d+)\s*,/i', trim( $value ), $m ) ) {
			return max( 1, min( 12, (int) $m[1] ) );
		}

		$flat   = (string) preg_replace( '/\([^()]*\)/', 'x', $value );
		$tracks = self::words( $flat );

		return count( $tracks ) >= 1 && '' !== $tracks[0] ? max( 1, min( 12, count( $tracks ) ) ) : null;
	}

	/**
	 * Palabras separadas por espacios.
	 *
	 * @param string $value Valor.
	 * @return array<int, string>
	 */
	private static function words( string $value ): array {
		$words = preg_split( '/\s+/', trim( $value ) );

		return false === $words ? array() : $words;
	}

	/**
	 * Convierte HSL a hex.
	 *
	 * @param float $h Tono en grados.
	 * @param float $s Saturación 0..1.
	 * @param float $l Luminosidad 0..1.
	 */
	private static function hsl_to_hex( float $h, float $s, float $l ): string {
		$h = fmod( fmod( $h, 360.0 ) + 360.0, 360.0 ) / 360.0;
		$s = max( 0.0, min( 1.0, $s ) );
		$l = max( 0.0, min( 1.0, $l ) );
		$q = $l < 0.5 ? $l * ( 1 + $s ) : $l + $s - $l * $s;
		$p = 2 * $l - $q;

		$channel = static function ( float $t ) use ( $p, $q ): int {
			$t = fmod( $t + 1.0, 1.0 );
			if ( $t < 1 / 6 ) {
				$v = $p + ( $q - $p ) * 6 * $t;
			} elseif ( $t < 1 / 2 ) {
				$v = $q;
			} elseif ( $t < 2 / 3 ) {
				$v = $p + ( $q - $p ) * ( 2 / 3 - $t ) * 6;
			} else {
				$v = $p;
			}

			return (int) round( $v * 255 );
		};

		return sprintf( '#%02x%02x%02x', $channel( $h + 1 / 3 ), $channel( $h ), $channel( $h - 1 / 3 ) );
	}
}
