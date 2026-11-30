<?php
/**
 * Pruebas de la herramienta `analyze-site-design` (S2, S4, S7).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\Audit\AuditLogger;
use NexoDev\NexoMCP\Audit\AuditRepository;
use NexoDev\NexoMCP\Authorization\PermissionPolicy;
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
 * Lectura de la URL, hojas de estilos, advertencias y registro de la herramienta.
 */
final class DesignCloneToolTest extends NexoTestCase {

	/** @var array<string, array<string, mixed>> Respuestas HTTP simuladas por URL. */
	private array $routes = array();

	protected function setUp(): void {
		parent::setUp();
		\WP_Test_State::$user_id = 5;
		$html                    = (string) file_get_contents( __DIR__ . '/fixtures/design-clone/landing.html' );
		$this->routes            = array(
			'https://example.com/landing'           => $this->page( $html, 'text/html; charset=UTF-8' ),
			'https://example.com/assets/site.css?v=3' => $this->page( (string) file_get_contents( __DIR__ . '/fixtures/design-clone/site.css' ), 'text/css' ),
			'https://cdn.example.org/fonts.css'     => $this->page( (string) file_get_contents( __DIR__ . '/fixtures/design-clone/fonts.css' ), 'text/css' ),
		);
		\WP_Test_State::$http_handler = fn( string $url ) => $this->routes[ $url ] ?? new \WP_Error( 'http_request_failed', 'sin ruta' );
	}

	protected function tearDown(): void {
		// No dejar el doble de red ni las abilities registradas (cierres con el catálogo entero) en memoria.
		$this->routes                 = array();
		\WP_Test_State::$http_handler  = null;
		\WP_Test_State::$abilities     = array();
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private function page( string $body, string $type, int $code = 200 ): array {
		return array(
			'headers'  => array( 'content-type' => $type ),
			'body'     => $body,
			'response' => array( 'code' => $code, 'message' => 'x' ),
		);
	}

	private function reader(): SiteDesignReader {
		$dns = array( 'example.com' => array( '93.184.216.34' ), 'cdn.example.org' => array( '8.8.8.8' ), 'internal.example.net' => array( '10.0.0.5' ) );

		return new SiteDesignReader(
			new SafeFetcher( fn( string $host ): array => $dns[ $host ] ?? array(), static fn(): bool => true, static fn(): bool => true )
		);
	}

	/** @return list<string> */
	private function requested(): array {
		return array_column( \WP_Test_State::$http_requests, 'url' );
	}

	public function test_reads_page_and_stylesheets_and_returns_design_warnings_and_stats(): void {
		$out = $this->reader()->read( 'https://example.com/landing' );

		$this->assertIsArray( $out );
		$this->assertSame( array( 'design', 'warnings', 'stats' ), array_keys( $out ) );
		$this->assertSame( array( 'header', 'hero', 'features', 'cta', 'footer' ), array_column( $out['design']['sections'], 'role' ) );
		$this->assertSame( '#1a73e8', array_column( $out['design']['tokens']['colors'], 'value', 'role' )['primary'] );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertSame( 2, $out['stats']['stylesheets_read'] );
		$this->assertSame( 0, $out['stats']['stylesheets_failed'] );
		$this->assertSame(
			array( 'https://example.com/landing', 'https://example.com/assets/site.css?v=3', 'https://cdn.example.org/fonts.css' ),
			$this->requested()
		);
	}

	public function test_a_failed_stylesheet_is_skipped_with_a_warning(): void {
		$this->routes['https://cdn.example.org/fonts.css'] = $this->page( 'oops', 'text/css', 500 );

		$out = $this->reader()->read( 'https://example.com/landing' );

		$this->assertIsArray( $out );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertSame( 'stylesheet', $out['warnings'][0]['source'] );
		$this->assertStringContainsString( 'cdn.example.org/fonts.css', $out['warnings'][0]['message'] );
		$this->assertSame( 1, $out['stats']['stylesheets_read'] );
		$this->assertSame( 1, $out['stats']['stylesheets_failed'] );
		$this->assertSame( 'Poppins', array_column( $out['design']['tokens']['fonts'], 'family', 'role' )['heading'] );
	}

	public function test_a_failed_page_fetch_returns_the_error(): void {
		unset( $this->routes['https://example.com/landing'] );

		$out = $this->reader()->read( 'https://example.com/landing' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'nexo_mcp_clone_fetch_failed', $out->get_error_code() );
		$this->assertSame( array( 'https://example.com/landing' ), $this->requested() );
	}

	public function test_private_destinations_are_rejected_without_requests(): void {
		foreach ( array( 'http://127.0.0.1/', 'http://internal.example.net/', 'ftp://example.com/', 'file:///etc/passwd' ) as $url ) {
			$out = $this->reader()->read( $url );
			$this->assertInstanceOf( \WP_Error::class, $out, $url );
			$this->assertStringStartsWith( 'nexo_mcp_clone_url_', $out->get_error_code(), $url );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_stylesheets_pointing_to_private_hosts_are_skipped_not_requested(): void {
		$this->routes['https://example.com/landing'] = $this->page( '<html><head><link rel="stylesheet" href="http://internal.example.net/a.css"><link rel="stylesheet" href="http://169.254.169.254/b.css"></head><body><section><h1>Hola</h1></section></body></html>', 'text/html' );

		$out = $this->reader()->read( 'https://example.com/landing' );

		$this->assertIsArray( $out );
		$this->assertCount( 2, $out['warnings'] );
		$this->assertSame( array( 'https://example.com/landing' ), $this->requested() );
	}

	/** @return array<string, mixed> */
	private function ability( array $settings = array() ): array {
		\WP_Test_State::$abilities = array();
		$settings                  = $this->settings( array_merge( array( 'read_only' => false, 'builders_tools_enabled' => true ), $settings ) );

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
			$this->reader()
		) )->register_abilities();

		return \WP_Test_State::$abilities['nexo-mcp/analyze-site-design'];
	}

	public function test_the_tool_is_in_the_allowlist_and_registered_as_read_only(): void {
		$this->assertContains( 'nexo-mcp/analyze-site-design', ExtendedAbilityRegistrar::ABILITIES );

		$ability = $this->ability();

		$this->assertTrue( $ability['meta']['annotations']['readonly'] );
		$this->assertFalse( $ability['meta']['annotations']['destructive'] );
		$this->assertSame( array( 'url' ), $ability['input_schema']['required'] );
		$this->assertFalse( $ability['input_schema']['additionalProperties'] );
		$this->assertSame( 'string', $ability['input_schema']['properties']['url']['type'] );
	}

	public function test_permissions_follow_the_builders_read_gate_and_read_only_mode_allows_it(): void {
		$input = array( 'url' => 'https://example.com/landing' );

		\WP_Test_State::$caps['edit_pages'] = true;
		$this->assertTrue( $this->ability()['permission_callback']( $input ) );
		$this->assertTrue( $this->ability( array( 'read_only' => true ) )['permission_callback']( $input ), 'es de sólo lectura' );
		$this->assertNotTrue( $this->ability( array( 'builders_tools_enabled' => false ) )['permission_callback']( $input ) );

		\WP_Test_State::$caps['edit_pages'] = false;
		$this->assertNotTrue( $this->ability()['permission_callback']( $input ) );
	}

	public function test_con_alcances_por_conexion_exige_mcp_builders_y_no_basta_mcp_read(): void {
		$input = array( 'url' => 'https://example.com/landing' );
		\WP_Test_State::$caps['edit_pages'] = true;

		$this->connect_with_scopes( array( 'mcp:connect', 'mcp:read' ) );
		$this->assertNotTrue( $this->ability( array( 'enforce_connection_scopes' => true ) )['permission_callback']( $input ) );
		$this->connect_with_scopes( array( 'mcp:connect', 'mcp:read', 'mcp:write' ) );
		$this->assertNotTrue( $this->ability( array( 'enforce_connection_scopes' => true ) )['permission_callback']( $input ) );
		$this->connect_with_scopes( array( 'mcp:connect', 'mcp:read', 'mcp:builder_attrs', 'mcp:builders:dynamic', 'mcp:builders:components' ) );
		$this->assertNotTrue( $this->ability( array( 'enforce_connection_scopes' => true ) )['permission_callback']( $input ) );

		$this->connect_with_scopes( array( 'mcp:connect', 'mcp:read', 'mcp:builders' ) );
		$this->assertTrue( $this->ability( array( 'enforce_connection_scopes' => true ) )['permission_callback']( $input ) );
		$this->assertTrue( $this->ability( array( 'enforce_connection_scopes' => true, 'read_only' => true ) )['permission_callback']( $input ) );

		$this->connect_with_scopes( array( 'mcp:connect', 'mcp:read' ) );
		$this->assertTrue( $this->ability( array( 'enforce_connection_scopes' => false ) )['permission_callback']( $input ), 'sin alcances por conexión rige como get-design-system' );
	}

	public function test_execute_returns_design_and_a_url_error_is_a_wp_error(): void {
		\WP_Test_State::$caps['edit_pages'] = true;
		$ability                            = $this->ability();

		$out = $ability['execute_callback']( array( 'url' => 'https://example.com/landing' ) );
		$this->assertIsArray( $out );
		$this->assertArrayHasKey( 'design', $out );

		$err = $ability['execute_callback']( array( 'url' => 'http://127.0.0.1/' ) );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 'nexo_mcp_clone_url_private', $err->get_error_code() );

		$err = $ability['execute_callback']( array() );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 'nexo_mcp_clone_url_invalid', $err->get_error_code() );
	}
	/**
	 * @param array<string, int|float> $advance Segundos que avanza el reloj por cada URL pedida.
	 */
	private function timed_reader( float &$now, array $advance, ?float &$analysis_tick = null ): SiteDesignReader {
		$dns = array( 'example.com' => array( '93.184.216.34' ), 'cdn.example.org' => array( '8.8.8.8' ) );

		\WP_Test_State::$http_handler = function ( string $url ) use ( &$now, $advance ) {
			$now += (float) ( $advance[ $url ] ?? 0 );
			return $this->routes[ $url ] ?? new \WP_Error( 'http_request_failed', 'sin ruta' );
		};

		$clock = static function () use ( &$now ): float {
			return $now;
		};

		return new SiteDesignReader(
			new SafeFetcher( fn( string $host ): array => $dns[ $host ] ?? array(), static fn(): bool => true, static fn(): bool => true, $clock ),
			null,
			$clock
		);
	}

	public function test_stylesheets_are_skipped_with_a_warning_when_the_overall_budget_runs_low(): void {
		$now    = 0.0;
		$reader = $this->timed_reader(
			$now,
			array(
				'https://example.com/landing'             => 12,
				'https://example.com/assets/site.css?v=3' => 9,
			)
		);

		$out = $reader->read( 'https://example.com/landing' );

		$this->assertIsArray( $out );
		$this->assertSame(
			array( 'https://example.com/landing', 'https://example.com/assets/site.css?v=3' ),
			$this->requested(),
			'la segunda hoja ya no se pide'
		);
		$this->assertSame( 1, $out['stats']['stylesheets_read'] );
		$this->assertSame( 1, $out['stats']['stylesheets_failed'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertSame( 'stylesheet', $out['warnings'][0]['source'] );
		$this->assertStringContainsString( 'cdn.example.org/fonts.css', $out['warnings'][0]['message'] );
	}

	public function test_a_slow_page_leaves_every_stylesheet_skipped_but_still_analyzes(): void {
		$now    = 0.0;
		$reader = $this->timed_reader( $now, array( 'https://example.com/landing' => 21 ) );

		$out = $reader->read( 'https://example.com/landing' );

		$this->assertIsArray( $out );
		$this->assertSame( array( 'https://example.com/landing' ), $this->requested() );
		$this->assertSame( 0, $out['stats']['stylesheets_read'] );
		$this->assertSame( 2, $out['stats']['stylesheets_failed'] );
		$this->assertCount( 2, $out['warnings'] );
		$this->assertNotSame( array(), $out['design']['sections'] );
	}

	public function test_the_page_fetch_gets_the_overall_budget_minus_the_analysis_reserve(): void {
		$now = 0.0;
		$reader = $this->timed_reader( $now, array() );
		$this->routes['https://example.com/slow'] = $this->page( '<html><body><section><h1>Hola</h1></section></body></html>', 'text/html' );
		$hops = 0;
		\WP_Test_State::$http_handler = function ( string $url ) use ( &$now, &$hops ) {
			$now += 12.0;
			++$hops;
			return $hops <= 2
				? array( 'headers' => array( 'location' => 'https://example.com/slow' ), 'body' => '', 'response' => array( 'code' => 302, 'message' => 'Found' ) )
				: $this->routes[ $url ];
		};

		$out = $reader->read( 'https://example.com/landing' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'nexo_mcp_clone_timeout', $out->get_error_code() );
		$this->assertCount( 2, $this->requested(), 'a los 24 s, pasado el tope de 20 s de la página, el tercer salto ya no sale' );
	}
}
