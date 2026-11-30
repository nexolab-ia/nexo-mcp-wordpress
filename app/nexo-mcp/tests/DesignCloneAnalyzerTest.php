<?php
/**
 * Pruebas del analizador de HTML/CSS del clonado de diseño (S4).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\DesignAnalyzer;
use NexoDev\NexoMCP\DesignClone\NeutralDesign;

/**
 * Cada regla del analizador con la página de ejemplo de `fixtures/design-clone`.
 */
final class DesignCloneAnalyzerTest extends NexoTestCase {

	private const BASE = 'https://example.com/landing?utm=1#top';

	/** Cadenas del origen que jamás pueden aparecer en la salida (S4). */
	private const LEAKS = array(
		'Acme', 'acme', 'Solarworks', 'sunpanels', 'Sunpanels', 'Power your home', 'Clean rooftop', 'rooftop', 'warranty',
		'Why homeowners', 'Roof ready', 'We survey', 'Store power', 'Track savings', 'Ready for lower', 'Book a call',
		'Get a free quote', 'Start saving', 'Pricing', 'About', 'Sun Street', 'hello@', 'start-now', '/quote', 'roof.jpg',
		'battery.jpg', 'app.jpg', 'acme-logo', 'Roof with panels', 'Home battery', 'Monitoring app', 'tracking snippet',
		'utm=1', '#top', 'Everyone', 'for everyone', 'preload-only', 'favicon', 'mailto',
	);

	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/fixtures/design-clone/' . $name );
	}

	/** @return array{design: array<string, mixed>, warnings: list<array<string, string>>, stats: array<string, int>} */
	private function analyze(): array {
		$result = ( new DesignAnalyzer() )->analyze( $this->fixture( 'landing.html' ), self::BASE, array( $this->fixture( 'site.css' ), $this->fixture( 'fonts.css' ) ) );
		$this->assertIsArray( $result );
		return $result;
	}

	/**
	 * @param array<string, mixed> $design Diseño.
	 * @return array<string, array<string, mixed>> Secciones por rol (la primera de cada rol).
	 */
	private function by_role( array $design ): array {
		$out = array();
		foreach ( $design['sections'] as $section ) {
			$out[ $section['role'] ] ??= $section;
		}
		return $out;
	}

	/** @return list<array<string, mixed>> Nodos de un tipo, a cualquier profundidad. */
	private function nodes_of( array $children, string $type ): array {
		$out = array();
		foreach ( $children as $node ) {
			if ( $type === $node['type'] ) {
				$out[] = $node;
			}
			if ( isset( $node['children'] ) ) {
				$out = array_merge( $out, $this->nodes_of( $node['children'], $type ) );
			}
		}
		return $out;
	}

	public function test_output_is_a_valid_neutral_design(): void {
		$out = $this->analyze();

		$this->assertSame( $out['design'], NeutralDesign::normalize( $out['design'] ) );
		$this->assertSame( 'example.com/landing', $out['design']['source']['url'] );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertSame( count( $out['design']['sections'] ), $out['stats']['sections'] );
		$this->assertGreaterThan( 10, $out['stats']['nodes'] );
	}

	public function test_sections_and_roles_are_detected_in_order(): void {
		$roles = array_column( $this->analyze()['design']['sections'], 'role' );

		$this->assertSame( array( 'header', 'hero', 'features', 'cta', 'footer' ), $roles );
	}

	public function test_nodes_are_mapped_and_nav_internals_are_dropped(): void {
		$sections = $this->by_role( $this->analyze()['design'] );

		$header = array_column( $sections['header']['children'], 'type' );
		$this->assertSame( array( 'image', 'button' ), $header, 'el menú de navegación no llega al diseño' );
		$this->assertSame( array( 'heading', 'text', 'button' ), array_column( $sections['hero']['children'], 'type' ) );
		$this->assertSame( 1, $sections['hero']['children'][0]['level'] );
		$this->assertSame( array( 'heading', 'container' ), array_column( $sections['features']['children'], 'type' ) );
		$this->assertSame( array( 'heading', 'text', 'button' ), array_column( $sections['cta']['children'], 'type' ) );
		$this->assertSame( array( 'text', 'text' ), array_column( $sections['footer']['children'], 'type' ) );

		$grid = $sections['features']['children'][1];
		$this->assertSame( 'row', $grid['layout']['direction'] );
		$this->assertSame( 3, $grid['layout']['columns'] );
		$this->assertSame( 24, $grid['layout']['gap'] );
		$this->assertCount( 3, $grid['children'] );
		$this->assertSame( array( 'image', 'heading', 'text' ), array_column( $grid['children'][0]['children'], 'type' ) );
		$this->assertSame( 3, $grid['children'][0]['children'][1]['level'] );
	}

	public function test_images_become_placeholders_with_known_size(): void {
		$images = $this->nodes_of( array_merge( ...array_column( $this->analyze()['design']['sections'], 'children' ) ), 'image' );

		$this->assertCount( 4, $images );
		foreach ( $images as $image ) {
			$this->assertTrue( $image['placeholder'] );
			$this->assertSame( 'Imagen de ejemplo', $image['alt'] );
			$this->assertSame( array( 'type', 'alt', 'placeholder', 'width', 'height' ), array_keys( $image ) );
		}
		$this->assertSame( 120, $images[0]['width'] );
		$this->assertSame( 40, $images[0]['height'] );
		$this->assertSame( 320, $images[1]['width'] );
	}

	public function test_text_is_replaced_by_filler_of_similar_length(): void {
		$sections = $this->by_role( $this->analyze()['design'] );
		$lead     = $sections['hero']['children'][1]['text'];   // Original: 84 caracteres.
		$footer   = $sections['footer']['children'][0]['text']; // Original: 37 caracteres.
		$heading  = $sections['hero']['children'][0]['text'];   // Original: 35 caracteres.

		$this->assertStringStartsWith( 'Lorem ipsum', $lead );
		$this->assertLessThanOrEqual( 84, mb_strlen( $lead ) );
		$this->assertGreaterThan( 60, mb_strlen( $lead ) );
		$this->assertLessThanOrEqual( 37, mb_strlen( $footer ) );
		$this->assertGreaterThan( 20, mb_strlen( $footer ) );
		$this->assertLessThanOrEqual( 35, mb_strlen( $heading ) );
		$this->assertGreaterThan( 12, mb_strlen( $heading ) );
		$this->assertSame( $this->analyze(), $this->analyze(), 'el relleno es determinista' );
	}

	public function test_no_source_content_leaks_into_the_output(): void {
		$json = (string) wp_json_encode( $this->analyze() );

		foreach ( self::LEAKS as $needle ) {
			$this->assertStringNotContainsString( $needle, $json, $needle );
		}
		$this->assertStringNotContainsString( 'http', $json );
		$this->assertStringNotContainsString( 'href', $json );
		$this->assertStringNotContainsString( 'src', $json );
	}

	public function test_styles_resolve_from_inline_style_blocks_and_linked_css(): void {
		$sections = $this->by_role( $this->analyze()['design'] );

		// Atributo `style` en línea.
		$this->assertSame( '#0b1d3a', $sections['header']['layout']['background']['color'] );
		$this->assertSame( array( 'top' => 16, 'right' => 24, 'bottom' => 16, 'left' => 24 ), $sections['header']['layout']['padding'] );
		// Bloque <style> (el @media se ignora).
		$hero = $sections['hero'];
		$this->assertSame( '#1a73e8', $hero['layout']['background']['color'] );
		$this->assertSame( 'center', $hero['layout']['align'] );
		$this->assertSame( array( 'top' => 80, 'right' => 24, 'bottom' => 80, 'left' => 24 ), $hero['layout']['padding'] );
		$this->assertSame( array( 'color' => '#ffffff', 'font_size' => 48, 'font_weight' => 700 ), $hero['children'][0]['style'] );
		// Hoja enlazada: var(), rgb(), !important, mayor especificidad por orden y por clase.
		$this->assertSame( array( 'color' => '#555555', 'font_size' => 20 ), $hero['children'][1]['style'] );
		$this->assertSame( '#f5f7fa', $sections['features']['layout']['background']['color'] );
		$this->assertSame( '#0b1d3a', $sections['cta']['layout']['background']['color'] );
		$this->assertSame( 20, $sections['features']['children'][1]['children'][0]['children'][1]['style']['font_size'] );
		$this->assertSame( 32, $sections['features']['children'][0]['style']['font_size'] );
		// Botón: .btn-primary (declarada después de .btn) gana sobre .btn.
		$button = $hero['children'][2]['style'];
		$this->assertSame( '#1a73e8', $button['background'] );
		$this->assertSame( '#ffffff', $button['color'] );
		$this->assertSame( 8, $button['radius'] );
		$this->assertSame( 4, $sections['cta']['children'][2]['style']['radius'] );
		// Pseudo-clases, selectores compuestos y @media del CSS enlazado no se aplican.
		$this->assertSame( 24, $sections['features']['layout']['padding']['left'] );
		$this->assertNotSame( '#ff0000', $sections['footer']['children'][1]['style']['color'] ?? null );
	}

	public function test_tokens_are_derived_from_usage(): void {
		$tokens = $this->analyze()['design']['tokens'];
		$colors = array_column( $tokens['colors'], 'value', 'role' );
		$fonts  = array_column( $tokens['fonts'], null, 'role' );

		$this->assertSame( '#1a73e8', $colors['primary'] );
		$this->assertSame( '#ff6b35', $colors['accent'] );
		$this->assertSame( '#0b1d3a', $colors['secondary'] );
		$this->assertSame( '#222222', $colors['text'] );
		$this->assertSame( '#ffffff', $colors['background'] );
		$this->assertSame( 'Poppins', $fonts['heading']['family'] );
		$this->assertSame( 700, $fonts['heading']['weight'] );
		$this->assertSame( 'Inter', $fonts['body']['family'] );
	}

	public function test_stylesheet_urls_are_absolute_deduplicated_and_capped(): void {
		$analyzer = new DesignAnalyzer();

		$this->assertSame(
			array( 'https://example.com/assets/site.css?v=3', 'https://cdn.example.org/fonts.css' ),
			$analyzer->stylesheet_urls( $this->fixture( 'landing.html' ), self::BASE )
		);

		$html = '<html><head>';
		for ( $i = 1; $i <= 9; $i++ ) {
			$html .= '<link rel="stylesheet" href="s' . $i . '.css">';
		}
		$html .= '<link rel="stylesheet" href="s1.css"><link rel="stylesheet" href="javascript:alert(1)"><link rel="stylesheet" href="data:text/css,a{}"></head><body></body></html>';
		$urls  = $analyzer->stylesheet_urls( $html, 'https://example.com/a/b/page' );

		$this->assertCount( DesignAnalyzer::MAX_STYLESHEETS, $urls );
		$this->assertSame( 'https://example.com/a/b/s1.css', $urls[0] );
		$this->assertSame( array( 'https://example.com/x.css' ), $analyzer->stylesheet_urls( '<link rel="stylesheet" href="//example.com/x.css#h">', 'https://example.com/' ) );
	}

	public function test_page_without_content_is_an_error(): void {
		$result = ( new DesignAnalyzer() )->analyze( '<html><body><script>x()</script></body></html>', 'https://example.com/', array() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_no_content', $result->get_error_code() );
	}

	public function test_dom_unavailable_returns_a_clear_error(): void {
		$result = ( new DesignAnalyzer( static fn(): bool => false ) )->analyze( $this->fixture( 'landing.html' ), self::BASE, array() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_dom_unavailable', $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function test_hostile_markup_is_inert(): void {
		$html = '<!DOCTYPE html [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><html><body><section><h1>&xxe;</h1>'
			. '<p style="background:url(http://169.254.169.254/x);color:#abc">Secret words here</p><iframe src="http://x"></iframe>'
			. '<form><input value="pw"></form></section></body></html>';
		$result = ( new DesignAnalyzer() )->analyze( $html, 'https://example.com/', array( 'p{color:#abc}@import url(http://evil/x.css);' ) );

		$this->assertIsArray( $result );
		$json = (string) wp_json_encode( $result );
		$this->assertStringNotContainsString( 'root:', $json );
		$this->assertStringNotContainsString( 'Secret', $json );
		$this->assertStringNotContainsString( 'evil', $json );
		$this->assertStringNotContainsString( '169.254', $json );
		$this->assertCount( 0, \WP_Test_State::$http_requests );
	}

	public function test_oversized_pages_are_trimmed_with_a_warning_and_stay_valid(): void {
		$html = '<html><body>';
		for ( $i = 0; $i < 60; $i++ ) {
			$html .= '<section><p>Texto ' . $i . '</p><p>Otro texto</p></section>';
		}
		$html  .= str_repeat( '<div><p>x</p><p>y</p><p>z</p></div>', 0 );
		$result = ( new DesignAnalyzer() )->analyze( $html . '</body></html>', 'https://example.com/', array() );

		$this->assertIsArray( $result );
		$this->assertCount( NeutralDesign::MAX_SECTIONS, $result['design']['sections'] );
		$this->assertNotSame( array(), $result['warnings'] );
		$this->assertIsArray( NeutralDesign::normalize( $result['design'] ) );
	}
	/** @return array{design: array<string, mixed>, warnings: list<array<string, string>>, stats: array<string, int>}|\WP_Error */
	private function analyze_html( string $html, string $css = '', string $url = 'https://example.com/', ?callable $clock = null ) {
		return ( new DesignAnalyzer( null, $clock ) )->analyze( $html, $url, '' === $css ? array() : array( $css ) );
	}

	public function test_a_font_family_that_is_source_text_does_not_come_out_verbatim(): void {
		foreach ( array( 'Visita acme-store.com', 'Llamanos al 555 1234 Acme', 'Acme_Store', 'tienda@acme', 'Uno dos tres cuatro cinco seis' ) as $family ) {
			$html = '<html><body style="font-family:\'' . $family . '\'"><section><h1 style="font-family:\'' . $family . '\'">Hola</h1><p>Mundo</p></section></body></html>';
			$out  = $this->analyze_html( $html );

			$this->assertIsArray( $out, $family );
			$json = (string) wp_json_encode( $out );
			foreach ( array( 'Visita', 'acme', 'Acme', 'Llamanos', '555', '1234', 'tienda', 'Uno dos' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $json, $family . ' / ' . $needle );
			}
			$this->assertSame( 'sans-serif', array_column( $out['design']['tokens']['fonts'], 'family', 'role' )['body'] );
		}
	}

	public function test_a_generic_family_follows_the_declared_generic_keyword(): void {
		$out = $this->analyze_html( '<html><body style="font-family:\'Hola 99\', monospace"><section><p>x</p></section></body></html>' );

		$this->assertSame( 'monospace', array_column( $out['design']['tokens']['fonts'], 'family', 'role' )['body'] );
	}

	public function test_real_font_names_survive(): void {
		$out = $this->analyze_html( '<html><body style="font-family:\'Open Sans\', sans-serif"><section><p>x</p></section></body></html>' );

		$this->assertSame( 'Open Sans', array_column( $out['design']['tokens']['fonts'], 'family', 'role' )['body'] );
	}

	public function test_var_amplification_is_bounded(): void {
		$css  = ':root{--s:' . str_repeat( 'y', 1000 ) . ';--m:' . str_repeat( 'var(--s) ', 1000 ) . '} .a{color:' . str_repeat( 'var(--m) ', 1000 ) . '}';
		$html = '<html><body><section class="a"><p class="a">Hola</p></section></body></html>';

		$limit = ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * 1048576 ) ); // phpcs:ignore
		try {
			$out = $this->analyze_html( $html, $css );
		} finally {
			ini_set( 'memory_limit', (string) $limit ); // phpcs:ignore
		}

		$this->assertIsArray( $out );
		$this->assertArrayNotHasKey( 'color', $out['design']['sections'][0]['children'][0]['style'] ?? array() );
	}

	public function test_a_var_within_the_caps_still_resolves(): void {
		$out = $this->analyze_html( '<html><body><section><p class="a">Hola</p></section></body></html>', ':root{--c:#112233;--d:var(--c)} .a{color:var(--d)}' );

		$this->assertSame( '#112233', $out['design']['sections'][0]['children'][0]['style']['color'] );
	}

	public function test_long_paths_underscore_hosts_and_ipv6_urls_do_not_fail_the_analysis(): void {
		$html = '<html><body><section><h1>Hola</h1></section></body></html>';

		foreach ( array( 'https://my_host.example.com/' . str_repeat( 'a', 600 ), 'http://[2001:db8::1]/page', 'http://[2001:db8::1]:8080/' . str_repeat( 'b', 400 ), 'https://example.com:8443/a/b?x=1#y', 'https://ejemplo.com/ñandú' ) as $url ) {
			$out = $this->analyze_html( $html, '', $url );

			$this->assertIsArray( $out, $url );
			$this->assertLessThanOrEqual( 300, strlen( $out['design']['source']['url'] ), $url );
			$this->assertStringNotContainsString( '?', $out['design']['source']['url'] );
		}
		$this->assertSame( 'my_host.example.com/a', substr( $this->analyze_html( $html, '', 'https://my_host.example.com/a' )['design']['source']['url'], 0, 21 ) );
	}

	private function many_paragraphs( int $count ): string {
		return '<html><body><section>' . str_repeat( '<p class="x">Texto de ejemplo</p>', $count ) . '</section></body></html>';
	}

	public function test_the_time_budget_stops_gracefully_with_a_warning(): void {
		$calls = 0;
		$clock = static function () use ( &$calls ): float {
			return ++$calls > 6 ? 1000.0 : 0.0;
		};

		$out = $this->analyze_html( $this->many_paragraphs( 300 ), '', 'https://example.com/', $clock );

		$this->assertIsArray( $out );
		$this->assertLessThan( 300, $out['stats']['nodes'] );
		$this->assertNotSame( array(), $out['warnings'] );
		$this->assertSame( 'design', $out['warnings'][0]['source'] );
		$this->assertSame( $out['design'], NeutralDesign::normalize( $out['design'] ) );
	}

	public function test_the_node_cap_stops_the_walk_early_and_the_design_stays_valid(): void {
		$out = $this->analyze_html( $this->many_paragraphs( 1500 ) );

		$this->assertIsArray( $out );
		$this->assertSame( NeutralDesign::MAX_NODES, $out['stats']['nodes'] );
		$this->assertNotSame( array(), $out['warnings'] );
	}

	public function test_the_node_cap_reached_inside_nested_containers_keeps_the_design_valid(): void {
		// Filas flex anidadas: cada nivel es un contenedor propio que se cierra después de que sus hijos llegan al tope.
		$row  = '<div style="display:flex">' . str_repeat( '<p>texto</p>', 200 ) . '</div>';
		$html = '<html><body><section>' . str_repeat( '<div style="display:flex;padding:8px"><div style="display:flex;margin:4px">' . $row . $row . '</div></div>', 3 ) . '</section></body></html>';

		$out = $this->analyze_html( $html );

		$this->assertIsArray( $out, 'llegar al tope dentro de contenedores no invalida el diseño' );
		$this->assertLessThanOrEqual( NeutralDesign::MAX_NODES, $out['stats']['nodes'] );
		$this->assertNotSame( array(), $out['warnings'] );
	}

	public function test_thousands_of_rules_and_elements_finish_in_bounded_time(): void {
		$css = '';
		for ( $i = 0; $i < 2500; $i++ ) {
			$css .= '.x{color:#' . sprintf( '%06x', $i + 1 ) . ';font-size:' . ( 10 + $i % 30 ) . 'px}';
		}

		$start = microtime( true );
		$out   = $this->analyze_html( $this->many_paragraphs( 6000 ), $css );
		$time  = microtime( true ) - $start;

		$this->assertIsArray( $out );
		$this->assertLessThan( 15.0, $time, 'el análisis tiene un tope de tiempo y de trabajo' );
	}
	public function test_css_parsing_counts_against_the_time_budget(): void {
		$calls = 0;
		$clock = static function () use ( &$calls ): float {
			return ++$calls > 3 ? 1000.0 : 0.0;
		};
		$css   = str_repeat( '.x{color:#ff0000}', 500 );

		$out = $this->analyze_html( $this->many_paragraphs( 3 ), $css, 'https://example.com/', $clock );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'nexo_mcp_clone_timeout', $out->get_error_code() );
	}

	public function test_an_explicit_time_budget_limits_the_analysis(): void {
		$tick  = 0.0;
		$clock = static function () use ( &$tick ): float {
			return $tick += 1.0;
		};

		$full    = ( new DesignAnalyzer( null, $clock ) )->analyze( $this->fixture( 'landing.html' ), self::BASE, array(), 1000.0 );
		$tick    = 0.0;
		$limited = ( new DesignAnalyzer( null, $clock ) )->analyze( $this->fixture( 'landing.html' ), self::BASE, array(), 4.0 );

		$this->assertIsArray( $full );
		$this->assertIsArray( $limited );
		$this->assertLessThan( $full['stats']['nodes'], $limited['stats']['nodes'] );
		$this->assertNotSame( array(), $limited['warnings'] );
	}
}
