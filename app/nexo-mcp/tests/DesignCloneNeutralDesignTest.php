<?php
/**
 * Pruebas del formato neutro de diseño del clonado (S4, S7).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\NeutralDesign;

/**
 * Cada regla del validador por la interfaz pública `NeutralDesign::normalize()`.
 */
final class DesignCloneNeutralDesignTest extends NexoTestCase {

	/**
	 * @param array<string, mixed> $overrides Cambios de primer nivel.
	 * @return array<string, mixed>
	 */
	private function design( array $overrides = array() ): array {
		return array_replace(
			array(
				'version' => 1,
				'source'  => array( 'url' => 'example.com/landing', 'title_placeholder' => 'Página de ejemplo' ),
				'tokens'  => array(
					'colors' => array( array( 'role' => 'primary', 'value' => '#1A73E8' ), array( 'role' => 'text', 'value' => '#222' ) ),
					'fonts'  => array( array( 'role' => 'heading', 'family' => 'Poppins', 'weight' => 700 ), array( 'role' => 'body', 'family' => 'Inter' ) ),
				),
				'sections' => array(
					array(
						'role'     => 'hero',
						'layout'   => array( 'direction' => 'column', 'columns' => 1, 'gap' => 16, 'align' => 'center', 'background' => array( 'color' => '#FFF' ) ),
						'children' => array(
							array( 'type' => 'heading', 'level' => 1, 'text' => 'Lorem ipsum', 'style' => array( 'color' => '#ffffff', 'font_size' => 48 ) ),
							array( 'type' => 'text', 'text' => 'Dolor sit amet' ),
							array( 'type' => 'button', 'text' => 'Lorem', 'style' => array( 'background' => '#1a73e8', 'radius' => 8 ) ),
							array( 'type' => 'image', 'alt' => 'Imagen de ejemplo', 'width' => 320, 'height' => 200, 'placeholder' => true ),
							array( 'type' => 'divider' ),
							array( 'type' => 'spacer', 'height' => 24 ),
						),
					),
				),
			),
			$overrides
		);
	}

	private function assert_invalid( $result, string $path_fragment = '' ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_design_invalid', $result->get_error_code() );
		$this->assertStringContainsString( $path_fragment, $result->get_error_message() );
		$this->assertStringContainsString( $path_fragment, (string) ( $result->get_error_data()['path'] ?? '' ) );
	}

	/** @return array<string, mixed> Contenedor anidado `$levels` veces dentro de la sección. */
	private function nested( int $levels ): array {
		$children = array( array( 'type' => 'text', 'text' => 'Lorem' ) );
		for ( $i = 0; $i < $levels; $i++ ) {
			$children = array( array( 'type' => 'container', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => $children ) );
		}
		$design                         = $this->design();
		$design['sections'][0]['children'] = $children;
		return $design;
	}

	public function test_a_valid_design_is_normalized_and_json_serializable(): void {
		$out = NeutralDesign::normalize( $this->design() );

		$this->assertIsArray( $out );
		$this->assertSame( '#1a73e8', $out['tokens']['colors'][0]['value'] );
		$this->assertSame( '#222222', $out['tokens']['colors'][1]['value'] );
		$this->assertSame( '#ffffff', $out['sections'][0]['layout']['background']['color'] );
		$this->assertSame( $out, NeutralDesign::normalize( $out ), 'normalizar es idempotente' );
		$this->assertSame( $out, json_decode( (string) wp_json_encode( $out ), true ) );
	}

	public function test_non_hex_colors_are_rejected_everywhere(): void {
		$bad = $this->design();
		$bad['tokens']['colors'][0]['value'] = 'red';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'tokens.colors.0.value' );

		$bad = $this->design();
		$bad['sections'][0]['children'][0]['style']['color'] = 'rgb(1,2,3)';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'sections.0.children.0.style.color' );

		$bad = $this->design();
		$bad['sections'][0]['layout']['background']['color'] = '#12345';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'layout.background.color' );
	}

	public function test_unknown_types_roles_and_keys_are_rejected(): void {
		$bad = $this->design();
		$bad['sections'][0]['children'][1]['type'] = 'video';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'sections.0.children.1.type' );

		$bad = $this->design();
		$bad['sections'][0]['role'] = 'sidebar';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'sections.0.role' );

		$bad = $this->design();
		$bad['sections'][0]['children'][1]['href'] = 'https://example.com';
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'sections.0.children.1.href' );

		$bad = $this->design( array( 'version' => 2 ) );
		$this->assert_invalid( NeutralDesign::normalize( $bad ), 'version' );
	}

	public function test_bad_value_types_are_rejected(): void {
		$cases = array(
			'sections.0.children.0.level'   => array( 0, 'level', 7 ),
			'sections.0.layout.columns'     => array( 'layout', 'columns', '3' ),
			'sections.0.children.2.text'    => array( 2, 'text', 123 ),
			'sections.0.children.3.placeholder' => array( 3, 'placeholder', false ),
			'sections.0.children.5.height'  => array( 5, 'height', -4 ),
			'sections.0.children.0.style.font_weight' => array( 0, 'style.font_weight', 450 ),
		);
		foreach ( $cases as $path => $case ) {
			$bad = $this->design();
			if ( 'layout' === $case[0] ) {
				$bad['sections'][0]['layout'][ $case[1] ] = $case[2];
			} elseif ( 'style.font_weight' === $case[1] ) {
				$bad['sections'][0]['children'][ $case[0] ]['style']['font_weight'] = $case[2];
			} else {
				$bad['sections'][0]['children'][ $case[0] ][ $case[1] ] = $case[2];
			}
			$this->assert_invalid( NeutralDesign::normalize( $bad ), $path );
		}
	}

	public function test_source_url_must_be_host_and_path_only(): void {
		foreach ( array( 'https://example.com/a', 'example.com/a?x=1', 'example.com/a#frag', '' ) as $url ) {
			$bad                     = $this->design();
			$bad['source']['url']    = $url;
			$this->assert_invalid( NeutralDesign::normalize( $bad ), 'source.url' );
		}
	}

	public function test_depth_is_capped(): void {
		$this->assertIsArray( NeutralDesign::normalize( $this->nested( NeutralDesign::MAX_DEPTH - 1 ) ) );
		$this->assert_invalid( NeutralDesign::normalize( $this->nested( NeutralDesign::MAX_DEPTH ) ), 'children' );
	}

	public function test_sections_and_nodes_are_capped(): void {
		$one = $this->design()['sections'][0];

		$ok               = $this->design();
		$ok['sections']   = array_fill( 0, NeutralDesign::MAX_SECTIONS, $one );
		$ok['sections']   = array_map( static fn( array $s ): array => array( 'role' => 'generic', 'layout' => $s['layout'], 'children' => array( array( 'type' => 'divider' ) ) ), $ok['sections'] );
		$this->assertIsArray( NeutralDesign::normalize( $ok ) );

		$ok['sections'][] = $ok['sections'][0];
		$this->assert_invalid( NeutralDesign::normalize( $ok ), 'sections' );

		$many             = $this->design();
		$many['sections'][0]['children'] = array_fill( 0, NeutralDesign::MAX_NODES, array( 'type' => 'divider' ) );
		$this->assertIsArray( NeutralDesign::normalize( $many ) );
		$many['sections'][0]['children'][] = array( 'type' => 'divider' );
		$this->assert_invalid( NeutralDesign::normalize( $many ), 'sections' );
	}

	public function test_empty_or_non_array_input_is_rejected(): void {
		$this->assert_invalid( NeutralDesign::normalize( 'nope' ) );
		$this->assert_invalid( NeutralDesign::normalize( $this->design( array( 'sections' => array() ) ) ), 'sections' );
	}
}
