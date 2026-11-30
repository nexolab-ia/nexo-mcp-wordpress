<?php
/**
 * Proveedores de caché reconocidos: cada uno llama a su API pública (por entrada y global) y, si el plugin no está, no hace
 * nada ni falla.
 *
 * Corre en un proceso aparte por prueba: los dobles de cada plugin son funciones y clases globales que no se pueden quitar.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Cache\CachePurger;
use NexoDev\NexoMCP\Cache\CacheProvider;
use NexoDev\NexoMCP\Cache\KnownCacheProviders;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CacheProvidersTest extends NexoTestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['nexo_cache_calls'] = array();
	}

	/**
	 * Declara en el espacio global lo que define el código dado (un plugin simulado).
	 */
	private function plugin( string $code ): void {
		eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Dobles de plugins ajenos en un proceso aparte.
	}

	private function log(): array {
		return $GLOBALS['nexo_cache_calls'];
	}

	/**
	 * Proveedor por slug; las acciones de WordPress (`do_action`) se anotan como `action`.
	 */
	private function provider( string $slug ): CacheProvider {
		$fire = static function ( string $hook, ...$args ): void {
			$GLOBALS['nexo_cache_calls'][] = array_merge( array( 'action', $hook ), $args );
		};

		foreach ( KnownCacheProviders::all( $fire ) as $provider ) {
			if ( $slug === $provider->slug() ) {
				return $provider;
			}
		}

		$this->fail( "No hay proveedor {$slug}." );
	}

	private function permalinks(): void {
		$this->plugin( 'function get_permalink( $id ) { return "https://example.test/?p=" . (int) $id; }' );
	}

	// ---- SG Optimizer ----------------------------------------------------------------------------------------------

	private function sg(): void {
		$this->plugin(
			'function sg_cachepress_purge_cache( $url = false ) { $GLOBALS["nexo_cache_calls"][] = array( "sg_cachepress_purge_cache", $url ); return true; }
			 function sg_cachepress_purge_everything() { $GLOBALS["nexo_cache_calls"][] = array( "sg_cachepress_purge_everything" ); }'
		);
	}

	public function test_sg_optimizer_purges_the_permalink_of_a_post(): void {
		$this->sg();
		$this->permalinks();
		$provider = $this->provider( 'sg-optimizer' );

		$this->assertTrue( $provider->is_active() );
		$this->assertTrue( $provider->purge_post( 77 ) );
		$this->assertSame( array( array( 'sg_cachepress_purge_cache', 'https://example.test/?p=77' ) ), $this->log() );
	}

	public function test_sg_optimizer_purges_everything_for_a_global_change(): void {
		$this->sg();
		$provider = $this->provider( 'sg-optimizer' );

		$this->assertTrue( $provider->purge_all() );
		$this->assertSame( array( array( 'sg_cachepress_purge_everything' ) ), $this->log() );
	}

	public function test_sg_optimizer_absent_does_nothing_and_does_not_fail(): void {
		$provider = $this->provider( 'sg-optimizer' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	// ---- Breeze ----------------------------------------------------------------------------------------------------

	public function test_breeze_purges_one_post_with_its_documented_action(): void {
		$this->plugin( 'define( "BREEZE_VERSION", "2.6.5" );' );
		$provider = $this->provider( 'breeze' );

		$this->assertTrue( $provider->is_active() );
		$this->assertTrue( $provider->purge_post( 77 ) );
		$this->assertSame( array( array( 'action', 'purge_post_cache', 77 ) ), $this->log() );
	}

	public function test_breeze_purges_everything_with_its_documented_action(): void {
		$this->plugin( 'define( "BREEZE_VERSION", "2.6.5" );' );
		$provider = $this->provider( 'breeze' );

		$this->assertTrue( $provider->purge_all() );
		$this->assertSame( array( array( 'action', 'breeze_clear_all_cache' ) ), $this->log() );
	}

	public function test_breeze_absent_does_nothing_and_does_not_fail(): void {
		$provider = $this->provider( 'breeze' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	// ---- WP Super Cache --------------------------------------------------------------------------------------------

	private function wpsc(): void {
		$this->plugin(
			'function wp_cache_post_change( $post_id ) { $GLOBALS["nexo_cache_calls"][] = array( "wp_cache_post_change", $post_id ); return $post_id; }
			 function wp_cache_clear_cache( $blog_id = 0 ) { $GLOBALS["nexo_cache_calls"][] = array( "wp_cache_clear_cache", $blog_id ); }'
		);
	}

	public function test_wp_super_cache_purges_one_post(): void {
		$this->wpsc();
		$provider = $this->provider( 'wp-super-cache' );

		$this->assertTrue( $provider->is_active() );
		$this->assertTrue( $provider->purge_post( 77 ) );
		$this->assertSame( array( array( 'wp_cache_post_change', 77 ) ), $this->log() );
	}

	public function test_wp_super_cache_purges_everything(): void {
		$this->wpsc();

		$this->assertTrue( $this->provider( 'wp-super-cache' )->purge_all() );
		$this->assertSame( array( array( 'wp_cache_clear_cache', 0 ) ), $this->log() );
	}

	public function test_wp_super_cache_absent_does_nothing_and_does_not_fail(): void {
		$provider = $this->provider( 'wp-super-cache' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	// ---- WP Fastest Cache ------------------------------------------------------------------------------------------

	private function wpfc(): void {
		$this->plugin(
			'class Nexo_Fake_Wpfc {
				public function singleDeleteCache( $comment_id = false, $post_id = false, $to_clear_parents = true ) { $GLOBALS["nexo_cache_calls"][] = array( "singleDeleteCache", $comment_id, $post_id ); }
				public function deleteCache( $minified = false ) { $GLOBALS["nexo_cache_calls"][] = array( "deleteCache", $minified ); }
			 }
			 $GLOBALS["wp_fastest_cache"] = new Nexo_Fake_Wpfc();'
		);
	}

	public function test_wp_fastest_cache_purges_one_post(): void {
		$this->wpfc();
		$provider = $this->provider( 'wp-fastest-cache' );

		$this->assertTrue( $provider->is_active() );
		$this->assertTrue( $provider->purge_post( 77 ) );
		$this->assertSame( array( array( 'singleDeleteCache', false, 77 ) ), $this->log() );
	}

	public function test_wp_fastest_cache_purges_everything_including_minified_files(): void {
		$this->wpfc();

		$this->assertTrue( $this->provider( 'wp-fastest-cache' )->purge_all() );
		$this->assertSame( array( array( 'deleteCache', true ) ), $this->log() );
	}

	public function test_wp_fastest_cache_absent_does_nothing_and_does_not_fail(): void {
		$provider = $this->provider( 'wp-fastest-cache' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	// ---- Nginx Helper ----------------------------------------------------------------------------------------------

	private function nginx( bool $enabled = true ): void {
		$this->plugin(
			'class Nexo_Fake_Nginx_Purger {
				public function purge_url( $url, $feed = true ) { $GLOBALS["nexo_cache_calls"][] = array( "purge_url", $url, $feed ); }
			 }
			 class Nexo_Fake_Nginx_Admin { public $options = array( "enable_purge" => ' . ( $enabled ? '1' : '0' ) . ' ); }
			 $GLOBALS["nginx_purger"]       = new Nexo_Fake_Nginx_Purger();
			 $GLOBALS["nginx_helper_admin"] = new Nexo_Fake_Nginx_Admin();'
		);
	}

	public function test_nginx_helper_purges_the_permalink_of_a_post(): void {
		$this->nginx();
		$this->permalinks();
		$provider = $this->provider( 'nginx-helper' );

		$this->assertTrue( $provider->is_active() );
		$this->assertTrue( $provider->purge_post( 77 ) );
		$this->assertSame( array( array( 'purge_url', 'https://example.test/?p=77', true ) ), $this->log() );
	}

	public function test_nginx_helper_purges_everything_with_its_public_action(): void {
		$this->nginx();

		$this->assertTrue( $this->provider( 'nginx-helper' )->purge_all() );
		$this->assertSame( array( array( 'action', 'rt_nginx_helper_purge_all' ) ), $this->log() );
	}

	public function test_nginx_helper_with_purging_turned_off_in_its_settings_does_not_purge_a_post(): void {
		$this->nginx( false );
		$this->permalinks();

		$provider = $this->provider( 'nginx-helper' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	public function test_nginx_helper_absent_does_nothing_and_does_not_fail(): void {
		$provider = $this->provider( 'nginx-helper' );

		$this->assertFalse( $provider->is_active() );
		$this->assertFalse( $provider->purge_post( 77 ) );
		$this->assertFalse( $provider->purge_all() );
		$this->assertSame( array(), $this->log() );
	}

	// ---- Conjunto ------------------------------------------------------------------------------------------------

	public function test_the_purger_reports_no_provider_when_none_of_the_plugins_is_present(): void {
		$purger = new CachePurger( $this->settings() );

		$post = $purger->after_post_change( 77 );
		$site = $purger->after_global_change();

		$this->assertFalse( $post['purged'] );
		$this->assertFalse( $site['purged'] );
		$this->assertSame( array(), $this->log() );
	}

	public function test_the_new_providers_are_listed_after_the_existing_ones_with_stable_slugs(): void {
		$slugs = array_map( static fn( CacheProvider $p ): string => $p->slug(), KnownCacheProviders::all() );

		$this->assertSame(
			array( 'wp-rocket', 'litespeed-cache', 'w3-total-cache', 'swift-performance', 'wp-super-cache', 'wp-fastest-cache', 'sg-optimizer', 'breeze', 'nginx-helper' ),
			$slugs
		);
	}

	public function test_the_existing_providers_keep_calling_the_same_apis(): void {
		$this->plugin(
			'define( "LSCWP_V", "6.0" );
			 function rocket_clean_post( $id ) { $GLOBALS["nexo_cache_calls"][] = array( "rocket_clean_post", $id ); }
			 function rocket_clean_domain() { $GLOBALS["nexo_cache_calls"][] = array( "rocket_clean_domain" ); }
			 function w3tc_flush_post( $id ) { $GLOBALS["nexo_cache_calls"][] = array( "w3tc_flush_post", $id ); }
			 function w3tc_flush_all() { $GLOBALS["nexo_cache_calls"][] = array( "w3tc_flush_all" ); }
			 class Swift_Performance_Cache {
				public static function clear_cache_by_url( $url ) { $GLOBALS["nexo_cache_calls"][] = array( "swift_url", $url ); }
				public static function clear_all_cache() { $GLOBALS["nexo_cache_calls"][] = array( "swift_all" ); }
			 }'
		);
		$this->permalinks();
		$fire = static function ( string $hook, ...$args ): void {
			$GLOBALS['nexo_cache_calls'][] = array_merge( array( 'action', $hook ), $args );
		};
		$purger = new CachePurger( $this->settings(), KnownCacheProviders::all( $fire ) );

		$post = $purger->after_post_change( 77 );

		$this->assertSame( array( 'wp-rocket', 'litespeed-cache', 'w3-total-cache', 'swift-performance' ), $post['providers'] );
		$this->assertSame(
			array(
				array( 'rocket_clean_post', 77 ),
				array( 'action', 'litespeed_purge_post', 77 ),
				array( 'w3tc_flush_post', 77 ),
				array( 'swift_url', 'https://example.test/?p=77' ),
			),
			$this->log()
		);

		$GLOBALS['nexo_cache_calls'] = array();
		$site                        = $purger->after_global_change();

		$this->assertSame( array( 'wp-rocket', 'litespeed-cache', 'w3-total-cache', 'swift-performance' ), $site['providers'] );
		$this->assertSame(
			array( array( 'rocket_clean_domain' ), array( 'action', 'litespeed_purge_all' ), array( 'w3tc_flush_all' ), array( 'swift_all' ) ),
			$this->log()
		);
	}
}
