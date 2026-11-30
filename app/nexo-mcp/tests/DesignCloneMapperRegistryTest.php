<?php
/**
 * Elección del traductor del clonado de diseño (S6): orden fijo, `builder` explícito y constructores no soportados.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\DesignMapper;
use NexoDev\NexoMCP\DesignClone\MapperRegistry;

final class DesignCloneMapperRegistryTest extends NexoTestCase {

	private function mapper( string $slug, string $builder, bool $available = true ): DesignMapper {
		return new class( $slug, $builder, $available ) implements DesignMapper {
			public function __construct( private string $slug, private string $builder, private bool $available ) {}

			public function slug(): string {
				return $this->slug;
			}

			public function label(): string {
				return $this->slug;
			}

			public function builder_slug(): string {
				return $this->builder;
			}

			public function available(): bool {
				return $this->available;
			}

			public function create_draft( array $design, string $title ) {
				return array();
			}

			public function global_styles_proposal( array $tokens ): array {
				return array();
			}
		};
	}

	/**
	 * @param array<int, string>         $active Constructores activos.
	 * @param array<string, DesignMapper> $mappers Traductores.
	 */
	private function registry( array $active, array $mappers ): MapperRegistry {
		return new MapperRegistry( static fn(): array => $active, $mappers );
	}

	/**
	 * @return array<string, DesignMapper>
	 */
	private function all( bool $elementor = true, bool $divi = true, bool $gutenberg = true ): array {
		return array(
			'gutenberg'  => $this->mapper( 'gutenberg', 'gutenberg', $gutenberg ),
			'divi5'      => $this->mapper( 'divi5', 'divi5', $divi ),
			'elementor4' => $this->mapper( 'elementor4', 'elementor', $elementor ),
		);
	}

	public function test_el_orden_es_elementor_4_divi_5_gutenberg_aunque_haya_varios_activos(): void {
		$active = array( 'gutenberg', 'divi5', 'elementor' );

		$this->assertSame( 'elementor4', $this->registry( $active, $this->all() )->resolve()->slug() );
		$this->assertSame( 'divi5', $this->registry( $active, $this->all( false ) )->resolve()->slug() );
		$this->assertSame( 'gutenberg', $this->registry( $active, $this->all( false, false ) )->resolve()->slug() );
		$this->assertSame( 'gutenberg', $this->registry( array( 'gutenberg' ), $this->all() )->resolve()->slug() );
	}

	public function test_un_constructor_disponible_pero_no_activo_no_se_usa(): void {
		$this->assertSame( 'divi5', $this->registry( array( 'divi5' ), $this->all() )->resolve()->slug() );
	}

	public function test_builder_explicito_elige_ese_traductor_aunque_haya_otro_antes(): void {
		$registry = $this->registry( array( 'gutenberg', 'divi5', 'elementor' ), $this->all() );

		$this->assertSame( 'gutenberg', $registry->resolve( 'gutenberg' )->slug() );
		$this->assertSame( 'divi5', $registry->resolve( 'divi5' )->slug() );
		$this->assertSame( 'elementor4', $registry->resolve( 'elementor4' )->slug() );
	}

	public function test_builder_explicito_no_disponible_es_error_y_no_cae_en_otro(): void {
		$registry = $this->registry( array( 'elementor', 'gutenberg' ), $this->all( true, false ) );

		$result = $registry->resolve( 'divi5' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
		$this->assertStringContainsString( '«divi5»', $result->get_error_message() );
		$this->assertStringContainsString( 'Elementor, Gutenberg', $result->get_error_message() );
	}

	public function test_un_builder_desconocido_es_error(): void {
		$result = $this->registry( array( 'elementor' ), $this->all() )->resolve( 'wpbakery' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
		$this->assertStringContainsString( 'elementor4, divi5, gutenberg', $result->get_error_message() );
	}

	public function test_sin_constructor_soportado_el_error_nombra_lo_detectado(): void {
		$registry = $this->registry( array( 'elementor', 'divi', 'wpbakery', 'flatsome' ), $this->all( false, false, false ) );

		$result = $registry->resolve();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nexo_mcp_clone_builder_unsupported', $result->get_error_code() );
		$this->assertSame( array( 'Elementor (sólo v3)', 'Divi 4', 'WPBakery', 'Flatsome' ), $result->get_error_data()['detected'] );
		$this->assertSame(
			'No se puede clonar el diseño: ningún constructor de este sitio está soportado. Detectado: Elementor (sólo v3), Divi 4, WPBakery, Flatsome. Se soporta: Elementor 4 (elementos atómicos), Divi 5, Gutenberg. No se escribió nada.',
			$result->get_error_message()
		);
	}

	public function test_sin_ningun_constructor_activo_dice_ninguno(): void {
		$result = $this->registry( array(), $this->all() )->resolve();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Detectado: ninguno.', $result->get_error_message() );
	}

	public function test_las_clases_de_traductor_que_aun_no_existen_se_omiten(): void {
		$mappers = ( new MapperRegistry( static fn(): array => array() ) )->mappers();

		$this->assertSame( array( 'elementor4', 'divi5', 'gutenberg' ), array_keys( MapperRegistry::MAPPERS ) );

		foreach ( MapperRegistry::MAPPERS as $slug => $class ) {
			$this->assertSame( class_exists( $class ), isset( $mappers[ $slug ] ), $slug );
			$this->assertTrue( ! class_exists( $class ) || is_subclass_of( $class, DesignMapper::class ), $slug . ' implementa DesignMapper' );
		}

		$this->assertTrue( isset( $mappers['elementor4'] ) );
	}

	public function test_el_registro_creado_por_defecto_resuelve_sin_lanzar(): void {
		$result = ( new MapperRegistry( static fn(): array => array( 'wpbakery' ) ) )->resolve();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'WPBakery', $result->get_error_message() );
	}

	public function test_con_los_traductores_reales_elementor_sin_el_editor_v4_se_informa_como_solo_v3(): void {
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$this->markTestSkipped( 'Otra prueba cargó el doble de Elementor en este proceso.' );
		}

		$registry = new MapperRegistry( static fn(): array => array( 'elementor' ) );
		$result   = $registry->resolve();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array( 'Elementor (sólo v3)' ), $result->get_error_data()['detected'] );
		$this->assertFalse( $registry->mappers()['elementor4']->available() );
	}
}
