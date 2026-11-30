<?php
/**
 * Analizador de HTML y CSS: convierte una página en el diseño neutro.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

// La API de DOM exige propiedades en camelCase (tagName, childNodes, textContent…).
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * HTML + URL base + CSS ya descargado → `{design, warnings, stats}` con la forma de `NeutralDesign`.
 *
 * No hace ninguna petición: el HTML se parsea con `DOMDocument` sin red ni entidades externas (`LIBXML_NONET`,
 * sin `LIBXML_NOENT`) y el CSS con `CssReader`. Si no existe `DOMDocument` devuelve `nexo_mcp_clone_dom_unavailable`
 * (la extensión dom no es requisito del plugin). Una página sin contenido útil devuelve `nexo_mcp_clone_no_content`.
 *
 * Secciones: `header`, `main`, `section`, `footer`, `article`, `aside` de primer nivel y los bloques grandes del cuerpo
 * (se entra en los envoltorios `main` y `div` de página); lo suelto se agrupa en una sección `generic`. Se descartan
 * script, style, noscript, iframe, svg, formularios, `nav`, elementos ocultos y similares.
 *
 * Contenido (S4): ningún texto, enlace, `src`, `alt`, logo ni título del origen sale del analizador. Los textos se
 * reemplazan por relleno «Lorem ipsum…» de longitud parecida (títulos y botones, cortos) y las imágenes por un marcador
 * con sólo el tamaño. Sólo `source.url` (host + ruta) viene del origen.
 *
 * Estilos: ver `CssReader` (selectores simples, sin media queries, sin herencia salvo el color de texto dentro de una
 * sección). Paleta y fuentes se derivan por frecuencia de uso y heurísticas de rol.
 */
final class DesignAnalyzer {

	public const MAX_STYLESHEETS = 5;

	/** Segundos que puede tardar un análisis antes de devolver lo armado hasta ahí. */
	public const TIME_BUDGET = 10.0;

	private const MAX_URL = 300;

	private const MAX_HTML     = 2097152;
	private const MAX_ELEMENTS = 20000;
	private const FILLER       = 'Lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod tempor incididunt ut labore et dolore magna aliqua ut enim ad minim veniam quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea commodo consequat duis aute irure dolor in reprehenderit in voluptate velit esse cillum dolore eu fugiat nulla pariatur excepteur sint occaecat cupidatat non proident sunt in culpa qui officia deserunt mollit anim id est laborum';

	private const SKIP = array(
		'script',
		'style',
		'noscript',
		'iframe',
		'svg',
		'form',
		'nav',
		'input',
		'select',
		'textarea',
		'template',
		'head',
		'object',
		'embed',
		'canvas',
		'video',
		'audio',
		'map',
		'link',
		'meta',
		'title',
		'base',
		'dialog',
		'math',
	);

	private const SECTION_TAGS = array( 'header', 'footer', 'section', 'article', 'aside' );

	private const INLINE = array(
		'span',
		'a',
		'strong',
		'b',
		'em',
		'i',
		'u',
		's',
		'small',
		'mark',
		'code',
		'abbr',
		'cite',
		'q',
		'sub',
		'sup',
		'time',
		'label',
		'br',
		'del',
		'ins',
		'kbd',
		'var',
		'wbr',
	);

	/**
	 * Valor interno.
	 *
	 * @var callable(): bool
	 */
	private $dom_check;

	/**
	 * Reloj en segundos (inyectable en las pruebas).
	 *
	 * @var callable(): float
	 */
	private $clock;

	/**
	 * Límite de tiempo del análisis en curso.
	 *
	 * @var float
	 */
	private float $deadline = 0.0;

	/**
	 * Si se agotó el tiempo.
	 *
	 * @var bool
	 */
	private bool $timed_out = false;

	/**
	 * Estilo resuelto por elemento (el análisis lo pide varias veces).
	 *
	 * @var \WeakMap<\DOMElement, array<string, mixed>>|null
	 */
	private ?\WeakMap $styles = null;

	/**
	 * Lector de CSS de la página en curso.
	 *
	 * @var CssReader
	 */
	private CssReader $css;

	/**
	 * Nodos creados.
	 *
	 * @var int
	 */
	private int $nodes = 0;

	/**
	 * Elementos recorridos.
	 *
	 * @var int
	 */
	private int $elements = 0;

	/**
	 * Si el diseño se recortó por algún tope.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Uso de colores y fuentes para derivar los tokens.
	 *
	 * @var array{button: array<string, int>, candidate: array<string, int>, surface: array<string, int>, text: array<string, int>, heading_font: array<string, int>, body_font: array<string, int>, heading_weight: array<int, int>}
	 */
	private array $usage = array(
		'button'         => array(),
		'candidate'      => array(),
		'surface'        => array(),
		'text'           => array(),
		'heading_font'   => array(),
		'body_font'      => array(),
		'heading_weight' => array(),
	);

	/**
	 * Constructor.
	 *
	 * @param (callable(): bool)|null  $dom_available Prueba de disponibilidad de `DOMDocument` (por defecto la real).
	 * @param (callable(): float)|null $clock         Reloj en segundos (por defecto `microtime( true )`).
	 */
	public function __construct( ?callable $dom_available = null, ?callable $clock = null ) {
		$this->dom_check = $dom_available ?? static fn(): bool => class_exists( 'DOMDocument' );
		$this->clock     = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Hojas de estilos enlazadas (`<link rel="stylesheet">`), absolutas, únicas y de a lo sumo `MAX_STYLESHEETS`.
	 *
	 * @param string $html     HTML.
	 * @param string $base_url URL base (la final tras redirecciones).
	 * @return list<string>
	 */
	public function stylesheet_urls( string $html, string $base_url ): array {
		$dom = $this->load( $html );

		if ( null === $dom ) {
			return array();
		}

		$urls = array();
		foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
			$rel = preg_split( '/\s+/', strtolower( trim( $link->getAttribute( 'rel' ) ) ) );
			$rel = false === $rel ? array() : $rel;
			if ( ! in_array( 'stylesheet', $rel, true ) ) {
				continue;
			}

			$url = self::resolve_url( $base_url, $link->getAttribute( 'href' ) );
			if ( null !== $url && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
			if ( count( $urls ) >= self::MAX_STYLESHEETS ) {
				break;
			}
		}

		return $urls;
	}

	/**
	 * Analiza una página.
	 *
	 * @param string             $html     HTML.
	 * @param string             $base_url URL de la página (sólo se conservan host y ruta).
	 * @param array<int, string> $css      Hojas de estilos ya descargadas, en orden.
	 * @param float|null         $time_budget Segundos disponibles (máximo `TIME_BUDGET`); incluye leer el CSS.
	 * @return array{design: array<string, mixed>, warnings: list<array{source: string, message: string}>, stats: array<string, int>}|WP_Error
	 */
	public function analyze( string $html, string $base_url, array $css = array(), ?float $time_budget = null ) {
		if ( ! ( $this->dom_check )() ) {
			return new WP_Error( 'nexo_mcp_clone_dom_unavailable', __( 'Este servidor PHP no tiene la extensión DOM, necesaria para analizar el HTML. Activa la extensión dom de PHP.', 'nexo-mcp' ) );
		}

		$dom = $this->load( $html );

		if ( null === $dom ) {
			return new WP_Error( 'nexo_mcp_clone_no_content', __( 'No se pudo interpretar el HTML de la página.', 'nexo-mcp' ) );
		}

		$this->css       = new CssReader();
		$this->styles    = new \WeakMap();
		$this->timed_out = false;
		$this->deadline  = ( $this->clock )() + ( null === $time_budget ? self::TIME_BUDGET : min( self::TIME_BUDGET, max( 0.0, $time_budget ) ) );
		$this->nodes     = 0;
		$this->elements  = 0;
		$this->truncated = false;
		$this->usage     = array(
			'button'         => array(),
			'candidate'      => array(),
			'surface'        => array(),
			'text'           => array(),
			'heading_font'   => array(),
			'body_font'      => array(),
			'heading_weight' => array(),
		);

		$expired = function (): bool {
			if ( ( $this->clock )() > $this->deadline ) {
				$this->timed_out = true;
			}

			return $this->timed_out;
		};

		foreach ( $css as $sheet ) {
			$this->css->add( $sheet, $expired );
		}
		foreach ( $dom->getElementsByTagName( 'style' ) as $style ) {
			$media = strtolower( $style->getAttribute( 'media' ) );
			if ( '' === $media || 'all' === $media || 'screen' === $media ) {
				$this->css->add( (string) $style->textContent, $expired );
			}
		}

		$body     = $dom->getElementsByTagName( 'body' )->item( 0 );
		$root     = $body instanceof \DOMElement ? $body : $dom->documentElement;
		$sections = $root instanceof \DOMElement ? $this->sections( $root ) : array();

		if ( array() === $sections && $this->ran_out_of_time() ) {
			return new WP_Error( 'nexo_mcp_clone_timeout', __( 'El análisis superó el tiempo máximo antes de armar ninguna sección.', 'nexo-mcp' ) );
		}

		if ( array() === $sections ) {
			return new WP_Error( 'nexo_mcp_clone_no_content', __( 'La página no tiene contenido visible que analizar.', 'nexo-mcp' ) );
		}

		$page = $this->page_style( $dom );
		$out  = NeutralDesign::normalize(
			array(
				'version'  => NeutralDesign::VERSION,
				'source'   => array(
					'url'               => self::source_url( $base_url ),
					'title_placeholder' => 'Página de ejemplo',
				),
				'tokens'   => $this->tokens( $page ),
				'sections' => $sections,
			)
		);

		if ( $out instanceof WP_Error ) {
			return $out;
		}

		$warnings = array();
		if ( $this->ran_out_of_time() ) {
			$warnings[] = array(
				'source'  => 'design',
				'message' => __( 'El análisis superó el tiempo máximo: el diseño se armó con lo leído hasta ahí.', 'nexo-mcp' ),
			);
		} elseif ( $this->was_trimmed() ) {
			$warnings[] = array(
				'source'  => 'design',
				'message' => __( 'La página es muy grande: el diseño se recortó a los topes de secciones, nodos, profundidad o reglas de CSS.', 'nexo-mcp' ),
			);
		}

		return array(
			'design'   => $out,
			'warnings' => $warnings,
			'stats'    => array(
				'sections'  => count( $out['sections'] ),
				'nodes'     => $this->nodes,
				'css_rules' => $this->css->rule_count(),
			),
		);
	}

	/**
	 * Resuelve una referencia contra una URL base; sólo http/https.
	 *
	 * @param string $base URL base absoluta.
	 * @param string $ref  Referencia.
	 */
	public static function resolve_url( string $base, string $ref ): ?string {
		$ref = trim( $ref );

		if ( '' === $ref || '#' === $ref[0] ) {
			return null;
		}

		$ref  = (string) preg_replace( '/#.*$/s', '', $ref );
		$bp   = wp_parse_url( $base );
		$host = is_array( $bp ) ? ( $bp['host'] ?? '' ) : '';

		if ( ! is_array( $bp ) || '' === $host || ! in_array( strtolower( $bp['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		$scheme    = strtolower( $bp['scheme'] );
		$authority = $host . ( isset( $bp['port'] ) ? ':' . $bp['port'] : '' );

		if ( preg_match( '#^https?://#i', $ref ) ) {
			return $ref;
		}
		if ( preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $ref ) ) {
			return null;
		}
		if ( str_starts_with( $ref, '//' ) ) {
			return $scheme . ':' . $ref;
		}

		$query = '';
		$qpos  = strpos( $ref, '?' );
		if ( false !== $qpos ) {
			$query = substr( $ref, $qpos );
			$ref   = substr( $ref, 0, $qpos );
		}

		$base_path = $bp['path'] ?? '/';
		if ( '' === $ref ) {
			$path = $base_path;
		} elseif ( '/' === $ref[0] ) {
			$path = $ref;
		} else {
			$path = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 ) . $ref;
		}

		$stack = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $stack );
			} elseif ( '.' !== $segment ) {
				$stack[] = $segment;
			}
		}
		$path = implode( '/', $stack );

		return $scheme . '://' . $authority . ( str_starts_with( $path, '/' ) ? '' : '/' ) . $path . $query;
	}

	/**
	 * Host + ruta, sin esquema, usuario, consulta ni fragmento.
	 *
	 * @param string $url URL.
	 */
	public static function source_url( string $url ): string {
		$p    = wp_parse_url( $url );
		$host = is_array( $p ) ? strtolower( (string) ( $p['host'] ?? '' ) ) : '';
		$host = (string) preg_replace( '/[^a-z0-9._\-\[\]:]/', '', $host );
		$host = 1 === preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9._\-]+)\z/', $host ) ? $host : 'sitio';
		$port = is_array( $p ) && isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		$path = is_array( $p ) ? (string) ( $p['path'] ?? '' ) : '';
		$path = (string) preg_replace( '/[^A-Za-z0-9._~\/\-%]/', '', $path );
		$path = '/' === $path ? '' : $path;

		return substr( $host . $port . $path, 0, self::MAX_URL );
	}

	/**
	 * Carga el HTML sin red ni entidades.
	 *
	 * @param string $html HTML.
	 */
	private function load( string $html ): ?\DOMDocument {
		if ( ! ( $this->dom_check )() || '' === trim( $html ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();

		$dom->resolveExternals   = false;
		$dom->substituteEntities = false;

		$loaded = $dom->loadHTML(
			'<?xml encoding="utf-8"?>' . substr( $html, 0, self::MAX_HTML ),
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $loaded ? $dom : null;
	}

	/**
	 * Detecta las secciones.
	 *
	 * @param \DOMElement $root Cuerpo.
	 * @return list<array<string, mixed>>
	 */
	private function sections( \DOMElement $root ): array {
		$units = array();
		$this->collect( $root, $units );

		$sections = array();
		$has_hero = false;

		foreach ( $units as $unit ) {
			if ( count( $sections ) >= NeutralDesign::MAX_SECTIONS || $this->exhausted() ) {
				$this->truncated = true;
				break;
			}

			$section = $this->section( $unit, $has_hero );
			if ( null !== $section ) {
				$has_hero   = $has_hero || 'hero' === $section['role'];
				$sections[] = $section;
			}
		}

		return $sections;
	}

	/**
	 * Reúne las unidades de sección: cada una es una lista de elementos (uno solo, o un grupo de elementos sueltos).
	 *
	 * @param \DOMElement                         $host_el Elemento que se recorre.
	 * @param array<int, array<int, \DOMElement>> $units  Unidades (por referencia).
	 */
	private function collect( \DOMElement $host_el, array &$units ): void {
		$loose = array();

		foreach ( $this->child_elements( $host_el ) as $el ) {
			$tag = strtolower( $el->tagName );

			if ( $this->skipped( $el ) ) {
				continue;
			}

			if ( in_array( $tag, self::SECTION_TAGS, true ) ) {
				$this->flush( $loose, $units );
				$units[] = array( $el );
			} elseif ( $this->is_wrapper( $el ) ) {
				$this->flush( $loose, $units );
				$this->collect( $el, $units );
			} elseif ( 'div' === $tag && $this->has_content( $el ) ) {
				$this->flush( $loose, $units );
				$units[] = array( $el );
			} else {
				$loose[] = $el;
			}
		}

		$this->flush( $loose, $units );
	}

	/**
	 * Cierra el grupo de elementos sueltos.
	 *
	 * @param array<int, \DOMElement>             $loose Elementos sueltos acumulados.
	 * @param array<int, array<int, \DOMElement>> $units Unidades.
	 */
	private function flush( array &$loose, array &$units ): void {
		if ( array() !== $loose ) {
			$units[] = $loose;
			$loose   = array();
		}
	}

	/**
	 * Un `main` o un `div` de página que contiene secciones: se entra en él.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function is_wrapper( \DOMElement $el ): bool {
		$tag = strtolower( $el->tagName );

		if ( 'main' !== $tag && 'div' !== $tag ) {
			return false;
		}

		$blocks = 0;
		foreach ( $this->child_elements( $el ) as $child ) {
			$child_tag = strtolower( $child->tagName );
			if ( in_array( $child_tag, array( 'header', 'footer', 'section', 'article', 'main' ), true ) && ! $this->skipped( $child ) ) {
				return true;
			}
			if ( 'div' === $child_tag && $this->has_content( $child ) ) {
				++$blocks;
			}
		}

		return 'main' === $tag
			? $blocks >= 1
			: $blocks >= 2 && 1 === preg_match( '/(^|[\s_-])(wrapper|page|site|app|root|container|content|main|layout)($|[\s_-])/i', $el->getAttribute( 'class' ) . ' ' . $el->getAttribute( 'id' ) );
	}

	/**
	 * Si el elemento tiene contenido.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function has_content( \DOMElement $el ): bool {
		return $el->getElementsByTagName( '*' )->length > 0 || '' !== trim( (string) $el->textContent );
	}

	/**
	 * Valida o arma una sección.
	 *
	 * @param array<int, \DOMElement> $unit     Unidad.
	 * @param bool                    $has_hero Si ya hay una sección hero.
	 * @return array<string, mixed>|null
	 */
	private function section( array $unit, bool $has_hero ): ?array {
		$el = 1 === count( $unit ) ? $unit[0] : null;

		if ( null === $el ) {
			$children = array();
			foreach ( $unit as $item ) {
				array_push( $children, ...$this->element( $item, 1, 'column', null ) );
			}

			return array() === $children ? null : array(
				'role'     => 'generic',
				'layout'   => array(
					'direction' => 'column',
					'columns'   => 1,
				),
				'children' => $children,
			);
		}

		$style    = $this->style_of( $el );
		$inherit  = $style['color'] ?? null;
		$layout   = $this->layout( $style );
		$children = $this->children( $el, 1, $layout['direction'], $inherit );

		if ( array() === $children ) {
			return null;
		}

		$layout = $this->finish_layout( $layout, $style, count( $children ) );
		$role   = $this->role( $el, $children, $has_hero );

		if ( isset( $style['background'] ) ) {
			$this->usage['candidate'][ $style['background'] ] = ( $this->usage['candidate'][ $style['background'] ] ?? 0 ) + 1;
			$this->usage['surface'][ $style['background'] ]   = ( $this->usage['surface'][ $style['background'] ] ?? 0 ) + 1;
		}

		return array(
			'role'     => $role,
			'layout'   => $layout,
			'children' => $children,
		);
	}

	/**
	 * Rol de una sección.
	 *
	 * @param \DOMElement        $el       Sección.
	 * @param list<array<mixed>> $children Nodos ya convertidos.
	 * @param bool               $has_hero Si ya hay una hero.
	 */
	private function role( \DOMElement $el, array $children, bool $has_hero ): string {
		$tag  = strtolower( $el->tagName );
		$hint = strtolower( $el->getAttribute( 'class' ) . ' ' . $el->getAttribute( 'id' ) );

		if ( 'header' === $tag || 'footer' === $tag ) {
			return $tag;
		}

		$map = array(
			'hero'         => '/hero|banner|jumbotron|masthead|splash/',
			'testimonials' => '/testimonial|review|quote|opinion/',
			'features'     => '/feature|service|benefit|why-|capabilit|advantage/',
			'cta'          => '/\bcta\b|cta-|-cta|call-to-action|subscribe|newsletter|signup|sign-up|get-started|contact/',
			'footer'       => '/footer|colophon/',
			'header'       => '/site-header|masthead|navbar|topbar/',
		);
		foreach ( $map as $role => $pattern ) {
			if ( 1 === preg_match( $pattern, $hint ) ) {
				return $role;
			}
		}

		if ( ! $has_hero && $this->has_heading_level( $children, 1 ) ) {
			return 'hero';
		}

		foreach ( $children as $child ) {
			if ( 'container' === $child['type'] && 'row' === $child['layout']['direction'] && $child['layout']['columns'] >= 3 ) {
				return 'features';
			}
		}

		return 'content';
	}

	/**
	 * Si hay un título del nivel dado.
	 *
	 * @param list<array<string, mixed>> $nodes Nodos.
	 * @param int                        $level Nivel.
	 */
	private function has_heading_level( array $nodes, int $level ): bool {
		foreach ( $nodes as $node ) {
			if ( ( 'heading' === $node['type'] && $level === $node['level'] ) || ( 'container' === $node['type'] && $this->has_heading_level( $node['children'], $level ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hijos de un elemento: texto suelto e inline se junta en un nodo de texto, el resto se convierte.
	 *
	 * @param \DOMElement $host_el  Elemento.
	 * @param int         $depth   Profundidad de los nodos resultantes.
	 * @param string      $dir     Dirección del padre.
	 * @param string|null $inherit Color de texto heredado.
	 * @return list<array<string, mixed>>
	 */
	private function children( \DOMElement $host_el, int $depth, string $dir, ?string $inherit ): array {
		$out = array();
		$buf = '';

		$flush = function () use ( &$out, &$buf, $inherit ): void {
			$text = $this->normalize_text( $buf );
			$buf  = '';
			if ( '' !== $text && $this->nodes < NeutralDesign::MAX_NODES ) {
				$node = array(
					'type' => 'text',
					'text' => $this->filler( mb_strlen( $text ), 'text' ),
				);
				if ( null !== $inherit ) {
					$node['style'] = array( 'color' => $inherit );
				}
				$out[] = $node;
				++$this->nodes;
			}
		};

		foreach ( $host_el->childNodes as $child ) {
			if ( $child instanceof \DOMText ) {
				$buf .= ' ' . $child->data;
			} elseif ( $child instanceof \DOMElement ) {
				if ( $this->exhausted() ) {
					$this->truncated = true;
					break;
				}
				if ( $this->skipped( $child ) ) {
					continue;
				}
				if ( $this->is_inline( $child ) ) {
					$buf .= ' ' . $this->text_of( $child );
					continue;
				}

				$flush();
				array_push( $out, ...$this->element( $child, $depth, $dir, $inherit ) );
			}
		}
		$flush();

		return $out;
	}

	/**
	 * Convierte un elemento en cero o más nodos.
	 *
	 * @param \DOMElement $el      Elemento.
	 * @param int         $depth   Profundidad que tendría el nodo.
	 * @param string      $dir     Dirección del contenedor padre.
	 * @param string|null $inherit Color heredado.
	 * @return list<array<string, mixed>>
	 */
	private function element( \DOMElement $el, int $depth, string $dir, ?string $inherit ): array {
		if ( $this->exhausted() || ++$this->elements > self::MAX_ELEMENTS ) {
			$this->truncated = true;
			return array();
		}

		if ( $this->skipped( $el ) ) {
			return array();
		}

		$tag   = strtolower( $el->tagName );
		$style = $this->style_of( $el );

		if ( isset( $style['display'] ) && 'none' === $style['display'] ) {
			return array();
		}

		if ( 'hr' === $tag ) {
			return $this->leaf( array( 'type' => 'divider' ), $this->node_style( $style, $inherit, false ) );
		}

		if ( 'img' === $tag || 'picture' === $tag ) {
			return $this->image( $el, $style );
		}

		if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
			$text = $this->text_of( $el );
			if ( '' === $text ) {
				return array();
			}
			if ( isset( $style['font_family'] ) ) {
				$this->bump( 'heading_font', $style['font_family'] );
			}
			if ( isset( $style['font_weight'] ) ) {
				$this->bump( 'heading_weight', $style['font_weight'] );
			}
			if ( isset( $style['color'] ) ) {
				$this->bump( 'candidate', $style['color'] );
			}

			return $this->leaf(
				array(
					'type'  => 'heading',
					'level' => (int) $m[1],
					'text'  => $this->filler( mb_strlen( $text ), 'heading' ),
				),
				$this->node_style( $style, $inherit, true )
			);
		}

		if ( $this->is_button( $el ) ) {
			$text = $this->text_of( $el );
			if ( '' === $text ) {
				return array();
			}
			if ( isset( $style['background'] ) ) {
				$this->bump( 'button', $style['background'] );
				$this->bump( 'candidate', $style['background'] );
			}

			return $this->leaf(
				array(
					'type' => 'button',
					'text' => $this->filler( mb_strlen( $text ), 'button' ),
				),
				$this->node_style( $style, null, true, true )
			);
		}

		if ( ! $this->has_block_children( $el ) ) {
			$text = $this->text_of( $el );
			if ( '' === $text ) {
				return array();
			}
			$this->note_text( $style );

			return $this->leaf(
				array(
					'type' => 'text',
					'text' => $this->filler( mb_strlen( $text ), 'text' ),
				),
				$this->node_style( $style, $inherit, true )
			);
		}

		return $this->container( $el, $style, $depth, $dir, $inherit );
	}

	/**
	 * Convierte un elemento en contenedor.
	 *
	 * @param \DOMElement          $el      Elemento.
	 * @param array<string, mixed> $style   Estilo.
	 * @param int                  $depth   Profundidad.
	 * @param string               $dir     Dirección del padre.
	 * @param string|null          $inherit Color heredado.
	 * @return list<array<string, mixed>>
	 */
	private function container( \DOMElement $el, array $style, int $depth, string $dir, ?string $inherit ): array {
		$inherit = $style['color'] ?? $inherit;

		// Sin sitio para otro nivel o sin presupuesto: los hijos suben un nivel.
		if ( $depth >= NeutralDesign::MAX_DEPTH || $this->nodes >= NeutralDesign::MAX_NODES ) {
			$this->truncated = $this->truncated || $this->nodes >= NeutralDesign::MAX_NODES;
			return $this->children( $el, $depth, $dir, $inherit );
		}

		// El contenedor reserva su lugar antes que sus hijos: si los hijos llegan al tope, el diseño no lo pasa por él.
		++$this->nodes;
		$layout   = $this->layout( $style );
		$children = $this->children( $el, $depth + 1, $layout['direction'], $inherit );

		if ( array() === $children ) {
			--$this->nodes;
			return array();
		}

		$layout    = $this->finish_layout( $layout, $style, count( $children ) );
		$own_style = $this->container_style( $style );
		$plain     = array(
			'direction' => 'column',
			'columns'   => 1,
		) === $layout && array() === $own_style;

		if ( $plain && ( 1 === count( $children ) || 'column' === $dir ) ) {
			--$this->nodes; // Se aplana: no ocupa lugar.
			return $children;
		}

		if ( isset( $style['background'] ) ) {
			$this->bump( 'candidate', $style['background'] );
			$this->bump( 'surface', $style['background'] );
		}

		$node = array(
			'type'     => 'container',
			'layout'   => $layout,
			'children' => $children,
		);
		if ( array() !== $own_style ) {
			$node['style'] = $own_style;
		}

		return array( $node );
	}

	/**
	 * Convierte una imagen en marcador.
	 *
	 * @param \DOMElement          $el    `img` o `picture`.
	 * @param array<string, mixed> $style Estilo.
	 * @return list<array<string, mixed>>
	 */
	private function image( \DOMElement $el, array $style ): array {
		$img = $el;
		if ( 'picture' === strtolower( $el->tagName ) ) {
			$found = $el->getElementsByTagName( 'img' )->item( 0 );
			if ( ! $found instanceof \DOMElement ) {
				return array();
			}
			$img   = $found;
			$style = array_merge( $this->style_of( $img ), $style );
		}

		$size = array();
		foreach ( array( 'width', 'height' ) as $dim ) {
			$attr = $img->getAttribute( $dim );
			$px   = preg_match( '/^\s*(\d{1,4})(px)?\s*$/', $attr, $m ) ? (int) $m[1] : ( $style[ $dim ] ?? null );
			if ( is_int( $px ) && $px > 0 && $px <= 5000 ) {
				$size[ $dim ] = $px;
			}
		}

		// Píxeles de seguimiento y separadores: no son diseño.
		if ( ( $size['width'] ?? 99 ) < 3 || ( $size['height'] ?? 99 ) < 3 ) {
			return array();
		}

		return $this->leaf(
			array_merge(
				array(
					'type'        => 'image',
					'alt'         => 'Imagen de ejemplo',
					'placeholder' => true,
				),
				$size
			),
			$this->node_style( $style, null, false, false, true )
		);
	}

	/**
	 * Cuenta el nodo y le agrega el estilo si lo hay.
	 *
	 * @param array<string, mixed> $node  Nodo.
	 * @param array<string, mixed> $style Estilo.
	 * @return list<array<string, mixed>>
	 */
	private function leaf( array $node, array $style ): array {
		if ( $this->nodes >= NeutralDesign::MAX_NODES ) {
			$this->truncated = true;
			return array();
		}

		if ( array() !== $style ) {
			$node['style'] = $style;
		}
		++$this->nodes;

		return array( $node );
	}

	/**
	 * Estilo de un nodo de contenido, en el orden canónico.
	 *
	 * @param array<string, mixed> $style   Estilo resuelto.
	 * @param string|null          $inherit Color heredado de la sección.
	 * @param bool                 $typo    Si lleva tipografía.
	 * @param bool                 $button  Si es un botón (con fondo, relleno y radio).
	 * @param bool                 $image   Si es una imagen (sólo margen y radio).
	 * @return array<string, mixed>
	 */
	private function node_style( array $style, ?string $inherit, bool $typo, bool $button = false, bool $image = false ): array {
		$out = array();

		if ( $typo && ( isset( $style['color'] ) || null !== $inherit ) ) {
			$out['color'] = $style['color'] ?? $inherit;
		}
		if ( $typo && isset( $style['font_size'] ) ) {
			$out['font_size'] = $style['font_size'];
		}
		if ( $typo && isset( $style['font_weight'] ) ) {
			$out['font_weight'] = $style['font_weight'];
		}
		if ( $typo && isset( $style['text_align'] ) ) {
			$out['text_align'] = $style['text_align'];
		}
		if ( $button && isset( $style['background'] ) ) {
			$out['background'] = $style['background'];
		}
		if ( ( $button || ! $typo ) && ! $image && isset( $style['padding'] ) && $button ) {
			$out['padding'] = $style['padding'];
		}
		if ( ( $typo || $image ) && isset( $style['margin'] ) ) {
			$out['margin'] = $style['margin'];
		}
		if ( ( $button || $image ) && isset( $style['radius'] ) ) {
			$out['radius'] = $style['radius'];
		}

		if ( $button ) {
			// Orden canónico: background antes de padding y margin.
			$ordered = array();
			foreach ( array( 'color', 'font_size', 'font_weight', 'text_align', 'background', 'padding', 'margin', 'radius' ) as $key ) {
				if ( isset( $out[ $key ] ) ) {
					$ordered[ $key ] = $out[ $key ];
				}
			}
			$out = $ordered;
		}

		return $out;
	}

	/**
	 * Estilo propio de un contenedor (el fondo, el relleno y la alineación van en su layout).
	 *
	 * @param array<string, mixed> $style Estilo.
	 * @return array<string, mixed>
	 */
	private function container_style( array $style ): array {
		$out = array();
		if ( isset( $style['margin'] ) ) {
			$out['margin'] = $style['margin'];
		}
		if ( isset( $style['radius'] ) ) {
			$out['radius'] = $style['radius'];
		}

		return $out;
	}

	/**
	 * Dirección inicial del layout.
	 *
	 * @param array<string, mixed> $style Estilo.
	 * @return array{direction: string, columns: int}
	 */
	private function layout( array $style ): array {
		$display = (string) ( $style['display'] ?? '' );
		$flex    = in_array( $display, array( 'flex', 'inline-flex' ), true ) && 'column' !== ( $style['direction'] ?? 'row' );
		$row     = $flex || in_array( $display, array( 'grid', 'inline-grid' ), true );

		return array(
			'direction' => $row ? 'row' : 'column',
			'columns'   => 1,
		);
	}

	/**
	 * Completa el layout con columnas, hueco, relleno, alineación y fondo.
	 *
	 * @param array{direction: string, columns: int} $layout Layout base.
	 * @param array<string, mixed>                   $style  Estilo.
	 * @param int                                    $count  Cantidad de hijos.
	 * @return array<string, mixed>
	 */
	private function finish_layout( array $layout, array $style, int $count ): array {
		if ( 'row' === $layout['direction'] ) {
			$layout['columns'] = max( 1, min( 12, $style['columns'] ?? $count ) );
		}
		if ( isset( $style['gap'] ) ) {
			$layout['gap'] = $style['gap'];
		}
		if ( isset( $style['padding'] ) ) {
			$layout['padding'] = $style['padding'];
		}
		if ( isset( $style['text_align'] ) && in_array( $style['text_align'], array( 'left', 'center', 'right' ), true ) ) {
			$layout['align'] = $style['text_align'];
		}
		if ( isset( $style['background'] ) ) {
			$layout['background'] = array( 'color' => $style['background'] );
		} elseif ( isset( $style['bg_image'] ) ) {
			$layout['background'] = array( 'image_placeholder' => true );
		}

		return $layout;
	}

	/**
	 * Estilo resuelto de un elemento.
	 *
	 * @param \DOMElement $el Elemento.
	 * @return array<string, mixed>
	 */
	private function style_of( \DOMElement $el ): array {
		if ( null !== $this->styles && isset( $this->styles[ $el ] ) ) {
			return $this->styles[ $el ];
		}

		$classes = preg_split( '/\s+/', trim( $el->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY );
		$classes = false === $classes ? array() : $classes;
		$id      = $el->getAttribute( 'id' );

		$style = $this->css->computed( strtolower( $el->tagName ), $classes, '' === $id ? null : $id, $el->getAttribute( 'style' ) );

		if ( null !== $this->styles ) {
			$this->styles[ $el ] = $style;
		}

		return $style;
	}

	/**
	 * Si ya no conviene seguir: se llegó al tope de nodos o se agotó el tiempo.
	 */
	private function exhausted(): bool {
		if ( $this->timed_out || $this->nodes >= NeutralDesign::MAX_NODES ) {
			return true;
		}

		if ( ( $this->clock )() > $this->deadline ) {
			$this->timed_out = true;

			return true;
		}

		return false;
	}

	/**
	 * Si se agotó el tiempo del análisis.
	 */
	private function ran_out_of_time(): bool {
		return $this->timed_out;
	}

	/**
	 * Si el diseño o el CSS se recortaron por algún tope.
	 */
	private function was_trimmed(): bool {
		return $this->truncated || $this->css->truncated();
	}

	/**
	 * Estilo de la página (html + body) para los tokens base.
	 *
	 * @param \DOMDocument $dom Documento.
	 * @return array<string, mixed>
	 */
	private function page_style( \DOMDocument $dom ): array {
		$style = array();
		foreach ( array( 'html', 'body' ) as $tag ) {
			$el = $dom->getElementsByTagName( $tag )->item( 0 );
			if ( $el instanceof \DOMElement ) {
				$style = array_merge( $style, $this->style_of( $el ) );
			}
		}

		return $style;
	}

	/**
	 * Anota el uso de color y fuente de un texto.
	 *
	 * @param array<string, mixed> $style Estilo.
	 */
	private function note_text( array $style ): void {
		if ( isset( $style['color'] ) ) {
			$this->bump( 'text', $style['color'] );
		}
		if ( isset( $style['font_family'] ) ) {
			$this->bump( 'body_font', $style['font_family'] );
		}
	}

	/**
	 * Suma un uso.
	 *
	 * @param string     $key   Contador.
	 * @param string|int $value Valor.
	 */
	private function bump( string $key, $value ): void {
		$this->usage[ $key ][ $value ] = ( $this->usage[ $key ][ $value ] ?? 0 ) + 1;
	}

	/**
	 * Paleta y fuentes por frecuencia y rol.
	 *
	 * @param array<string, mixed> $page Estilo de html/body.
	 * @return array{colors: list<array{role: string, value: string}>, fonts: list<array<string, mixed>>}
	 */
	private function tokens( array $page ): array {
		$colors = array();
		$taken  = array();
		$add    = static function ( string $role, ?string $value ) use ( &$colors, &$taken ): void {
			if ( null !== $value ) {
				$colors[] = array(
					'role'  => $role,
					'value' => $value,
				);
				$taken[]  = $value;
			}
		};

		$saturated = fn( array $counts ): array => array_filter( $counts, static fn( $n, $hex ): bool => self::is_saturated( (string) $hex ), ARRAY_FILTER_USE_BOTH );
		$ranked    = static function ( array $counts, array $exclude = array() ): ?string {
			arsort( $counts );
			foreach ( array_keys( $counts ) as $hex ) {
				if ( ! in_array( (string) $hex, $exclude, true ) ) {
					return (string) $hex;
				}
			}

			return null;
		};

		$candidates = $saturated( $this->usage['candidate'] );
		$primary    = $ranked( $saturated( $this->usage['button'] ) ) ?? $ranked( $candidates );
		$accent     = $ranked( $saturated( $this->usage['button'] ), array( (string) $primary ) ) ?? $ranked( $candidates, array( (string) $primary ) );
		$secondary  = $ranked( $candidates, array( (string) $primary, (string) $accent ) );
		$background = $page['background'] ?? '#ffffff';
		$text       = $page['color'] ?? $ranked( $this->usage['text'] ) ?? '#222222';
		$surface    = $ranked(
			array_filter( $this->usage['surface'], static fn( $n, $hex ): bool => ! self::is_saturated( (string) $hex ) && self::luminance( (string) $hex ) > 0.8, ARRAY_FILTER_USE_BOTH ),
			array( $background )
		);

		$add( 'primary', $primary );
		$add( 'secondary', $secondary );
		$add( 'accent', $accent );
		$add( 'text', $text );
		$add( 'background', $background );
		$add( 'surface', $surface );

		$body    = $page['font_family'] ?? $ranked( $this->usage['body_font'] );
		$heading = $ranked( $this->usage['heading_font'] ) ?? $body;
		$fonts   = array();

		if ( null !== $heading ) {
			$entry = array(
				'role'   => 'heading',
				'family' => $heading,
			);
			$w     = $ranked( $this->usage['heading_weight'] );
			if ( null !== $w ) {
				$entry['weight'] = (int) $w;
			}
			$fonts[] = $entry;
		}
		if ( null !== $body ) {
			$fonts[] = array(
				'role'   => 'body',
				'family' => $body,
			);
		}

		return array(
			'colors' => $colors,
			'fonts'  => $fonts,
		);
	}

	/**
	 * Si el color es saturado.
	 *
	 * @param string $hex Color `#rrggbb`.
	 */
	private static function is_saturated( string $hex ): bool {
		$rgb = array( hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );

		return max( $rgb ) - min( $rgb ) >= 24;
	}

	/**
	 * Luminosidad de un color.
	 *
	 * @param string $hex Color `#rrggbb`.
	 */
	private static function luminance( string $hex ): float {
		return ( 0.299 * hexdec( substr( $hex, 1, 2 ) ) + 0.587 * hexdec( substr( $hex, 3, 2 ) ) + 0.114 * hexdec( substr( $hex, 5, 2 ) ) ) / 255;
	}

	/**
	 * Elementos hijos.
	 *
	 * @param \DOMElement $el Elemento.
	 * @return list<\DOMElement>
	 */
	private function child_elements( \DOMElement $el ): array {
		$out = array();
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$out[] = $child;
			}
		}

		return $out;
	}

	/**
	 * Elementos que no son diseño: etiquetas descartadas, ocultos y `display: none`.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function skipped( \DOMElement $el ): bool {
		$tag = strtolower( $el->tagName );

		if ( in_array( $tag, self::SKIP, true ) || $el->hasAttribute( 'hidden' ) || 'true' === strtolower( $el->getAttribute( 'aria-hidden' ) ) ) {
			return true;
		}
		if ( 'input' === $tag ) {
			return true;
		}

		return 'none' === ( $this->style_of( $el )['display'] ?? '' );
	}

	/**
	 * Si es texto en línea.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function is_inline( \DOMElement $el ): bool {
		return in_array( strtolower( $el->tagName ), self::INLINE, true ) && ! $this->is_button( $el ) && ! $this->has_block_children( $el );
	}

	/**
	 * Enlace con aspecto de botón, o `button`.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function is_button( \DOMElement $el ): bool {
		$tag = strtolower( $el->tagName );

		if ( 'button' === $tag ) {
			return true;
		}

		return 'a' === $tag && ( 'button' === strtolower( $el->getAttribute( 'role' ) )
			|| 1 === preg_match( '/(^|[\s_-])(btn|button)($|[\s_-])/i', $el->getAttribute( 'class' ) ) );
	}

	/**
	 * Si tiene algún hijo que no es texto en línea (imagen, bloque, botón).
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function has_block_children( \DOMElement $el ): bool {
		foreach ( $this->child_elements( $el ) as $child ) {
			if ( $this->skipped( $child ) ) {
				continue;
			}
			if ( ! in_array( strtolower( $child->tagName ), self::INLINE, true ) || $this->is_button( $child ) || $this->has_block_children( $child ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Texto visible de un elemento, con los espacios colapsados.
	 *
	 * @param \DOMElement $el Elemento.
	 */
	private function text_of( \DOMElement $el ): string {
		$buf = '';

		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof \DOMText ) {
				$buf .= $child->data;
			} elseif ( $child instanceof \DOMElement && ! $this->skipped( $child ) ) {
				$buf .= ' ' . $this->text_of( $child ) . ' ';
			}
		}

		return $this->normalize_text( $buf );
	}

	/**
	 * Colapsa los espacios de un texto.
	 *
	 * @param string $text Texto.
	 */
	private function normalize_text( string $text ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	/**
	 * Relleno determinista de longitud parecida; nada del texto original sobrevive.
	 *
	 * @param int    $length Longitud del original.
	 * @param string $kind   `heading`, `button` o `text`.
	 */
	private function filler( int $length, string $kind ): string {
		$max = array(
			'heading' => 48,
			'button'  => 24,
			'text'    => 400,
		)[ $kind ];
		$max = max( 2, min( $max, $length ) );

		$out = '';
		foreach ( explode( ' ', self::FILLER ) as $word ) {
			$next = '' === $out ? $word : $out . ' ' . $word;
			if ( mb_strlen( $next ) > $max ) {
				break;
			}
			$out = $next;
		}

		if ( '' === $out ) {
			return mb_substr( 'Lorem', 0, $max );
		}

		if ( 'text' === $kind && $max >= 30 && mb_strlen( $out ) < $max ) {
			$out .= '.';
		}

		return $out;
	}
}
