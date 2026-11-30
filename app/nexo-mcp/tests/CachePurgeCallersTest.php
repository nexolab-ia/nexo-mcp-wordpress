<?php
/**
 * Los llamadores que ya usaban CachePurger (WriteGateway, WorkingCopy) siguen purgando exactamente una vez por escritura, y
 * `cache_purge_enabled` apagado sigue sin llamar a ningún proveedor.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Cache\CachePurger;
use NexoDev\NexoMCP\Cache\CacheProvider;
use NexoDev\NexoMCP\WordPress\ReadGateway;
use NexoDev\NexoMCP\WordPress\WorkingCopy;
use NexoDev\NexoMCP\WordPress\WriteGateway;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CachePurgeCallersTest extends NexoTestCase {

	/**
	 * @return array{0: CacheProvider, 1: \ArrayObject<int, array<int, mixed>>}
	 */
	private function recorder(): array {
		$log      = new \ArrayObject();
		$provider = new class( $log ) implements CacheProvider {
			/** @var \ArrayObject<int, array<int, mixed>> */
			private \ArrayObject $log;

			public function __construct( \ArrayObject $log ) {
				$this->log = $log;
			}

			public function slug(): string {
				return 'fake';
			}

			public function label(): string {
				return 'Fake';
			}

			public function is_active(): bool {
				return true;
			}

			public function purge_post( int $post_id ): bool {
				$this->log[] = array( 'post', $post_id );

				return true;
			}

			public function purge_all(): bool {
				$this->log[] = array( 'site' );

				return true;
			}
		};

		return array( $provider, $log );
	}

	protected function setUp(): void {
		parent::setUp();
		\WP_Test_State::$caps['read_post']  = true;

		// El arranque no trae estas funciones de lectura; se definen aquí (proceso aparte) sólo para esta clase.
		foreach ( array(
			'get_the_title'        => 'function get_the_title( $post = 0 ) { $p = get_post( $post ); return $p ? (string) $p->post_title : ""; }',
			'get_permalink'        => 'function get_permalink( $post = 0 ) { return "https://example.test/?p=" . (int) ( is_object( $post ) ? $post->ID : $post ); }',
			'get_preview_post_link' => 'function get_preview_post_link( $post = null ) { return "https://example.test/?preview=1"; }',
		) as $name => $code ) {
			if ( ! function_exists( $name ) ) {
				eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Funciones de lectura que el arranque no trae.
			}
		}
		\WP_Test_State::$posts[100]         = new \WP_Post( array( 'ID' => 100, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Original', 'post_content' => 'base' ) );
		// Un borrador se escribe directo (un publicado pasa por copia de trabajo y no purga hasta fusionarla).
		\WP_Test_State::$posts[120]         = new class( array( 'ID' => 120, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Borrador', 'post_content' => 'base' ) ) extends \WP_Post {
			/** @var string La respuesta de lectura la consulta y el doble de WP_Post no la declara. */
			public $post_date_gmt = '2026-01-01 00:00:00';
		};
	}

	public function test_a_direct_update_through_the_write_gateway_purges_the_page_once(): void {
		list( $provider, $log ) = $this->recorder();
		$settings               = $this->settings( array( 'read_only' => false ) );
		$gateway                = new WriteGateway( $settings, new ReadGateway(), null, new CachePurger( $settings, array( $provider ) ) );

		$result = $gateway->update( 120, 'page', array( 'excerpt' => 'nuevo' ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'post', 120 ) ), $log->getArrayCopy() );
		$this->assertTrue( $result['cache']['purged'] );
		$this->assertSame( array( 'fake' ), $result['cache']['providers'] );
	}

	public function test_merging_a_working_copy_purges_the_original_once(): void {
		list( $provider, $log ) = $this->recorder();
		$settings               = $this->settings( array( 'read_only' => false ) );
		$copies                 = new WorkingCopy( $settings, new CachePurger( $settings, array( $provider ) ) );
		$copy                   = $copies->obtain( \WP_Test_State::$posts[100] );
		$this->assertInstanceOf( \WP_Post::class, $copy );

		$result = $copies->merge( $copy );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'post', 100 ) ), $log->getArrayCopy() );
	}

	public function test_with_cache_purge_turned_off_no_provider_is_called(): void {
		list( $provider, $log ) = $this->recorder();
		$settings               = $this->settings( array( 'read_only' => false, 'cache_purge_enabled' => false ) );
		$gateway                = new WriteGateway( $settings, new ReadGateway(), null, new CachePurger( $settings, array( $provider ) ) );

		$result = $gateway->update( 120, 'page', array( 'excerpt' => 'nuevo' ) );

		$this->assertIsArray( $result );
		$this->assertFalse( $result['cache']['purged'] );
		$this->assertSame( array(), $log->getArrayCopy() );
	}
}
