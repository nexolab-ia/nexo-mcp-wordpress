<?php
/**
 * Herramienta `clone-site-design` y traductor a Elementor 4 (S3, S5, S6, S7).
 *
 * Corre en un proceso aparte porque define `\Elementor\Plugin` (doble de Elementor).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use Elementor\Fake_Documents;
use Elementor\Plugin;
use NexoDev\NexoMCP\Audit\AuditLogger;
use NexoDev\NexoMCP\Audit\AuditRepository;
use NexoDev\NexoMCP\Authorization\Capabilities;
use NexoDev\NexoMCP\Authorization\PermissionPolicy;
use NexoDev\NexoMCP\Builders\ElementorDesignSystem;
use NexoDev\NexoMCP\Builders\ElementorPageCreator;
use NexoDev\NexoMCP\Builders\ElementorTreeValidator;
use NexoDev\NexoMCP\DesignClone\CloneSiteDesign;
use NexoDev\NexoMCP\DesignClone\Elementor4Mapper;
use NexoDev\NexoMCP\DesignClone\MapperRegistry;
use NexoDev\NexoMCP\DesignClone\SafeFetcher;
use NexoDev\NexoMCP\DesignClone\SiteDesignReader;
use NexoDev\NexoMCP\MCP\ExtendedAbilityRegistrar;
use NexoDev\NexoMCP\MCP\ToolExecutor;
use NexoDev\NexoMCP\WooCommerce\ProductGateway;
use NexoDev\NexoMCP\WordPress\AppearanceGateway;
use NexoDev\NexoMCP\WordPress\ContentAdminGateway;
use NexoDev\NexoMCP\WordPress\MaintenanceGateway;
use NexoDev\NexoMCP\WordPress\SeoGateway;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DesignCloneCloneToolTest extends NexoTestCase {

	private const TOOL = 'nexo-mcp/clone-site-design';

	private Fake_Documents $documents;

	private FakeSchemaGuard $guard;

	/** @var array<int, string> Constructores activos simulados. */
	private array $active = array( 'elementor' );

	/** @var array<string, array<string, mixed>> */
	private array $routes = array();

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/ElementorDesignFakes.php';
		$this->documents              = new Fake_Documents();
		Plugin::instance()->documents = $this->documents;
		$this->guard                  = new FakeSchemaGuard();
		$this->guard->style_props     = array( 'flex-direction', 'gap', 'justify-content', 'align-items', 'padding', 'margin', 'background', 'color', 'font-size', 'font-weight', 'text-align', 'border-radius', 'width', 'height' );
		\WP_Test_State::$user_id      = 5;
		\WP_Test_State::$caps['edit_pages'] = true;

		$html         = (string) file_get_contents( __DIR__ . '/fixtures/design-clone/landing.html' );
		$this->routes = array(
			'https://example.com/landing'             => $this->page( $html, 'text/html; charset=UTF-8' ),
			'https://example.com/assets/site.css?v=3' => $this->page( (string) file_get_contents( __DIR__ . '/fixtures/design-clone/site.css' ), 'text/css' ),
			'https://cdn.example.org/fonts.css'       => $this->page( (string) file_get_contents( __DIR__ . '/fixtures/design-clone/fonts.css' ), 'text/css' ),
		);
		\WP_Test_State::$http_handler = fn( string $url ) => $this->routes[ $url ] ?? new \WP_Error( 'http_request_failed', 'sin ruta' );
	}

	protected function tearDown(): void {
		$this->routes                 = array();
		\WP_Test_State::$http_handler = null;
		\WP_Test_State::$abilities    = array();
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private function page( string $body, string $type ): array {
		return array(
			'headers'  => array( 'content-type' => $type ),
			'body'     => $body,
			'response' => array( 'code' => 200, 'message' => 'x' ),
		);
	}

	private function reader(): SiteDesignReader {
		$dns = array( 'example.com' => array( '93.184.216.34' ), 'cdn.example.org' => array( '8.8.8.8' ) );

		return new SiteDesignReader(
			new SafeFetcher( fn( string $host ): array => $dns[ $host ] ?? array(), static fn(): bool => true, static fn(): bool => true )
		);
	}

	/** @return array<string, mixed> */
	private function design(): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/fixtures/design-clone/neutral-design.json' ), true );
	}

	/**
	 * @param array<string, mixed> $settings Ajustes.
	 * @return array<string, mixed>
	 */
	private function ability( array $settings = array(), ?FakeSchemaGuard $guard = null, string $name = self::TOOL ): array {
		\WP_Test_State::$abilities = array();
		$settings                  = $this->settings( array_merge( array( 'read_only' => false, 'builders_tools_enabled' => true ), $settings ) );
		$guard                   ??= $this->guard;
		$mapper                    = new Elementor4Mapper( new ElementorPageCreator( new ElementorDesignSystem(), $guard ), $guard );
		$cloner                    = new CloneSiteDesign( fn(): SiteDesignReader => $this->reader(), new MapperRegistry( fn(): array => $this->active, array( 'elementor4' => $mapper ) ) );

		( new ExtendedAbilityRegistrar(
			$settings,
			new PermissionPolicy( $settings ),
			new ToolExecutor( new AuditLogger( new AuditRepository() ) ),
			new ContentAdminGateway( $settings ),
			new SeoGateway(),
			new AppearanceGateway(),
			new MaintenanceGateway(),
			new ProductGateway( $settings ),
			null,
			null,
			$this->reader(),
			$cloner
		) )->register_abilities();

		return \WP_Test_State::$abilities[ $name ];
	}

	/**
	 * @param array<string, mixed> $input Entrada.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function run_tool( array $input, ?FakeSchemaGuard $guard = null ) {
		return $this->ability( array(), $guard )['execute_callback']( $input );
	}

	/**
	 * Árbol guardado por Elementor en la página creada.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function stored_tree( int $post_id ): array {
		return json_decode( (string) get_post_meta( $post_id, '_elementor_data', true ), true );
	}

	/**
	 * Todos los nodos (aplanados) de un árbol guardado.
	 *
	 * @param array<int, array<string, mixed>> $tree Árbol.
	 * @return array<int, array<string, mixed>>
	 */
	private function flatten( array $tree ): array {
		$out = array();
		foreach ( $tree as $node ) {
			$out[] = $node;
			$out   = array_merge( $out, $this->flatten( $node['elements'] ?? array() ) );
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $tree Árbol.
	 * @return array<int, string>
	 */
	private function kinds( array $tree ): array {
		return array_map( static fn( array $n ): string => 'widget' === $n['elType'] ? $n['widgetType'] : $n['elType'], $this->flatten( $tree ) );
	}

	/**
	 * @return array<string, mixed> Estado global que el clonado no debe tocar.
	 */
	private function globals_snapshot( int $except_post = 0 ): array {
		return array(
			'options' => \WP_Test_State::$options,
			'meta'    => array_diff_key( \WP_Test_State::$meta, array( $except_post => true ) ),
		);
	}

	// ------------------------------------------------------------------ registro y permisos.

	public function test_es_una_herramienta_de_escritura_en_la_allowlist_con_esquema_url_o_design(): void {
		$ability = $this->ability();

		$this->assertContains( self::TOOL, ExtendedAbilityRegistrar::ABILITIES );
		$this->assertFalse( $ability['meta']['annotations']['readonly'] );
		$this->assertFalse( $ability['meta']['annotations']['destructive'] );
		$this->assertSame( array( 'url', 'design', 'title', 'builder' ), array_keys( $ability['input_schema']['properties'] ) );
		$this->assertSame( array( 'elementor4', 'divi5', 'gutenberg' ), $ability['input_schema']['properties']['builder']['enum'] );
		$this->assertFalse( $ability['input_schema']['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $ability['input_schema'] );
	}

	public function test_el_permiso_es_el_de_crear_paginas_con_constructores_y_el_modo_solo_revisar_lo_deniega(): void {
		$input = array( 'design' => $this->design() );

		$this->assertTrue( $this->ability()['permission_callback']( $input ) );
		$this->assertNotTrue( $this->ability( array( 'read_only' => true ) )['permission_callback']( $input ) );
		$this->assertNotTrue( $this->ability( array( 'builders_tools_enabled' => false ) )['permission_callback']( $input ) );

		\WP_Test_State::$caps[ Capabilities::BUILDERS ] = false;
		$this->assertNotTrue( $this->ability()['permission_callback']( $input ) );

		\WP_Test_State::$caps[ Capabilities::BUILDERS ] = true;
		\WP_Test_State::$caps['edit_pages']             = false;
		$this->assertNotTrue( $this->ability()['permission_callback']( $input ) );

		// Mismo resultado que create-elementor-page en cada combinación.
		foreach ( array( array( 'read_only' => true ), array( 'builders_tools_enabled' => false ), array() ) as $settings ) {
			foreach ( array( true, false ) as $edit_pages ) {
				\WP_Test_State::$caps['edit_pages'] = $edit_pages;
				$this->assertSame(
					true === $this->ability( $settings, null, 'nexo-mcp/create-elementor-page' )['permission_callback']( array() ),
					true === $this->ability( $settings )['permission_callback']( $input )
				);
			}
		}
	}

	public function test_la_clonacion_queda_en_la_auditoria_como_escritura(): void {
		$this->ability()['execute_callback']( array( 'design' => $this->design() ) );

		$last = end( \WP_Test_State::$audit );
		$this->assertSame( 'clone-site-design', $last['tool'] ?? null );
		$this->assertSame( 'write', $last['operation'] ?? null );
	}

	// ------------------------------------------------------------------ entrada.

	public function test_se_pide_exactamente_una_de_url_o_design_y_no_se_escribe_ni_se_lee_nada(): void {
		foreach ( array( array(), array( 'url' => 'https://example.com/landing', 'design' => $this->design() ), array( 'title' => 'Sólo título' ) ) as $input ) {
			$result = $this->run_tool( $input );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'nexo_mcp_clone_input_invalid', $result->get_error_code() );
		}

		$this->assertSame( 'Indica sólo una de «url» o «design», no las dos. No se escribió nada.', $this->run_tool( array( 'url' => 'https://example.com/landing', 'design' => $this->design() ) )->get_error_message() );
		$this->assertSame( array(), \WP_Test_State::$posts );
		$this->assertSame( array(), \WP_Test_State::$http_requests );
	}

	public function test_un_diseno_invalido_se_rechaza_con_el_error_del_formato_neutro_y_no_escribe(): void {
		$design                                  = $this->design();
		$design['sections'][0]['children'][0]['level'] = 9;

		$result = $this->run_tool( array( 'design' => $design ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_design_invalid', $result->get_error_code() );
		$this->assertSame( 'sections.0.children.0.level', $result->get_error_data()['path'] );
		$this->assertStringStartsWith( 'sections.0.children.0.level: ', $result->get_error_message() );
		$this->assertSame( array(), \WP_Test_State::$posts );

		$this->assertSame( 'nexo_mcp_clone_design_invalid', $this->run_tool( array( 'design' => array( 'version' => 2 ) ) )->get_error_code() );
	}

	public function test_un_titulo_invalido_se_rechaza(): void {
		$result = $this->run_tool( array( 'design' => $this->design(), 'title' => '   ' ) );

		$this->assertSame( 'nexo_mcp_clone_input_invalid', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	// ------------------------------------------------------------------ constructor.

	public function test_sin_elementor_4_ni_otro_soportado_el_error_nombra_lo_detectado_y_no_escribe_ni_lee(): void {
		$this->active     = array( 'elementor', 'divi', 'wpbakery' );
		$this->guard->v4  = false;

		foreach ( array( array( 'design' => $this->design() ), array( 'url' => 'https://example.com/landing' ) ) as $input ) {
			$result = $this->run_tool( $input );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
			$this->assertStringContainsString( 'Detectado: Elementor (sólo v3), Divi 4, WPBakery.', $result->get_error_message() );
			$this->assertStringContainsString( 'No se escribió nada.', $result->get_error_message() );
		}

		$this->assertSame( array(), \WP_Test_State::$posts );
		$this->assertSame( array(), \WP_Test_State::$meta );
		$this->assertSame( array(), \WP_Test_State::$http_requests, 'sin traductor no se sale a la red' );
	}

	public function test_el_builder_explicito_que_no_esta_disponible_falla_sin_escribir(): void {
		$result = $this->run_tool( array( 'design' => $this->design(), 'builder' => 'divi5' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	public function test_el_builder_explicito_elementor4_crea_la_pagina(): void {
		$result = $this->run_tool( array( 'design' => $this->design(), 'builder' => 'elementor4' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'elementor4', $result['builder'] );
	}

	// ------------------------------------------------------------------ árbol de Elementor.

	public function test_cada_tipo_de_nodo_neutro_se_traduce_a_su_elemento_atomico_y_el_arbol_se_valida(): void {
		$result = $this->run_tool( array( 'design' => $this->design() ) );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $result['warnings'] );

		$tree = $this->stored_tree( $result['post_id'] );
		$this->assertSame( array( 'e-flexbox', 'e-flexbox' ), array_column( $tree, 'elType' ) );
		$this->assertSame(
			array( 'e-flexbox', 'e-heading', 'e-paragraph', 'e-button', 'e-image', 'e-flexbox', 'e-divider', 'e-heading', 'e-div-block', 'e-flexbox', 'e-paragraph' ),
			$this->kinds( $tree )
		);
		$this->assertTrue( $this->guard->validator()->validate( $this->unbuilt( $tree ) ) );
		$this->assertSame( 11, $result['stats']['nodes'] );
		$this->assertSame( 2, $result['stats']['sections'] );
		$this->assertSame( 0, $result['stats']['dropped'] );
	}

	/**
	 * Árbol guardado → forma de create-elementor-page (sin ids), para validarlo de nuevo.
	 *
	 * @param array<int, array<string, mixed>> $tree Árbol guardado.
	 * @return array<int, array<string, mixed>>
	 */
	private function unbuilt( array $tree ): array {
		$out = array();
		foreach ( $tree as $node ) {
			$item = array( 'type' => 'widget' === $node['elType'] ? $node['widgetType'] : $node['elType'], 'settings' => $node['settings'], 'styles' => $node['styles'] );
			if ( array() !== $node['elements'] ) {
				$item['elements'] = $this->unbuilt( $node['elements'] );
			}
			$out[] = $item;
		}

		return $out;
	}

	public function test_titulos_textos_estilos_y_etiquetas_siguen_el_diseno(): void {
		$result = $this->run_tool( array( 'design' => $this->design(), 'title' => 'Mi clon' ) );
		$nodes  = $this->flatten( $this->stored_tree( $result['post_id'] ) );

		$this->assertSame( 'Mi clon', get_post( $result['post_id'] )->post_title );

		$hero = $nodes[0];
		$this->assertSame( 'section', $hero['settings']['tag']['value'] );
		$props = array_values( $hero['styles'] )[0]['variants'][0]['props'];
		$this->assertSame( 'column', $props['flex-direction']['value'] );
		$this->assertSame( array( 'size' => 16, 'unit' => 'px' ), $props['gap']['value'] );
		$this->assertSame( 'center', $props['align-items']['value'] );
		$this->assertSame( 80, $props['padding']['value']['block-start']['value']['size'] );
		$this->assertSame( '#1a73e8', $props['background']['value']['color']['value'] );

		$h1 = $nodes[1];
		$this->assertSame( 'h1', $h1['settings']['tag']['value'] );
		$this->assertSame( 'Lorem ipsum dolor', $h1['settings']['title']['value'] );
		$h1props = array_values( $h1['styles'] )[0]['variants'][0]['props'];
		$this->assertSame( '#ffffff', $h1props['color']['value'] );
		$this->assertSame( '700', $h1props['font-weight']['value'] );
		$this->assertSame( 'center', $h1props['text-align']['value'] );
		$this->assertSame( array( 'size' => 48, 'unit' => 'px' ), $h1props['font-size']['value'] );

		$this->assertSame( 'Lorem ipsum dolor sit amet.', $nodes[2]['settings']['paragraph']['value'] );
		$this->assertSame( 'Lorem ipsum', $nodes[3]['settings']['text']['value'] );
		$this->assertSame( array( 'size' => 6, 'unit' => 'px' ), array_values( $nodes[3]['styles'] )[0]['variants'][0]['props']['border-radius']['value'] );

		$row = $nodes[5];
		$this->assertSame( 'row', array_values( $row['styles'] )[0]['variants'][0]['props']['flex-direction']['value'] );
		$this->assertSame( 'h3', $nodes[7]['settings']['tag']['value'] );
		$this->assertSame( array( 'size' => 24, 'unit' => 'px' ), array_values( $nodes[8]['styles'] )[0]['variants'][0]['props']['height']['value'] );
		$this->assertSame( 'footer', $nodes[9]['settings']['tag']['value'] );
	}

	public function test_las_imagenes_no_llevan_ningun_origen_ni_enlaces(): void {
		$result = $this->run_tool( array( 'design' => $this->design() ) );
		$nodes  = $this->flatten( $this->stored_tree( $result['post_id'] ) );
		$images = array_values( array_filter( $nodes, static fn( array $n ): bool => 'e-image' === ( $n['widgetType'] ?? '' ) ) );

		$this->assertCount( 1, $images );
		$this->assertArrayNotHasKey( 'image', $images[0]['settings'] );
		$props = array_values( $images[0]['styles'] )[0]['variants'][0]['props'];
		$this->assertSame( array( 'size' => 320, 'unit' => 'px' ), $props['width']['value'] );
		$this->assertSame( array( 'size' => 200, 'unit' => 'px' ), $props['height']['value'] );

		$json = (string) get_post_meta( $result['post_id'], '_elementor_data', true );
		$this->assertStringNotContainsString( 'http', $json );
		$this->assertStringNotContainsString( 'src', $json );
		$this->assertStringNotContainsString( 'link', $json );
	}

	public function test_desde_una_url_ningun_texto_ni_enlace_del_origen_llega_a_la_pagina_y_las_advertencias_de_lectura_se_propagan(): void {
		$this->routes['https://cdn.example.org/fonts.css'] = array_merge( $this->page( 'oops', 'text/css' ), array( 'response' => array( 'code' => 500, 'message' => 'x' ) ) );

		$result = $this->run_tool( array( 'url' => 'https://example.com/landing' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'stylesheet', $result['warnings'][0]['source'] );
		$this->assertStringContainsString( 'cdn.example.org/fonts.css', $result['warnings'][0]['message'] );
		$this->assertSame( 1, $result['stats']['stylesheets_failed'] );
		$this->assertSame( 5, $result['stats']['sections'] );

		$stored = (string) get_post_meta( $result['post_id'], '_elementor_data', true );
		$this->assertStringNotContainsString( 'example.com', $stored );
		$this->assertStringNotContainsString( 'http', $stored );
		$this->assertNotEmpty( $this->stored_tree( $result['post_id'] ) );
	}

	// ------------------------------------------------------------------ S3: borrador nuevo.

	public function test_crea_una_pagina_nueva_en_borrador_y_no_toca_el_contenido_existente(): void {
		wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Inicio', 'post_content' => 'Contenido original' ) );
		update_post_meta( 1, '_elementor_data', '[{"id":"keep"}]' );
		$before = array( 'post' => clone \WP_Test_State::$posts[1], 'meta' => \WP_Test_State::$meta[1] );

		$result = $this->run_tool( array( 'design' => $this->design() ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 2, $result['post_id'] );
		$this->assertSame( 'https://example.test/wp-admin/post.php?post=2&action=elementor', $result['edit_url'] );
		$this->assertSame( 'elementor4', $result['builder'] );
		$this->assertSame( 'draft', \WP_Test_State::$posts[2]->post_status );
		$this->assertSame( 'page', \WP_Test_State::$posts[2]->post_type );
		$this->assertSame( 'Página de ejemplo', \WP_Test_State::$posts[2]->post_title, 'sin title, el de ejemplo del diseño neutro' );
		$this->assertCount( 2, \WP_Test_State::$posts );
		$this->assertEquals( $before['post'], \WP_Test_State::$posts[1] );
		$this->assertSame( $before['meta'], \WP_Test_State::$meta[1] );
	}

	public function test_si_elementor_falla_al_guardar_no_queda_ninguna_pagina(): void {
		$this->documents->mode = 'false';

		$result = $this->run_tool( array( 'design' => $this->design() ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_elementor_save_failed', $result->get_error_code() );
		$this->assertSame( array(), \WP_Test_State::$posts );
		$this->assertSame( array(), \WP_Test_State::$meta );
	}

	// ------------------------------------------------------------------ S5: propuesta global.

	public function test_la_propuesta_global_trae_las_llamadas_listas_y_no_se_aplica_nada(): void {
		$ability = $this->ability();
		$before  = $this->globals_snapshot();

		$result   = $ability['execute_callback']( array( 'design' => $this->design() ) );
		$proposal = $result['global_styles_proposal'];

		$this->assertSame( $before, $this->globals_snapshot( $result['post_id'] ), 'el clonado no toca ningún ajuste global' );
		$this->assertSame( array( 'builder', 'colors', 'fonts', 'apply', 'note' ), array_keys( $proposal ) );
		$this->assertSame( 'elementor4', $proposal['builder'] );
		$this->assertSame( array( array( 'role' => 'primary', 'value' => '#1a73e8' ), array( 'role' => 'text', 'value' => '#222222' ) ), $proposal['colors'] );
		$this->assertSame( array( array( 'role' => 'heading', 'family' => 'Poppins' ), array( 'role' => 'body', 'family' => 'Inter' ) ), $proposal['fonts'] );
		$this->assertSame( 'Se aplica sólo si el usuario lo confirma', $proposal['note'] );
		$this->assertCount( 1, $proposal['apply'] );
		$this->assertSame( 'nexo-mcp/update-kit-globals', $proposal['apply'][0]['tool'] );
		$this->assertSame(
			array(
				'colors'     => array(
					array( 'title' => 'Clon: primary', 'color' => '#1a73e8' ),
					array( 'title' => 'Clon: text', 'color' => '#222222' ),
				),
				'typography' => array(
					array( 'title' => 'Clon: heading', 'typography_typography' => 'custom', 'typography_font_family' => 'Poppins', 'typography_font_weight' => '700' ),
					array( 'title' => 'Clon: body', 'typography_typography' => 'custom', 'typography_font_family' => 'Inter' ),
				),
			),
			$proposal['apply'][0]['arguments']
		);
	}

	public function test_los_argumentos_de_la_propuesta_cumplen_el_esquema_de_update_kit_globals(): void {
		$result = $this->run_tool( array( 'design' => $this->design() ) );
		$schema = $this->ability( array(), null, 'nexo-mcp/update-kit-globals' )['input_schema'];
		$args   = $result['global_styles_proposal']['apply'][0]['arguments'];

		$this->assertSame( array(), array_diff( array_keys( $args ), array_keys( $schema['properties'] ) ) );
		foreach ( $args['colors'] as $color ) {
			$this->assertSame( array(), array_diff( array_keys( $color ), array_keys( $schema['properties']['colors']['items']['properties'] ) ) );
		}
		foreach ( $args['typography'] as $item ) {
			$this->assertSame( array(), array_diff( array_keys( $item ), array_keys( $schema['properties']['typography']['items']['properties'] ) ) );
		}
		$this->assertContains( $args['typography'][0]['typography_font_weight'], $schema['properties']['typography']['items']['properties']['typography_font_weight']['enum'] );

		// Y la propia herramienta del Kit los acepta como entrada válida (sin ejecutarla aquí: sólo el esquema).
		$this->assertArrayNotHasKey( 'confirmation', $args );
	}

	public function test_sin_tokens_no_hay_llamadas_que_aplicar(): void {
		$design           = $this->design();
		$design['tokens'] = array( 'colors' => array(), 'fonts' => array() );

		$proposal = $this->run_tool( array( 'design' => $design ) )['global_styles_proposal'];

		$this->assertSame( array(), $proposal['apply'] );
		$this->assertSame( array(), $proposal['colors'] );
	}

	// ------------------------------------------------------------------ advertencias y nodos rechazados.

	public function test_un_nodo_que_el_validador_rechaza_se_omite_con_una_advertencia_sin_tumbar_la_pagina(): void {
		$guard = new class() extends FakeSchemaGuard {
			public function validator(): ElementorTreeValidator {
				$box  = array( 'classes', 'tag' );
				$text = array( 'classes', 'tag', 'title', 'paragraph', 'text' );

				// Sin e-divider (como un Elementor que no lo registra) y sin la propiedad border-radius.
				return new ElementorTreeValidator(
					array(
						'e-flexbox'   => $box,
						'e-div-block' => $box,
						'e-heading'   => $text,
						'e-paragraph' => $text,
						'e-button'    => $text,
						'e-image'     => $text,
					),
					array(),
					null,
					array_diff( $this->style_props, array( 'border-radius' ) )
				);
			}
		};
		$guard->style_props = $this->guard->style_props;

		$result = $this->run_tool( array( 'design' => $this->design() ), $guard );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['stats']['dropped'] );
		$this->assertCount( 2, $result['warnings'] );
		$this->assertSame( 'elementor4', $result['warnings'][0]['source'] );
		$this->assertStringStartsWith( 'sections[0].children[2]: se omitieron los estilos (', $result['warnings'][0]['message'] );
		$this->assertStringContainsString( 'border-radius', $result['warnings'][0]['message'] );
		$this->assertStringStartsWith( 'sections[0].children[4].children[0]: se omitió el elemento e-divider (', $result['warnings'][1]['message'] );

		$kinds = $this->kinds( $this->stored_tree( $result['post_id'] ) );
		$this->assertNotContains( 'e-divider', $kinds );
		$this->assertContains( 'e-button', $kinds, 'el botón queda, sin estilos' );
		$this->assertSame( 10, $result['stats']['nodes'] );
	}

	public function test_si_elementor_rechaza_todas_las_secciones_no_se_crea_nada(): void {
		$guard = new class() extends FakeSchemaGuard {
			public function validator(): ElementorTreeValidator {
				return new ElementorTreeValidator( array( 'e-heading' => array( 'title' ) ), array(), null, array() );
			}
		};

		$result = $this->run_tool( array( 'design' => $this->design() ), $guard );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_empty_design', $result->get_error_code() );
		$this->assertNotEmpty( $result->get_error_data()['warnings'] );
		$this->assertSame( array(), \WP_Test_State::$posts );
	}

	public function test_pasado_el_tope_de_elementos_de_elementor_se_omite_el_resto_con_una_advertencia(): void {
		$design = $this->design();
		$kids   = array();
		for ( $i = 0; $i < 150; $i++ ) {
			$kids[] = array( 'type' => 'text', 'text' => 'Lorem ipsum' );
		}
		$design['sections'] = array(
			array( 'role' => 'content', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => $kids ),
			array( 'role' => 'content', 'layout' => array( 'direction' => 'column', 'columns' => 1 ), 'children' => $kids ),
		);

		$result = $this->run_tool( array( 'design' => $design ) );

		$this->assertIsArray( $result );
		$this->assertSame( ElementorTreeValidator::MAX_NODES, $result['stats']['nodes'] );
		$this->assertSame( 102, $result['stats']['dropped'] );
		$this->assertSame( 'Se omitieron elementos por el tope de 200 de Elementor.', $result['warnings'][0]['message'] );
	}
}
