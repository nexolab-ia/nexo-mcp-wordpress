<?php
/**
 * Traductor del diseño neutro a bloques del núcleo (S6, con S3/S4/S5).
 *
 * Cada prueba corre en su proceso: `register_block_type` (WordPress) se define sólo aquí y no debe filtrarse a otras pruebas.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\DesignMapper;
use NexoDev\NexoMCP\DesignClone\GutenbergMapper;
use NexoDev\NexoMCP\DesignClone\MapperRegistry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class DesignCloneGutenbergMapperTest extends NexoTestCase {

	private function with_block_editor(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			eval( 'function register_block_type( $type = "", $args = array() ) { return true; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $children Hijos de la sección.
	 * @param array<string, mixed>             $layout   Diseño de la sección.
	 * @return array<string, mixed>
	 */
	private function design( array $children, array $layout = array(), string $role = 'content' ): array {
		return array(
			'version'  => 1,
			'sections' => array(
				array(
					'role'     => $role,
					'layout'   => $layout + array( 'direction' => 'column', 'columns' => 1 ),
					'children' => $children,
				),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function draft( array $design ): array {
		$this->with_block_editor();
		$result = ( new GutenbergMapper() )->create_draft( $design, 'Clon' );
		$this->assertIsArray( $result );

		return $result;
	}

	private function content( int $post_id ): string {
		return (string) \WP_Test_State::$posts[ $post_id ]->post_content;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function flat( array $blocks ): array {
		$out = array();

		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				continue;
			}

			$out[] = $block;
			$out   = array_merge( $out, $this->flat( $block['innerBlocks'] ) );
		}

		return $out;
	}

	/**
	 * @return list<string>
	 */
	private function names( string $content ): array {
		return array_column( $this->flat( parse_blocks( $content ) ), 'blockName' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_contrato_del_traductor(): void {
		$mapper = new GutenbergMapper();

		$this->assertInstanceOf( DesignMapper::class, $mapper );
		$this->assertSame( 'gutenberg', $mapper->slug() );
		$this->assertSame( 'gutenberg', $mapper->builder_slug() );
		$this->assertNotSame( '', $mapper->label() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_available_depende_del_editor_de_bloques(): void {
		$this->assertFalse( ( new GutenbergMapper() )->available() );

		$this->with_block_editor();

		$this->assertTrue( ( new GutenbergMapper() )->available() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_sin_editor_de_bloques_devuelve_error_y_no_escribe(): void {
		$result = ( new GutenbergMapper() )->create_draft( $this->design( array( array( 'type' => 'divider' ) ) ), 'Clon' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seccion_es_un_grupo_con_fondo_y_relleno(): void {
		$design                                 = $this->design(
			array( array( 'type' => 'divider' ) ),
			array(
				'padding'    => array( 'top' => 80, 'right' => 24, 'bottom' => 80, 'left' => 24 ),
				'background' => array( 'color' => '#1a73e8' ),
				'gap'        => 16,
			)
		);
		$content                                = $this->content( $this->draft( $design )['post_id'] );
		$group                                  = parse_blocks( $content )[0];

		$this->assertSame( 'core/group', $group['blockName'] );
		$this->assertSame( '#1a73e8', $group['attrs']['style']['color']['background'] );
		$this->assertSame( '80px', $group['attrs']['style']['spacing']['padding']['top'] );
		$this->assertSame( '24px', $group['attrs']['style']['spacing']['padding']['left'] );
		$this->assertSame( '16px', $group['attrs']['style']['spacing']['blockGap'] );
		$this->assertSame( 'constrained', $group['attrs']['layout']['type'] );
		$this->assertStringContainsString( '<div class="wp-block-group has-background" style="background-color:#1a73e8;padding-top:80px;padding-right:24px;padding-bottom:80px;padding-left:24px">', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seccion_con_columnas_aplica_relleno_y_fondo_una_sola_vez(): void {
		$design  = $this->design(
			array( array( 'type' => 'divider' ), array( 'type' => 'divider' ), array( 'type' => 'divider' ) ),
			array(
				'direction'  => 'row',
				'columns'    => 3,
				'padding'    => array( 'top' => 80, 'right' => 24, 'bottom' => 80, 'left' => 24 ),
				'background' => array( 'color' => '#1a73e8' ),
			)
		);
		$content = $this->content( $this->draft( $design )['post_id'] );

		$this->assertSame( 1, substr_count( $content, 'background-color:#1a73e8' ) );
		$this->assertSame( 1, substr_count( $content, 'padding-top:80px' ) );
		$this->assertSame( 1, substr_count( $content, '"background":"#1a73e8"' ) );
		$this->assertSame( 'core/group', parse_blocks( $content )[0]['blockName'] );
		$this->assertSame( 'core/columns', parse_blocks( $content )[0]['innerBlocks'][0]['blockName'] );
		$this->assertArrayNotHasKey( 'style', parse_blocks( $content )[0]['innerBlocks'][0]['attrs'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_seccion_en_fila_usa_flex_y_header_footer_usan_su_etiqueta(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'divider' ) ), array( 'direction' => 'row', 'align' => 'center' ), 'header' ) )['post_id'] );
		$group   = parse_blocks( $content )[0];

		$this->assertSame( 'flex', $group['attrs']['layout']['type'] );
		$this->assertSame( 'horizontal', $group['attrs']['layout']['orientation'] );
		$this->assertSame( 'center', $group['attrs']['layout']['justifyContent'] );
		$this->assertSame( 'header', $group['attrs']['tagName'] );
		$this->assertStringContainsString( '<header class="wp-block-group">', $content );
		$this->assertStringContainsString( '</header>', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_heading_con_nivel_y_estilo(): void {
		$content = $this->content(
			$this->draft(
				$this->design(
					array(
						array( 'type' => 'heading', 'level' => 1, 'text' => 'Lorem ipsum', 'style' => array( 'color' => '#ffffff', 'font_size' => 48, 'font_weight' => 700, 'text_align' => 'center' ) ),
						array( 'type' => 'heading', 'level' => 2, 'text' => 'Dos' ),
					)
				)
			)['post_id']
		);
		$headings = array_values( array_filter( $this->flat( parse_blocks( $content ) ), static fn( array $b ): bool => 'core/heading' === $b['blockName'] ) );

		$this->assertCount( 2, $headings );
		$this->assertSame( 1, $headings[0]['attrs']['level'] );
		$this->assertSame( 'center', $headings[0]['attrs']['textAlign'] );
		$this->assertSame( '#ffffff', $headings[0]['attrs']['style']['color']['text'] );
		$this->assertSame( '48px', $headings[0]['attrs']['style']['typography']['fontSize'] );
		$this->assertSame( '700', $headings[0]['attrs']['style']['typography']['fontWeight'] );
		$this->assertStringContainsString( '<h1 class="wp-block-heading has-text-align-center has-text-color" style="color:#ffffff;font-size:48px;font-weight:700">Lorem ipsum</h1>', $content );
		$this->assertArrayNotHasKey( 'level', $headings[1]['attrs'] );
		$this->assertStringContainsString( '<h2 class="wp-block-heading">Dos</h2>', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_text_es_un_parrafo(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'text', 'text' => 'Texto más', 'style' => array( 'text_align' => 'right', 'margin' => array( 'top' => 0, 'right' => 0, 'bottom' => 12, 'left' => 0 ) ) ) ) ) )['post_id'] );

		$this->assertContains( 'core/paragraph', $this->names( $content ) );
		$this->assertStringContainsString( '<p class="has-text-align-right" style="margin-top:0px;margin-right:0px;margin-bottom:12px;margin-left:0px">Texto más</p>', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_button_es_buttons_y_button_sin_enlace(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'button', 'text' => 'Lorem ipsum', 'style' => array( 'background' => '#ff6b35', 'radius' => 6 ) ) ) ) )['post_id'] );
		$blocks  = $this->flat( parse_blocks( $content ) );

		$this->assertSame( array( 'core/group', 'core/buttons', 'core/button' ), array_column( $blocks, 'blockName' ) );
		$this->assertSame( '#ff6b35', $blocks[2]['attrs']['style']['color']['background'] );
		$this->assertSame( '6px', $blocks[2]['attrs']['style']['border']['radius'] );
		$this->assertStringContainsString( '<div class="wp-block-button"><a class="wp-block-button__link has-background wp-element-button" style="background-color:#ff6b35;border-radius:6px">Lorem ipsum</a></div>', $content );
		$this->assertStringNotContainsString( 'href', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_image_es_una_figura_sin_src(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'image', 'alt' => 'Imagen de ejemplo', 'placeholder' => true, 'width' => 320, 'height' => 200 ) ) ) )['post_id'] );
		$blocks  = $this->flat( parse_blocks( $content ) );

		$this->assertSame( 'core/image', $blocks[1]['blockName'] );
		$this->assertSame( '320px', $blocks[1]['attrs']['width'] );
		$this->assertSame( '200px', $blocks[1]['attrs']['height'] );
		$this->assertStringContainsString( '<figure class="wp-block-image"><img alt="Imagen de ejemplo" style="width:320px;height:200px"/></figure>', $content );
		$this->assertStringNotContainsString( 'src', $content );
		$this->assertStringNotContainsString( '"url"', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_divider_y_spacer(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'divider' ), array( 'type' => 'spacer', 'height' => 24 ) ) ) )['post_id'] );
		$blocks  = $this->flat( parse_blocks( $content ) );

		$this->assertSame( array( 'core/group', 'core/separator', 'core/spacer' ), array_column( $blocks, 'blockName' ) );
		$this->assertSame( '24px', $blocks[2]['attrs']['height'] );
		$this->assertStringContainsString( '<hr class="wp-block-separator has-alpha-channel-opacity"/>', $content );
		$this->assertStringContainsString( '<div style="height:24px" aria-hidden="true" class="wp-block-spacer"></div>', $content );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_contenedor_con_columnas_anidadas(): void {
		$design  = $this->design(
			array(
				array(
					'type'     => 'container',
					'layout'   => array( 'direction' => 'row', 'columns' => 3, 'gap' => 24 ),
					'children' => array(
						array( 'type' => 'heading', 'level' => 3, 'text' => 'Uno' ),
						array( 'type' => 'text', 'text' => 'Dos' ),
						array(
							'type'     => 'container',
							'layout'   => array( 'direction' => 'row', 'columns' => 2 ),
							'children' => array( array( 'type' => 'divider' ), array( 'type' => 'divider' ) ),
						),
						array( 'type' => 'text', 'text' => 'Cuatro' ),
					),
				),
			)
		);
		$content = $this->content( $this->draft( $design )['post_id'] );
		$names   = $this->names( $content );

		$this->assertSame(
			array( 'core/group', 'core/columns', 'core/column', 'core/heading', 'core/paragraph', 'core/column', 'core/paragraph', 'core/column', 'core/columns', 'core/column', 'core/separator', 'core/column', 'core/separator' ),
			$names
		);
		$columns = $this->flat( parse_blocks( $content ) )[1];
		$this->assertSame( '24px', $columns['attrs']['style']['spacing']['blockGap']['left'] );
		$this->assertCount( 3, $columns['innerBlocks'] );
		$this->assertSame( 'core/heading', $columns['innerBlocks'][0]['innerBlocks'][0]['blockName'] );
		$this->assertCount( 2, $columns['innerBlocks'][0]['innerBlocks'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_contenedor_sin_columnas_es_un_grupo_flex(): void {
		$content = $this->content( $this->draft( $this->design( array( array( 'type' => 'container', 'layout' => array( 'direction' => 'row', 'columns' => 1, 'gap' => 8 ), 'children' => array( array( 'type' => 'divider' ) ) ) ) ) )['post_id'] );
		$inner   = $this->flat( parse_blocks( $content ) )[1];

		$this->assertSame( 'core/group', $inner['blockName'] );
		$this->assertSame( 'flex', $inner['attrs']['layout']['type'] );
		$this->assertSame( 'core/separator', $inner['innerBlocks'][0]['blockName'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_el_contenido_no_lleva_src_href_ni_url_de_origen(): void {
		$design                    = $this->design(
			array(
				array( 'type' => 'image', 'alt' => 'Imagen de ejemplo', 'placeholder' => true ),
				array( 'type' => 'button', 'text' => 'Lorem' ),
				array( 'type' => 'text', 'text' => 'Lorem ipsum' ),
			)
		);
		$design['source']          = array( 'url' => 'origen.example/landing' );
		$design['sections'][0]['layout']['background'] = array( 'image_placeholder' => true );
		$content                   = $this->content( $this->draft( $design )['post_id'] );

		foreach ( array( 'src=', 'href=', 'http', 'origen.example', 'url(' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $content, $needle );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_el_marcado_se_reparsea_y_se_reserializa_igual(): void {
		$design = $this->design(
			array(
				array( 'type' => 'heading', 'level' => 3, 'text' => 'A "B" & C', 'style' => array( 'color' => '#222222' ) ),
				array( 'type' => 'text', 'text' => 'Texto' ),
				array( 'type' => 'button', 'text' => 'Lorem' ),
				array( 'type' => 'image', 'alt' => 'Imagen de ejemplo', 'placeholder' => true ),
				array( 'type' => 'container', 'layout' => array( 'direction' => 'row', 'columns' => 2 ), 'children' => array( array( 'type' => 'divider' ), array( 'type' => 'spacer', 'height' => 8 ) ) ),
			),
			array( 'background' => array( 'color' => '#eeeeee' ) )
		);
		$content = $this->content( $this->draft( $design )['post_id'] );
		$blocks  = parse_blocks( $content );

		$this->assertSame( $content, serialize_blocks( $blocks ) );
		$this->assertNotContains( null, array_column( $blocks, 'blockName' ) );
		$this->assertSame( 1, count( $blocks ) );
		$this->assertSame( substr_count( $content, '<!-- wp:' ), substr_count( $content, '<!-- /wp:' ) + substr_count( $content, '/-->' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_crea_un_borrador_nuevo_y_no_toca_las_paginas_existentes(): void {
		$this->with_block_editor();
		$existing = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Inicio', 'post_content' => 'Original' ) );
		$before   = \WP_Test_State::$posts[ $existing ]->post_content;

		$result = ( new GutenbergMapper() )->create_draft( $this->design( array( array( 'type' => 'divider' ), array( 'type' => 'oculto' ) ) ), ' Mi página ' );

		$this->assertIsArray( $result );
		$this->assertNotSame( $existing, $result['post_id'] );
		$post = \WP_Test_State::$posts[ $result['post_id'] ];
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( 'page', $post->post_type );
		$this->assertSame( 'Mi página', $post->post_title );
		$this->assertCount( 2, \WP_Test_State::$posts );
		$this->assertSame( 'Original', \WP_Test_State::$posts[ $existing ]->post_content );
		$this->assertSame( $before, \WP_Test_State::$posts[ $existing ]->post_content );
		$this->assertSame( 'publish', \WP_Test_State::$posts[ $existing ]->post_status );
		$this->assertSame( 'gutenberg', $result['builder'] );
		$this->assertSame( array( 'post_id', 'edit_url', 'builder', 'warnings', 'stats' ), array_keys( $result ) );
		$this->assertStringContainsString( 'post=' . $result['post_id'] . '&action=edit', $result['edit_url'] );
		$this->assertSame( array( 'nodes' => 2, 'dropped' => 1 ), $result['stats'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertSame( 'gutenberg', $result['warnings'][0]['source'] );
		$this->assertStringContainsString( 'oculto', $result['warnings'][0]['message'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_si_falla_la_insercion_devuelve_el_error_y_no_queda_nada(): void {
		$this->with_block_editor();
		\WP_Test_State::$fail_insert_post = true;

		$result = ( new GutenbergMapper() )->create_draft( $this->design( array( array( 'type' => 'divider' ) ) ), 'Clon' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'db_insert_error', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_un_diseno_sin_secciones_no_escribe_nada(): void {
		$this->with_block_editor();

		$result = ( new GutenbergMapper() )->create_draft( array( 'version' => 1, 'sections' => array() ), 'Clon' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_empty_design', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_propuesta_global_sin_llamadas_y_sin_escribir(): void {
		$before   = \WP_Test_State::$options;
		$proposal = ( new GutenbergMapper() )->global_styles_proposal(
			array(
				'colors' => array( array( 'role' => 'primary', 'value' => '#1a73e8' ), array( 'role' => 'text', 'value' => '#222222' ) ),
				'fonts'  => array( array( 'role' => 'heading', 'family' => 'Poppins', 'weight' => 700 ), array( 'role' => 'body', 'family' => 'Inter' ) ),
			)
		);

		$this->assertSame( array( 'builder', 'colors', 'fonts', 'apply', 'note' ), array_keys( $proposal ) );
		$this->assertSame( 'gutenberg', $proposal['builder'] );
		$this->assertSame( array( array( 'role' => 'primary', 'value' => '#1a73e8' ), array( 'role' => 'text', 'value' => '#222222' ) ), $proposal['colors'] );
		$this->assertSame( array( array( 'role' => 'heading', 'family' => 'Poppins', 'weight' => 700 ), array( 'role' => 'body', 'family' => 'Inter' ) ), $proposal['fonts'] );
		$this->assertSame( array(), $proposal['apply'] );
		$this->assertStringContainsString( 'Editor › Estilos', $proposal['note'] );
		$this->assertSame( $before, \WP_Test_State::$options );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_el_registro_elige_gutenberg_cuando_es_el_unico_usable(): void {
		$this->with_block_editor();
		$registry = new MapperRegistry( static fn(): array => array( 'gutenberg' ) );

		$mapper = $registry->resolve();

		$this->assertInstanceOf( GutenbergMapper::class, $mapper );
		$this->assertInstanceOf( GutenbergMapper::class, $registry->resolve( 'gutenberg' ) );
		$this->assertInstanceOf( \WP_Error::class, ( new MapperRegistry( static fn(): array => array( 'divi' ) ) )->resolve() );
	}
}
