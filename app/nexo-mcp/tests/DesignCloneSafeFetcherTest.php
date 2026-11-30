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

	/** @var list<array{0: int, 1: mixed}> Opciones de curl que el lector instaló, en orden. */
	private array $curl_options = array();

	/** Disponibilidad de curl que ve el lector (el transporte real depende del PHP del servidor). */
	private bool $curl_available = true;

	/** Resultado de `curl_setopt()` que ve el lector. */
	private bool $setopt_result = true;

	/** Reloj inyectado (segundos); null = el real. */
	private ?\Closure $clock = null;

	private function fetcher(): SafeFetcher {
		return new SafeFetcher(
			fn( string $host ): array => $this->dns[ $host ] ?? array(),
			function ( $handle, int $option, $value ): bool {
				$this->curl_options[] = array( $option, $value );
				return $this->setopt_result;
			},
			fn(): bool => $this->curl_available,
			$this->clock
		);
	}

	/**
	 * Entradas CURLOPT_RESOLVE instaladas, una por petición.
	 *
	 * @return list<list<string>>
	 */
	private function pins(): array {
		$out = array();
		foreach ( $this->curl_options as $opt ) {
			$this->assertSame( \defined( 'CURLOPT_RESOLVE' ) ? CURLOPT_RESOLVE : 10203, $opt[0] );
			$out[] = $opt[1];
		}
		return $out;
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

	// ---------------------------------------------------------------- Fijado de la conexión (DNS rebinding)

	public function test_connection_is_pinned_to_all_validated_ips_on_every_hop(): void {
		$this->dns['example.com']     = array( '93.184.216.34', '8.8.4.4' );
		\WP_Test_State::$http_handler = function ( string $url ): array {
			if ( 'https://example.com/' === $url ) {
				return $this->ok( array( 'headers' => array( 'location' => 'http://cdn.example.org:8080/p' ), 'response' => array( 'code' => 302 ) ) );
			}
			return $this->ok();
		};

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertIsArray( $result );
		$this->assertSame(
			array( array( 'example.com:443:93.184.216.34,8.8.4.4' ), array( 'cdn.example.org:8080:8.8.8.8' ) ),
			$this->pins()
		);
	}

	public function test_ipv6_pin_uses_brackets_and_http_default_port(): void {
		$this->dns['v6.example.com']  = array( '2606:4700::1111' );
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$this->fetcher()->fetch( 'http://v6.example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertSame( array( array( 'v6.example.com:80:[2606:4700::1111]' ) ), $this->pins() );
	}

	public function test_pin_hooks_exist_only_during_the_request_and_are_removed_after_success(): void {
		$during                       = array();
		\WP_Test_State::$http_handler = function () use ( &$during ): array {
			$during = array(
				'action' => count( \WP_Test_State::$actions['http_api_curl'] ?? array() ),
				'filter' => count( array_filter( \WP_Test_State::$hooks, static fn( array $h ): bool => 'http_api_transports' === $h[0] ) ),
			);
			return $this->ok();
		};

		$this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertSame( array( 'action' => 1, 'filter' => 0 ), $during );
		$this->assertSame( array(), \WP_Test_State::$actions['http_api_curl'] ?? array() );
	}

	public function test_pin_hooks_are_removed_after_a_transport_error_and_after_an_http_error(): void {
		\WP_Test_State::$http_handler = fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'timeout' );
		$this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );
		$this->assertSame( array(), \WP_Test_State::$actions['http_api_curl'] ?? array() );

		\WP_Test_State::$http_handler = function (): never {
			throw new \RuntimeException( 'boom' );
		};
		try {
			$this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );
			$this->fail( 'Debía propagar la excepción.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertSame( array(), \WP_Test_State::$actions['http_api_curl'] ?? array() );
	}

	public function test_fetch_is_refused_when_curl_is_not_available(): void {
		// Sin curl, Requests cae a sockets y la petición saldría sin fijar: no debe hacerse ninguna.
		$this->curl_available         = false;
		\WP_Test_State::$http_transports = array( 'streams' );
		\WP_Test_State::$http_handler    = fn(): array => $this->ok();

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_not_pinned' );
		$this->assertSame( array(), $this->requested() );
		$this->assertSame( array(), $this->pins() );
		$this->assertSame( array(), \WP_Test_State::$actions['http_api_curl'] ?? array() );
	}

	public function test_ip_literal_host_without_curl_is_still_fetched(): void {
		$this->curl_available         = false;
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$this->assertIsArray( $this->fetcher()->fetch( 'https://8.8.8.8/', 1000, SafeFetcher::KIND_HTML ) );
	}

	public function test_fetch_is_refused_when_the_pin_never_ran(): void {
		\WP_Test_State::$http_force_streams = true;
		\WP_Test_State::$http_handler       = fn(): array => $this->ok();

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assert_error( $result, 'nexo_mcp_clone_not_pinned' );
		$this->assertSame( array(), $this->pins() );
	}

	public function test_no_transport_filter_is_registered_at_any_time(): void {
		$seen                         = null;
		\WP_Test_State::$http_handler = function () use ( &$seen ): array {
			$seen = array_filter( \WP_Test_State::$hooks, static fn( array $h ): bool => 'http_api_transports' === $h[0] );
			return $this->ok();
		};

		$this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertSame( array(), $seen );
	}

	public function test_ip_literal_hosts_need_no_pin(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$result = $this->fetcher()->fetch( 'https://8.8.8.8/', 1000, SafeFetcher::KIND_HTML );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->pins() );
	}

	// ------------------------------------------------------------------------------ Endurecimiento

	public function test_percent_in_host_is_rejected(): void {
		foreach ( array( 'http://exa%6dple.com/', 'http://127.0.0.%31/', 'http://[fe80::1%25eth0]/' ) as $url ) {
			$this->assert_error( $this->fetcher()->fetch( $url, 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_transition_and_special_ipv6_ranges_are_rejected(): void {
		foreach ( array( '2002:7f00:1::1', '2002:808:808::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '64:ff9b:1::1', 'fec0::1', '::ffff:0:7f00:1', '64:ff9b::a00:1' ) as $ip ) {
			$this->assert_error( $this->fetcher()->fetch( "http://[{$ip}]/", 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		}
		$this->assert_error( $this->fetcher()->fetch( 'http://192.88.99.1/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_public_mapped_ipv6_is_still_accepted(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$this->assertIsArray( $this->fetcher()->fetch( 'http://[::ffff:8.8.8.8]/', 1000, SafeFetcher::KIND_HTML ) );
	}

	// ------------------------------------------------------------------- Regresiones del verificador

	public function test_every_redirect_location_is_revalidated_before_it_is_requested(): void {
		$locations = array(
			'//127.0.0.1/x'                 => 'nexo_mcp_clone_url_private',
			'HTTP://169.254.169.254/'       => 'nexo_mcp_clone_url_private',
			'http://0x7f.1/'                => 'nexo_mcp_clone_url_invalid',
			'http://evil.com\\@127.0.0.1/'  => 'nexo_mcp_clone_url_invalid',
			'http:/127.0.0.1/'              => 'nexo_mcp_clone_url_invalid',
			'http://unknown.invalid/'       => 'nexo_mcp_clone_url_private',
		);

		foreach ( $locations as $location => $code ) {
			\WP_Test_State::$http_requests = array();
			\WP_Test_State::$http_handler  = fn(): array => $this->ok( array( 'headers' => array( 'location' => $location ), 'response' => array( 'code' => 302 ) ) );

			$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), $code );
			$this->assertSame( array( 'https://example.com/' ), $this->requested(), $location );
		}
	}

	public function test_numeric_and_encoded_hosts_are_rejected_without_requests(): void {
		$hosts = array( '017700000001', '127.1', '2130706433', '0177.0.0.1', '0', '127.0.0.%31', '[::127.0.0.1]', '[64:ff9b::7f00:1]', '127.0.0.1.', '[fe80::1%25eth0]' );

		foreach ( $hosts as $host ) {
			$result = $this->fetcher()->fetch( "http://{$host}/", 1000, SafeFetcher::KIND_HTML );
			$this->assertInstanceOf( \WP_Error::class, $result, $host );
			$this->assertContains( $result->get_error_code(), array( 'nexo_mcp_clone_url_invalid', 'nexo_mcp_clone_url_private' ), $host );
		}
		$this->assertSame( array(), $this->requested() );
	}

	public function test_redirect_loop_stops_after_four_requests(): void {
		\WP_Test_State::$http_handler = fn( string $url ): array => $this->ok(
			array(
				'headers'  => array( 'location' => 'https://example.com/' === $url ? 'https://cdn.example.org/' : 'https://example.com/' ),
				'response' => array( 'code' => 302 ),
			)
		);

		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_too_many_redirects' );
		$this->assertCount( 4, $this->requested() );
	}

	// ------------------------------------------------------------------------- Tercera ronda

	public function test_pin_entry_lists_every_validated_ip_with_ipv6_bracketed(): void {
		$this->dns['example.com']     = array( '93.184.216.34', '2606:4700::1111', '93.184.216.34', '8.8.4.4' );
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertSame( array( array( 'example.com:443:93.184.216.34,[2606:4700::1111],8.8.4.4' ) ), $this->pins() );
	}

	public function test_failed_pin_aborts_before_sending(): void {
		$this->setopt_result = false;
		$calls               = 0;
		\WP_Test_State::$http_handler = function () use ( &$calls ): array {
			++$calls;
			return $this->ok();
		};

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assert_error( $result, 'nexo_mcp_clone_not_pinned' );
		$this->assertSame( 0, $calls );
		$this->assertSame( array(), $this->requested() );
		$this->assertSame( array(), \WP_Test_State::$actions['http_api_curl'] ?? array() );
	}

	public function test_trailing_dot_host_pins_both_spellings(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$result = $this->fetcher()->fetch( 'https://example.com./', 1000, SafeFetcher::KIND_HTML );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 'example.com.:443:93.184.216.34', 'example.com:443:93.184.216.34' ) ), $this->pins() );
	}

	public function test_overall_deadline_is_shared_across_hops(): void {
		$now         = 1000.0;
		$this->clock = static function () use ( &$now ): float {
			return $now;
		};
		\WP_Test_State::$http_handler = function ( string $url ) use ( &$now ): array {
			$now += 9;
			return $this->ok( array( 'headers' => array( 'location' => $url . 'x' ), 'response' => array( 'code' => 302 ) ) );
		};

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assert_error( $result, 'nexo_mcp_clone_timeout' );
		$this->assertCount( 3, $this->requested() );
		$timeouts = array_map( static fn( array $r ): float => (float) $r['args']['timeout'], \WP_Test_State::$http_requests );
		$this->assertEqualsWithDelta( array( 8.0, 8.0, 2.0 ), $timeouts, 0.001 );
	}

	public function test_surrounding_whitespace_of_the_url_is_trimmed_but_inner_control_chars_are_not(): void {
		\WP_Test_State::$http_handler = fn(): array => $this->ok();

		$result = $this->fetcher()->fetch( "  \thttps://example.com/p\n ", 1000, SafeFetcher::KIND_HTML );
		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.com/p', $result['final_url'] );

		\WP_Test_State::$http_requests = array();
		$this->assert_error( $this->fetcher()->fetch( "https://exa\tmple.com/", 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assert_error( $this->fetcher()->fetch( "https://example.com/a\nb", 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_invalid' );
		$this->assertSame( array(), $this->requested() );
	}

	public function test_spaces_in_redirect_location_are_percent_encoded(): void {
		\WP_Test_State::$http_handler = function ( string $url ): array {
			if ( 'https://example.com/' === $url ) {
				return $this->ok( array( 'headers' => array( 'location' => '/a b/c?q=x y' ), 'response' => array( 'code' => 302 ) ) );
			}
			return $this->ok();
		};

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML );

		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.com/a%20b/c?q=x%20y', $result['final_url'] );
		$this->assertSame( array( 'https://example.com/', 'https://example.com/a%20b/c?q=x%20y' ), $this->requested() );
	}

	public function test_default_curl_availability_check_returns_a_bool(): void {
		$fetcher  = new SafeFetcher();
		$property = new \ReflectionProperty( $fetcher, 'curl_available' );

		$this->assertIsBool( ( $property->getValue( $fetcher ) )() );
	}

	public function test_default_resolver_resolves_localhost_to_a_private_address(): void {
		$fetcher = new SafeFetcher();

		$this->assert_error( $fetcher->fetch( 'http://localhost/', 1000, SafeFetcher::KIND_HTML ), 'nexo_mcp_clone_url_private' );
		$this->assertSame( array(), $this->requested() );
		$this->assertContains( '127.0.0.1', SafeFetcher::resolve_host( 'localhost' ) );
	}
	public function test_a_per_call_time_cap_shorter_than_the_default_is_honoured(): void {
		$now         = 0.0;
		$this->clock = static function () use ( &$now ): float {
			return $now;
		};
		\WP_Test_State::$http_handler = function () use ( &$now ) {
			$now += 5.0;
			return array(
				'headers'  => array( 'location' => 'https://example.com/next' ),
				'body'     => '',
				'response' => array( 'code' => 302, 'message' => 'Found' ),
			);
		};

		$result = $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML, 7.0 );

		$this->assert_error( $result, 'nexo_mcp_clone_timeout' );
		$this->assertCount( 2, $this->requested(), 'el segundo salto sale con tiempo y el tercero ya no' );
	}

	public function test_a_zero_time_cap_requests_nothing(): void {
		$this->assert_error( $this->fetcher()->fetch( 'https://example.com/', 1000, SafeFetcher::KIND_HTML, 0.0 ), 'nexo_mcp_clone_timeout' );
		$this->assertSame( array(), $this->requested() );
	}
}
