<?php
/**
 * S4: las escrituras de Divi que sólo borraban su CSS ahora también pasan por CachePurger: por página si afectan a páginas
 * concretas y global si afectan a todo el sitio, y nada si `cache_purge_enabled` está apagado.
 *
 * Se observa de punta a punta con WP Rocket simulado (`rocket_clean_post` = por página, `rocket_clean_domain` = global).
 * Corre en un proceso aparte porque los dobles de Divi y de WP Rocket son globales.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Builders\Divi5Adapter;
use NexoDev\NexoMCP\Builders\DiviAdapter;
use NexoDev\NexoMCP\Builders\DiviDesignStore;
use NexoDev\NexoMCP\Builders\DiviTemplateStore;
use NexoDev\NexoMCP\WordPress\WorkingCopy;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DiviCachePurgeTest extends NexoTestCase implements DiviLibraryIds {

	use DiviLibraryFixtures;

	protected function setUp(): void {
		parent::setUp();
		$this->prepare_library();
		require_once __DIR__ . '/DiviLayoutCssStubs.php';
		require_once __DIR__ . '/DiviLibraryGlobalStubs.php';

		\WP_Layout_Stub_State::$css_calls   = array();
		\WP_Layout_Stub_State::$cache_calls = array();
		$GLOBALS['nexo_purges']             = array();

		// eval en el espacio global: un plugin de caché simulado.
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Doble de WP Rocket en un proceso aparte.
			'function rocket_clean_post( $id ) { $GLOBALS["nexo_purges"][] = array( "post", (int) $id ); }
			 function rocket_clean_domain() { $GLOBALS["nexo_purges"][] = array( "site" ); }'
		);

		$GLOBALS['wpdb'] = new \WP_Library_Wpdb_Double();

		\WP_Test_State::$posts[200] = new \WP_Post( array( 'ID' => 200, 'post_type' => 'et_body_layout', 'post_status' => 'publish' ) );
		\WP_Test_State::$posts[210] = new \WP_Post( array( 'ID' => 210, 'post_type' => 'et_body_layout', 'post_status' => 'draft' ) );
		update_post_meta( 210, WorkingCopy::META_DRAFT_OF, 200 );
		update_post_meta( 200, WorkingCopy::META_DRAFT, 210 );
		\WP_Test_State::$posts[110] = new \WP_Post( array( 'ID' => 110, 'post_type' => 'page', 'post_status' => 'draft' ) );
		update_post_meta( 110, WorkingCopy::META_DRAFT_OF, self::PAGE );
		update_post_meta( self::PAGE, WorkingCopy::META_DRAFT, 110 );
	}

	/**
	 * @return array<int, array<int, mixed>>
	 */
	private function purges(): array {
		return $GLOBALS['nexo_purges'];
	}

	// ---- Divi 5 y Divi 4: por página -------------------------------------------------------------------------------

	public function test_divi5_flush_of_a_page_purges_only_that_page(): void {
		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[ self::PAGE ] );

		$this->assertSame( array( array( 'post', self::PAGE ) ), $this->purges() );
		$this->assertSame( array( array( self::PAGE, 'all' ) ), \WP_Layout_Stub_State::$css_calls, 'el CSS se borra igual que antes' );
	}

	public function test_divi5_flush_of_a_working_copy_purges_only_its_own_page(): void {
		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[110] );
		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[210] );

		$this->assertSame( array( array( 'post', 110 ), array( 'post', 210 ) ), $this->purges() );
	}

	public function test_divi5_flush_unassigned_purges_only_the_new_layout(): void {
		( new Divi5Adapter() )->flush_unassigned( \WP_Test_State::$posts[200] );

		$this->assertSame( array( array( 'post', 200 ) ), $this->purges() );
		$this->assertSame( array(), \WP_Layout_Stub_State::$cache_calls, 'no renueva el CSS de todo el sitio, como antes' );
	}

	public function test_merging_a_divi_working_copy_purges_the_original_page_once(): void {
		$settings = new \NexoDev\NexoMCP\Support\Settings();
		\update_option( \NexoDev\NexoMCP\Support\Settings::OPTION_NAME, array( 'read_only' => false ) );
		// La copia parte de la versión actual del original: no está vencida.
		\WP_Test_State::$posts[ self::PAGE ]->post_modified_gmt = '2026-01-01 00:00:00';
		update_post_meta( 110, WorkingCopy::META_BASE, '2026-01-01 00:00:00' );
		\WP_Test_State::$posts[110]->post_content = '<!-- wp:divi/placeholder --><!-- /wp:divi/placeholder -->';

		$result = ( new WorkingCopy( $settings ) )->merge( \WP_Test_State::$posts[110] );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'post', self::PAGE ) ), $this->purges(), 'el adaptador de Divi ya purga la página: la fusión no la purga otra vez' );
	}

	public function test_divi4_flush_purges_only_that_page(): void {
		( new DiviAdapter() )->flush( \WP_Test_State::$posts[ self::PAGE ] );

		$this->assertSame( array( array( 'post', self::PAGE ) ), $this->purges() );
	}

	// ---- Theme Builder: global -------------------------------------------------------------------------------------

	public function test_divi5_flush_of_a_live_theme_builder_layout_purges_the_whole_site_once(): void {
		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[200] );

		$this->assertSame( array( array( 'site' ) ), $this->purges() );
		$this->assertSame( array( array( 200, 'all' ), array( 'all', 'all' ) ), \WP_Layout_Stub_State::$css_calls, 'el CSS se borra igual que antes' );
	}

	public function test_theme_builder_template_store_clear_caches_purges_the_whole_site_once(): void {
		$result = ( new DiviTemplateStore() )->clear_caches();

		$this->assertSame( array( array( 'site' ) ), $this->purges() );
		$this->assertSame( array( 'css' => true, 'page_cache' => true, 'warnings' => array() ), $result, 'el resultado no cambia' );
		$this->assertSame( array( array( 'all', 'all' ) ), \WP_Layout_Stub_State::$css_calls );
		$this->assertSame( array( 'all' ), \WP_Layout_Stub_State::$cache_calls );
	}

	// ---- Diseño global: global -------------------------------------------------------------------------------------

	private function design_store(): DiviDesignStore {
		return new DiviDesignStore(
			static fn(): bool => true,
			static fn(): array => array( 'gcid-aaaaaaaaaa' => array( 'color' => '#111111', 'label' => 'Base', 'status' => 'active' ) ),
			static function ( array $all ): void {},
			static fn(): array => array(),
			static function ( array $all ) {
				return null;
			},
			static fn(): array => array( 'accent_color' => '#2ea3f2' ),
			static function ( string $key, $value ): void {},
			static function (): void {
				$GLOBALS['nexo_purges'][] = array( 'divi-css' );
			},
			static function ( string $tool, string $status, $params, $result ): void {},
			static fn( callable $work ) => $work()
		);
	}

	public function test_writing_global_design_clears_the_css_as_before_and_purges_the_whole_site_once(): void {
		$result = $this->design_store()->write_colors(
			array( 'gcid-aaaaaaaaaa' => array( 'color' => '#ff0000', 'label' => 'Base', 'status' => 'active' ) ),
			'set-divi-global-color'
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'divi-css' ), array( 'site' ) ), $this->purges(), 'primero su CSS, después una sola purga global' );
	}

	public function test_a_rejected_design_write_purges_nothing(): void {
		$result = ( new DiviDesignStore( static fn(): bool => false ) )->write_colors( array(), 'set-divi-global-color' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->purges() );
	}

	// ---- Biblioteca: ítem global -----------------------------------------------------------------------------------

	public function test_updating_a_global_library_item_clears_each_page_css_and_purges_the_site_once_not_each_page(): void {
		$ref = '<!-- wp:divi/global-layout {"globalModule":"803","blockName":"divi/text"} /-->';
		\WP_Test_State::$posts[ self::PAGE ]->post_content = 'Antes ' . $ref;
		\WP_Test_State::$posts[ 101 ]                      = new \WP_Post( array( 'ID' => 101, 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => 'Otro ' . $ref ) );

		$result = $this->run_tool( 'save-divi-library-item', array( 'id' => self::GLOBAL, 'title' => 'Global nuevo', 'nodes' => array( $this->text_node( 'Nuevo' ) ), 'confirm_global' => true ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'site' ) ), $this->purges() );
		$this->assertContains( self::PAGE, \WP_Test_State::$cleaned, 'se sigue renovando la caché de cada página afectada' );
		$this->assertContains( array( self::PAGE, 'all' ), \WP_Layout_Stub_State::$css_calls, 'y su CSS' );
	}

	public function test_updating_a_non_global_library_item_purges_nothing(): void {
		$result = $this->run_tool( 'save-divi-library-item', array( 'id' => self::SECTION, 'title' => 'x' ) );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->purges() );
	}

	// ---- cache_purge_enabled apagado -------------------------------------------------------------------------------

	public function test_with_cache_purge_turned_off_no_divi_write_calls_a_provider_but_the_css_is_still_cleared(): void {
		$this->settings( array( 'cache_purge_enabled' => false ) );

		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[ self::PAGE ] );
		( new Divi5Adapter() )->flush( \WP_Test_State::$posts[200] );
		( new Divi5Adapter() )->flush_unassigned( \WP_Test_State::$posts[210] );
		( new DiviAdapter() )->flush( \WP_Test_State::$posts[ self::PAGE ] );
		( new DiviTemplateStore() )->clear_caches();

		$this->design_store()->write_colors(
			array( 'gcid-aaaaaaaaaa' => array( 'color' => '#ff0000', 'label' => 'Base', 'status' => 'active' ) ),
			'set-divi-global-color'
		);

		$this->assertSame( array( array( 'divi-css' ) ), $this->purges(), 'sólo el CSS de Divi, ninguna llamada al plugin de caché' );
		$this->assertNotSame( array(), \WP_Layout_Stub_State::$css_calls );
	}
}
