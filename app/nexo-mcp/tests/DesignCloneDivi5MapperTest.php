<?php
/**
 * Traductor del diseño neutro a Divi 5 (S3, S4, S5, S6).
 *
 * Corre en un proceso aparte porque define `ET_BUILDER_5_DIR` (una constante no se puede quitar).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Builders\Divi5PageCreator;
use NexoDev\NexoMCP\Builders\Divi5Tree;
use NexoDev\NexoMCP\Builders\DiviTreeValidator;
use NexoDev\NexoMCP\DesignClone\DesignMapper;
use NexoDev\NexoMCP\DesignClone\Divi5Mapper;
use NexoDev\NexoMCP\DesignClone\MapperRegistry;
use NexoDev\NexoMCP\DesignClone\NeutralDesign;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DesignCloneDivi5MapperTest extends NexoTestCase {

	private function mapper( bool $active = true ): Divi5Mapper {
		$validator = new DiviTreeValidator( static fn( string $name ): bool => 'gallery' === $name );
		$creator   = new Divi5PageCreator( $validator, static fn(): bool => $active, static fn(): string => '5.19.1' );

		return new Divi5Mapper( $creator, $validator, static fn(): bool => $active );
	}

	/**
	 * @param array<int, array<string, mixed>>|null $sections Secciones (por omisión, el diseño de ejemplo).
	 * @return array<string, mixed>
	 */
	private function design( ?array $sections = null ): array {
		$design = NeutralDesign::normalize(
			array(
				'version'  => 1,
				'source'   => array(
					'url'               => 'example.com/landing',
					'title_placeholder' => 'Página de ejemplo',
				),
				'tokens'   => array(
					'colors' => array(
						array( 'role' => 'primary', 'value' => '#1a73e8' ),
						array( 'role' => 'secondary', 'value' => '#ff6b35' ),
						array( 'role' => 'text', 'value' => '#222222' ),
						array( 'role' => 'muted', 'value' => '#999999' ),
					),
					'fonts'  => array(
						array( 'role' => 'heading', 'family' => 'Poppins', 'weight' => 700 ),
						array( 'role' => 'body', 'family' => 'Inter' ),
					),
				),
				'sections' => $sections ?? array(
					array(
						'role'     => 'hero',
						'layout'   => array(
							'direction'  => 'column',
							'columns'    => 1,
							'align'      => 'center',
							'padding'    => array( 'top' => 80, 'right' => 24, 'bottom' => 80, 'left' => 24 ),
							'background' => array( 'color' => '#1a73e8' ),
						),
						'children' => array(
							array( 'type' => 'heading', 'level' => 1, 'text' => 'Lorem ipsum dolor', 'style' => array( 'color' => '#ffffff', 'font_size' => 48, 'font_weight' => 700 ) ),
							array( 'type' => 'text', 'text' => 'Lorem ipsum dolor sit amet.', 'style' => array( 'font_size' => 18 ) ),
							array( 'type' => 'button', 'text' => 'Lorem ipsum', 'style' => array( 'background' => '#ff6b35', 'color' => '#ffffff', 'radius' => 6 ) ),
							array( 'type' => 'image', 'alt' => 'Imagen de ejemplo', 'placeholder' => true, 'width' => 320, 'height' => 200 ),
							array( 'type' => 'divider' ),
							array( 'type' => 'spacer', 'height' => 24 ),
						),
					),
					array(
						'role'     => 'features',
						'layout'   => array( 'direction' => 'row', 'columns' => 3, 'gap' => 24 ),
						'children' => array(
							array( 'type' => 'container', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => array( array( 'type' => 'heading', 'level' => 3, 'text' => 'Uno' ), array( 'type' => 'text', 'text' => 'Lorem.' ) ) ),
							array( 'type' => 'container', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => array( array( 'type' => 'heading', 'level' => 3, 'text' => 'Dos' ), array( 'type' => 'text', 'text' => 'Lorem.' ) ) ),
							array( 'type' => 'container', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => array( array( 'type' => 'heading', 'level' => 3, 'text' => 'Tres' ), array( 'type' => 'text', 'text' => 'Lorem.' ) ) ),
						),
					),
				),
			)
		);
		$this->assertIsArray( $design );

		return $design;
	}

	/**
	 * @param array<string, mixed> $result Resultado de create_draft().
	 * @return array<int, array<string, mixed>>
	 */
	private function tree( array $result ): array {
		$post = get_post( (int) $result['post_id'] );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return Divi5Tree::build( $post->post_content );
	}

	private function content( int $id ): string {
		$post = get_post( $id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $post->post_content;
	}

	/**
	 * @param array<int, array<string, mixed>> $nodes Árbol.
	 * @return array<int, string>
	 */
	private function types( array $nodes ): array {
		$out = array();

		foreach ( $nodes as $node ) {
			$out[] = (string) $node['type'];
			array_push( $out, ...$this->types( (array) ( $node['children'] ?? array() ) ) );
		}

		return $out;
	}

	private function snapshot(): string {
		return serialize( array( \WP_Test_State::$posts, \WP_Test_State::$meta, \WP_Test_State::$options ) );
	}

	public function test_identity_and_contract(): void {
		$mapper = $this->mapper();

		$this->assertInstanceOf( DesignMapper::class, $mapper );
		$this->assertSame( 'divi5', $mapper->slug() );
		$this->assertSame( 'divi5', $mapper->builder_slug() );
		$this->assertSame( 'Divi 5', $mapper->label() );
		$this->assertInstanceOf( Divi5Mapper::class, new Divi5Mapper() );
	}

	public function test_available_only_when_divi_5_is_installed(): void {
		$this->assertFalse( ( new Divi5Mapper() )->available(), 'sin ET_BUILDER_5_DIR' );
		$this->assertTrue( $this->mapper( true )->available() );
		$this->assertFalse( $this->mapper( false )->available() );

		define( 'ET_BUILDER_5_DIR', '/tmp/divi5' );

		$this->assertTrue( ( new Divi5Mapper() )->available(), 'con ET_BUILDER_5_DIR' );
	}

	public function test_without_divi_5_it_writes_nothing(): void {
		$before = $this->snapshot();
		$result = $this->mapper( false )->create_draft( $this->design(), 'Clon' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_divi5_required', $result->get_error_code() );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_every_node_type_is_mapped_and_validated(): void {
		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$types = $this->types( $this->tree( $result ) );

		foreach ( array( 'divi/placeholder', 'divi/section', 'divi/row', 'divi/column', 'divi/heading', 'divi/text', 'divi/button', 'divi/image', 'divi/divider' ) as $type ) {
			$this->assertContains( $type, $types, $type );
		}

		$content = $this->content( (int) $result['post_id'] );
		$this->assertStringContainsString( '"headingLevel":"h1"', str_replace( ' ', '', $content ) );
		$this->assertStringContainsString( 'Lorem ipsum dolor', $content );
		$this->assertStringContainsString( '"color":"#1a73e8"', $content );
		$this->assertStringContainsString( '"top":"80px"', $content );
		$this->assertSame( 'divi5', $result['builder'] );
		$this->assertSame( array(), $result['warnings'] );
		$this->assertSame( 0, $result['stats']['dropped'] );
		$this->assertGreaterThan( 10, $result['stats']['nodes'] );
	}

	public function test_edit_url_is_the_preview_url_with_et_fb(): void {
		// El stub de `add_query_arg()` ignora los argumentos: se usa una versión real sólo en este espacio de nombres.
		eval( 'namespace NexoDev\\NexoMCP\\DesignClone; function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( $url, "?" ) ? "?" : "&" ) . $key . "=" . $value; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.test/?p=' . $result['post_id'] . '&preview=true&et_fb=1', $result['edit_url'] );
	}

	public function test_edit_url_falls_back_to_the_admin_editor_without_a_preview_url(): void {
		eval( 'namespace NexoDev\\NexoMCP\\Builders; function get_preview_post_link( $post = null ) { return null; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.test/wp-admin/post.php?post=' . $result['post_id'] . '&action=edit', $result['edit_url'] );
	}

	public function test_a_spacer_is_a_hidden_divider_with_padding(): void {
		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$content = $this->content( (int) $result['post_id'] );

		$this->assertStringContainsString( '"show":"off"', str_replace( ' ', '', $content ) );
		$this->assertStringContainsString( '"top":"24px"', $content );
	}

	public function test_row_columns_become_that_many_columns(): void {
		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$content = $this->content( (int) $result['post_id'] );
		$tree    = $this->tree( $result );
		$rows    = $tree[0]['children'][1]['children'];

		$this->assertCount( 1, $rows );
		$this->assertCount( 3, $rows[0]['children'] );
		$this->assertSame( 3, substr_count( $content, '"1_3"' ) );
		$this->assertSame( 1, substr_count( $content, '"4_4"' ), 'la sección de una columna' );

		foreach ( $rows[0]['children'] as $column ) {
			$this->assertSame( array( 'divi/heading', 'divi/text' ), array_column( $column['children'], 'type' ) );
		}
	}

	public function test_more_than_six_columns_are_capped_with_a_warning(): void {
		$children = array();

		for ( $i = 0; $i < 8; $i++ ) {
			$children[] = array( 'type' => 'text', 'text' => 'Lorem' );
		}

		$design = $this->design( array( array( 'role' => 'content', 'layout' => array( 'direction' => 'row', 'columns' => 8 ), 'children' => $children ) ) );
		$result = $this->mapper()->create_draft( $design, 'Clon' );

		$this->assertIsArray( $result );
		$this->assertCount( 6, $this->tree( $result )[0]['children'][0]['children'][0]['children'] );
		$this->assertStringContainsString( 'hasta 6 columnas', $result['warnings'][0]['message'] );
		$this->assertSame( 'divi5', $result['warnings'][0]['source'] );
	}

	public function test_nested_containers_get_their_own_rows(): void {
		$inner  = array( 'type' => 'container', 'layout' => array( 'direction' => 'row', 'columns' => 2, 'background' => array( 'color' => '#eeeeee' ) ), 'children' => array( array( 'type' => 'text', 'text' => 'A' ), array( 'type' => 'text', 'text' => 'B' ) ) );
		$design = $this->design( array( array( 'role' => 'content', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => array( array( 'type' => 'heading', 'level' => 2, 'text' => 'T' ), $inner, array( 'type' => 'text', 'text' => 'C' ) ) ) ) );
		$result = $this->mapper()->create_draft( $design, 'Clon' );

		$this->assertIsArray( $result );
		$rows = $this->tree( $result )[0]['children'][0]['children'];

		$this->assertCount( 3, $rows );
		$this->assertCount( 1, $rows[0]['children'] );
		$this->assertCount( 2, $rows[1]['children'] );
		$this->assertStringContainsString( '#eeeeee', $this->content( (int) $result['post_id'] ) );
	}

	public function test_images_and_buttons_carry_no_source_url_or_link(): void {
		$result = $this->mapper()->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $result );
		$content = $this->content( (int) $result['post_id'] );

		$this->assertStringContainsString( 'wp:divi/image', $content );
		$this->assertStringContainsString( 'wp:divi/button', $content );
		$this->assertStringNotContainsString( 'linkUrl', $content );
		$this->assertStringNotContainsString( '"src"', $content );
		$this->assertStringNotContainsString( 'http', $content );
		$this->assertStringNotContainsString( 'example.com', $content );
	}

	public function test_it_always_creates_a_new_draft_and_leaves_existing_posts_alone(): void {
		\WP_Test_State::$posts[100] = new \WP_Post( array( 'ID' => 100, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Inicio', 'post_content' => 'Original' ) );
		$before = serialize( \WP_Test_State::$posts[100] );
		$mapper = $this->mapper();

		$first  = $mapper->create_draft( $this->design(), 'Clon' );
		$second = $mapper->create_draft( $this->design(), 'Clon' );

		$this->assertIsArray( $first );
		$this->assertIsArray( $second );
		$this->assertNotSame( $first['post_id'], $second['post_id'] );
		$this->assertNotSame( 100, $first['post_id'] );
		$this->assertSame( 'draft', get_post( (int) $first['post_id'] )->post_status ); // @phpstan-ignore-line
		$this->assertSame( 'page', get_post( (int) $first['post_id'] )->post_type ); // @phpstan-ignore-line
		$this->assertSame( 'Clon', get_post( (int) $first['post_id'] )->post_title ); // @phpstan-ignore-line
		$this->assertSame( $before, serialize( \WP_Test_State::$posts[100] ), 'la página existente no cambia' );
		$this->assertCount( 3, \WP_Test_State::$posts );
	}

	public function test_a_node_the_validator_rejects_is_dropped_with_a_warning_and_the_page_is_still_created(): void {
		$design = $this->design(
			array(
				array(
					'role'     => 'content',
					'layout'   => array( 'direction' => 'column', 'columns' => 1 ),
					'children' => array(
						array( 'type' => 'text', 'text' => 'Bueno' ),
						array( 'type' => 'text', 'text' => '[gallery ids="1"]' ),
					),
				),
			)
		);
		$result = $this->mapper()->create_draft( $design, 'Clon' );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['stats']['dropped'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( 'sections[0].children[0].children[0].children[1]', $result['warnings'][0]['message'] );
		$this->assertStringContainsString( 'divi/text', $result['warnings'][0]['message'] );
		$content = $this->content( (int) $result['post_id'] );
		$this->assertStringContainsString( 'Bueno', $content );
		$this->assertStringNotContainsString( 'gallery', $content );
	}

	public function test_a_style_the_validator_rejects_is_dropped_but_the_node_stays(): void {
		$design                                                  = $this->design();
		$design['sections'][0]['children'][0]['style']['color'] = 'rojo';
		$result = $this->mapper()->create_draft( $design, 'Clon' );

		$this->assertIsArray( $result );
		$this->assertSame( 0, $result['stats']['dropped'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( 'se omitieron los estilos', $result['warnings'][0]['message'] );
		$content = $this->content( (int) $result['post_id'] );
		$this->assertStringContainsString( 'Lorem ipsum dolor', $content );
		$this->assertStringNotContainsString( 'rojo', $content );
	}

	public function test_when_every_section_is_rejected_nothing_is_created(): void {
		$design = $this->design( array( array( 'role' => 'content', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => array( array( 'type' => 'text', 'text' => '[gallery]' ) ) ) ) );
		$before = $this->snapshot();
		$result = $this->mapper()->create_draft( $design, 'Clon' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_empty_design', $result->get_error_code() );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_global_proposal_has_valid_arguments_for_the_two_divi_tools_and_writes_nothing(): void {
		$before   = $this->snapshot();
		$design   = $this->design();
		$proposal = $this->mapper()->global_styles_proposal( (array) $design['tokens'] );

		$this->assertSame( $before, $this->snapshot(), 'no ejecuta nada' );
		$this->assertSame( 'divi5', $proposal['builder'] );
		$this->assertSame( array( 'primary', 'secondary', 'text', 'muted' ), array_column( $proposal['colors'], 'role' ) );
		$this->assertSame( array( 'heading', 'body' ), array_column( $proposal['fonts'], 'role' ) );
		$this->assertSame( 'Se aplica sólo si el usuario lo confirma', $proposal['note'] );

		$tools = array_column( $proposal['apply'], 'tool' );
		$this->assertSame( array( 'nexo-mcp/set-divi-global-color', 'nexo-mcp/set-divi-global-color', 'nexo-mcp/set-divi-global-color', 'nexo-mcp/set-divi-global-color', 'nexo-mcp/set-divi-typography' ), $tools );

		foreach ( $proposal['apply'] as $call ) {
			if ( 'nexo-mcp/set-divi-global-color' === $call['tool'] ) {
				$this->assertSame( array( 'color', 'label' ), $this->sorted_keys( $call['arguments'] ) );
				$this->assertMatchesRegularExpression( '/^#[0-9a-f]{6}\z/', $call['arguments']['color'] );
				$this->assertGreaterThanOrEqual( 1, strlen( $call['arguments']['label'] ) );
				$this->assertLessThanOrEqual( 100, strlen( $call['arguments']['label'] ) );
			}
		}

		$this->assertSame(
			array(
				'body_font'           => 'Inter',
				'colors'              => array(
					'accent'           => '#1a73e8',
					'secondary_accent' => '#ff6b35',
					'font'             => '#222222',
					'header'           => '#222222',
				),
				'heading_font'        => 'Poppins',
				'heading_font_weight' => 700,
			),
			$this->sorted( $proposal['apply'][4]['arguments'] )
		);
	}

	public function test_a_proposal_without_tokens_applies_nothing(): void {
		$proposal = $this->mapper()->global_styles_proposal( array( 'colors' => array(), 'fonts' => array() ) );

		$this->assertSame( array(), $proposal['apply'] );
		$this->assertSame( array(), $proposal['colors'] );
		$this->assertSame( array(), $proposal['fonts'] );
	}

	public function test_the_registry_resolves_divi5_when_it_is_the_active_usable_builder(): void {
		define( 'ET_BUILDER_5_DIR', '/tmp/divi5' );

		$registry = new MapperRegistry( static fn(): array => array( 'divi5', 'gutenberg' ) );
		$mapper   = $registry->resolve();

		$this->assertInstanceOf( Divi5Mapper::class, $mapper );
		$this->assertInstanceOf( Divi5Mapper::class, $registry->resolve( 'divi5' ) );
		$this->assertInstanceOf( \WP_Error::class, ( new MapperRegistry( static fn(): array => array( 'gutenberg' ) ) )->resolve( 'divi5' ) );
	}

	/**
	 * @param array<string, mixed> $value Arreglo.
	 * @return array<int, string>
	 */
	private function sorted_keys( array $value ): array {
		$keys = array_map( 'strval', array_keys( $value ) );
		sort( $keys );

		return $keys;
	}

	/**
	 * @param array<string, mixed> $value Arreglo.
	 * @return array<string, mixed>
	 */
	private function sorted( array $value ): array {
		ksort( $value );

		if ( isset( $value['colors'] ) && is_array( $value['colors'] ) ) {
			$colors = $value['colors'];
			ksort( $colors );
			// Mismo orden que el de la expectativa: el orden de claves de `colors` no importa.
			$value['colors'] = array(
				'accent'           => $colors['accent'] ?? null,
				'secondary_accent' => $colors['secondary_accent'] ?? null,
				'font'             => $colors['font'] ?? null,
				'header'           => $colors['header'] ?? null,
			);
		}

		return $value;
	}
}
