<?php
/**
 * Pruebas del lector seguro de URL del clonado de diseño (S2).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\Tests;

use NexoDev\NexoMCP\DesignClone\SafeFetcher;

/**
 * Cada regla de S2 por la interfaz pública, con DNS y red simulados.
 */
final class DesignCloneSafeFetcherTest extends NexoTestCase {

	/** @var array<string, list<string>> Host => IPs que devuelve el DNS simulado. */
	private array $dns = array();

	protected function setUp(): void {
		parent::setUp();
		$this->dns = array(
			'example.com' => array( '93.184.216.34' ),
			'cdn.example.org' => array( '8.8.8.8' ),
		);
	}

	private function fetcher(): SafeFetcher {
		return new SafeFetcher( fn( string $host ): array => $this->dns[ $host ] ?? array() );
	}

	/**
	 * @param array<string, mixed> $overrides Cambios sobre la respuesta 200 HTML.
	 * @return array<string, mixed>
	 */
	private function ok( array $overrides = array() ): array {
		return array_replace_recursive(
			array(
				'headers'  => array( 'content-type' => 'text/html; charset=UTF-8' ),
				'body'     => '<html></html>',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
			),
			$overrides
		);
	}

	/**
	 * @return list<string>
	 */
	private function requested(): array {
		return array_column( \WP_Test_State::$http_requests, 'url' );
	}

	private function assert_error( $result, string $code ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function test_non_http_scheme_is_rejected_without_requests(): void {
		foreach ( array( 'ftp://example.com/a', 'file:///etc/passwd', 'gopher://example.com', 'javascript:alert(1)', '//example.com/x', 'example.com/x' ) as $url ) {
			$this->assert_error( $this->fetcher()->fetch( $url, 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_credentials_in_url_are_rejected(): void {
		$this->assert_error( $this->fetcher()->fetch( 'https://user:pass@example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assert_error( $this->fetcher()->fetch( 'https://user@example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_missing_host_is_rejected(): void {
		$this->assert_error( $this->fetcher()->fetch( 'https:///path', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assert_error( $this->fetcher()->fetch( 'http://', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_private_ipv4_literals_are_rejected(): void {
		foreach ( array( '10.1.2.3', '127.0.0.1', '169.254.169.254', '192.168.1.5', '100.64.0.1', '172.16.0.1', '0.0.0.0', '224.0.0.1' ) as $ip ) {
			$this->assert_error( $this->fetcher()->fetch( "http://{$ip}/", 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_private_ipv6_literals_are_rejected(): void {
		foreach ( array( '::1', 'fc00::1', 'fd12:3456::1', 'fe80::1', '::', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1' ) as $ip ) {
			$this->assert_error( $this->fetcher()->fetch( "http://[{$ip}]/", 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_hostname_resolving_to_private_ranges_is_rejected(): void {
		foreach ( array( '10.0.0.8', '127.0.0.1', '169.254.1.1', '192.168.0.1', '100.100.0.1', '::1', 'fd00::5' ) as $ip ) {
			$this->dns['internal.example.com'] = array( $ip );
			$this->assert_error( $this->fetcher()->fetch( 'https://internal.example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_mixed_public_and_private_resolution_is_rejected(): void {
		$this->dns['mixed.example.com'] = array( '93.184.216.34', '10.0.0.1' );
		$this->assert_error( $this->fetcher()->fetch( 'https://mixed.example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_unresolvable_host_is_rejected(): void {
		$this->assert_error( $this->fetcher()->fetch( 'https://nope.example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_redirect_to_private_host_is_rejected_and_never_requested(): void {
		$this->dns['internal.example.com'] = array( '10.0.0.9' );
		\WP_Test_State::$http_handler      = fn(): array => $this->ok(
			array(
				'headers'  => array( 'location' => 'http://internal.example.com/secret' ),
				'response' => array( 'code' => 302 ),
			)
		);

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assert_error( $result, 'nexo_mcp_clone_url_private' );
		$this->assertSame( array( 'https://example.com/' ), $this->requested() );
	}

	public function test_redirect_to_non_http_scheme_is_rejected(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok(
			array(
				'headers'  => array( 'location' => 'file:///etc/passwd' ),
				'response' => array( 'code' => 301 ),
			)
		);

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assertSame( array( 'https://example.com/' ), $this->requested() );
	}

	public function test_redirect_cap_is_three(): void {
		\WP_Test_State::$http_handler = fn( string $url ): array => $this->ok(
			array(
				'headers'  => array( 'location' => $url . 'r' ),
				'response' => array( 'code' => 302 ),
			)
		);

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assert_error( $result, 'nexo_mcp_clone_too_many_redirects' );
		$this->assertSame(
			array( 'https://example.com/', 'https://example.com/r', 'https://example.com/rr', 'https://example.com/rrr' ),
			$this->requested()
		);
	}

	public function test_three_redirects_are_followed_and_relative_location_is_resolved(): void {
		$map                          = array(
			'https://example.com/a/b'       => array( 'location' => '../c' ),
			'https://example.com/c'         => array( 'location' => '/d?x=1' ),
			'https://example.com/d?x=1'     => array( 'location' => '//cdn.example.org/e' ),
		);
		\WP_Test_State::$http_handler = function ( string $url ) use ( $map ): array {
			if ( isset( $map[ $url ] ) ) {
				return $this->ok( array( 'headers' => $map[ $url ], 'response' => array( 'code' => 301 ) ) );
			}
			return $this->ok( array( 'body' => 'fin' ) );
		};

		$result = $this->fetcher()->fetch( 'https://example.com/a/b', 1000, SafeFetcher::KIND_HTML );

		$this->assertIsArray( $result );
		$this->assertSame( 'https://cdn.example.org/e', $result['final_url'] );
		$this->assertSame( 'fin', $result['body'] );
		$this->assertSame(
			array( 'https://example.com/a/b', 'https://example.com/c', 'https://example.com/d?x=1', 'https://cdn.example.org/e' ),
			$this->requested()
		);
	}

	public function test_redirect_without_location_is_an_error(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'response' => array( 'code' => 302 ) ) );

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_http_error' );
	}

	public function test_non_2xx_is_an_error(): void {
		foreach ( array( 404, 500, 403 ) as $code ) {
			\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'response' => array( 'code' => $code ) ) );
			$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_http_error' );
		}
	}

	public function test_wrong_content_type_is_rejected(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'headers' => array( 'content-type' => 'application/json' ) ) );
		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_content_type' );

		\WP_Test_State::$http_handler = fn(): array => $this->ok(); // text/html pedido como CSS.
		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/a.css', 1000, SafeFetcher::KIND_CSS ), 'nexo_mcp_clone_content_type' );

		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'headers' => array( 'content-type' => '' ) ) );
		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_content_type' );
	}

	public function test_content_types_without_charset_and_xhtml_are_accepted(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'headers' => array( 'content-type' => 'TEXT/HTML' ) ) );
		$this->assertIsArray( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ) );

		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'headers' => array( 'content-type' => 'application/xhtml+xml; charset=utf-8' ) ) );
		$this->assertIsArray( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ) );

		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'headers' => array( 'content-type' => 'text/css' ) ) );
		$this->assertIsArray( $this->fetcher()->fetch( 'https://example.com/a.css', 1000, SafeFetcher::KIND_CSS ) );
	}

	public function test_request_args_carry_safety_limits_and_size_cap(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$this->fetcher()->fetch( 'https://example.com/', 524288, SafeFetcher::KIND_CSS );

		$this->assertCount( 1, \WP_Test_State::$http_requests );
		$args = \WP_Test_State::$http_requests[0]['args'];
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 524288, $args['limit_response_size'] );
		$this->assertGreaterThan( 0, $args['timeout'] );
		$this->assertLessThanOrEqual( 8, $args['timeout'] );
	}

	public function test_oversized_body_is_an_error(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'body' => str_repeat( 'a', 11 ) ) );

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 10, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_too_large' );
	}

	public function test_transport_failure_is_reported(): void {
		\WP_Test_State::$http_handler = fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'timeout' );

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_fetch_failed' );
	}

	public function test_happy_path_returns_body_final_url_and_content_type(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok( array( 'body' => '<h1>Hola</h1>' ) );

		$result = $this->fetcher()->fetch( 'https://example.com/pagina', 2097152, SafeFetcher::KIND_HTML );

		$this->assertSame(
			array(
				'final_url'    => 'https://example.com/pagina',
				'body'         => '<h1>Hola</h1>',
				'content_type' => 'text/html',
			),
			$result
		);
		$this->assertSame( array( 'https://example.com/pagina' ), $this->requested() );
	}
}
