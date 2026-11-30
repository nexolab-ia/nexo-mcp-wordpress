<?php
/**
 * Lector seguro de URL públicas para el clonado de diseño.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * Descarga el HTML de una página o una hoja de estilos protegiéndose del SSRF.
 *
 * Reglas: sólo `http`/`https` absolutas, con host y sin credenciales; el host debe
 * resolver y TODAS sus direcciones deben ser públicas (nada privado, reservado,
 * loopback, link-local, CGNAT, multicast ni sin especificar, tampoco IPv4 mapeada
 * en IPv6). Las redirecciones se siguen a mano (máximo 3) y cada salto se valida
 * entero —esquema y DNS— antes de pedirlo. Tiene tope de tiempo, de tamaño y de
 * tipo de contenido; un estado distinto de 2xx es un error.
 *
 * DNS rebinding (TOCTOU): comprobar la resolución y dejar que curl resuelva otra
 * vez al conectar dejaría una ventana, y `wp_http_validate_url()` no bloquea
 * 169.254/16, 100.64/10 ni IPv6. Por eso cada petición queda fijada a la IP ya
 * validada: una acción `http_api_curl` de un solo uso instala `CURLOPT_RESOLVE`
 * (`host:puerto:ip1,ip2,…`, con TODAS las IP validadas para que curl pueda pasar
 * a otra si una falla, y una entrada por grafía del host: con y sin punto final)
 * y se retira al terminar la petición, con éxito, error o excepción. Si curl no
 * acepta la opción se aborta ANTES de enviar. Todo el `fetch()` comparte un plazo
 * total de 20 s: el tiempo de cada salto es `min( 8, lo que queda )` y al agotarse
 * devuelve `nexo_mcp_clone_timeout`.
 *
 * Sólo curl sabe fijar: en WordPress 6.9 `WP_Http::request()` ya no consulta
 * `http_api_transports`, y sin curl Requests cae a sockets y la petición saldría
 * sin fijar. Por eso, ANTES de cualquier petición a un host por nombre se
 * comprueba que curl esté disponible (`\WpOrg\Requests\Transport\Curl::test()`,
 * o `curl_init` si esa clase no existe) y, si no, se devuelve
 * `nexo_mcp_clone_not_pinned` sin pedir nada. Si curl existe pero la acción no
 * llegó a ejecutarse (un plugin que cortocircuita la petición), la respuesta se
 * descarta con el mismo código. `reject_unsafe_urls` sigue activo como segunda
 * capa. Residuales: ese último caso ya envió la petición; un proxy HTTP
 * configurado en WordPress resuelve el destino por su cuenta y no queda fijado;
 * un host que es una IP literal no se resuelve y no necesita fijado.
 *
 * Devuelve `array{final_url: string, body: string, content_type: string}` o un
 * `WP_Error` con código estable: `nexo_mcp_clone_url_invalid`,
 * `nexo_mcp_clone_url_private`, `nexo_mcp_clone_too_many_redirects`,
 * `nexo_mcp_clone_http_error`, `nexo_mcp_clone_content_type`,
 * `nexo_mcp_clone_too_large`, `nexo_mcp_clone_not_pinned`, `nexo_mcp_clone_timeout`, `nexo_mcp_clone_fetch_failed`.
 */
final class SafeFetcher {

	public const KIND_HTML = 'html';
	public const KIND_CSS  = 'css';

	/** Tope de HTML: 2 MB. */
	public const MAX_HTML_BYTES = 2097152;

	/** Tope de cada hoja de estilos: 512 KB. */
	public const MAX_CSS_BYTES = 524288;

	private const MAX_REDIRECTS = 3;
	private const TIMEOUT       = 8;

	/** Plazo total de un `fetch()`, repartido entre todos los saltos. */
	private const DEADLINE = 20;

	private const TYPES = array(
		self::KIND_HTML => array( 'text/html', 'application/xhtml+xml' ),
		self::KIND_CSS  => array( 'text/css' ),
	);

	/**
	 * Redes IPv4 no públicas que `FILTER_FLAG_NO_*_RANGE` no cubre (o no en todas las versiones).
	 */
	private const BLOCKED_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/**
	 * Redes IPv6 no públicas.
	 */
	private const BLOCKED_V6 = array(
		'::/128',
		'::1/128',
		'100::/64',
		'2001::/32',
		'2001:db8::/32',
		'2002::/16',
		'64:ff9b:1::/48',
		'::ffff:0:0:0/96',
		'fec0::/10',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	);

	/**
	 * Resolutor de nombres de host.
	 *
	 * @var callable(string): array<int, string>
	 */
	private $resolver;

	/**
	 * Instala una opción en el manejador de curl.
	 *
	 * @var callable(mixed, int, mixed): bool
	 */
	private $curl_setopt;

	/**
	 * Indica si curl está disponible para fijar la conexión.
	 *
	 * @var callable(): bool
	 */
	private $curl_available;

	/**
	 * Reloj en segundos (con decimales).
	 *
	 * @var callable(): float
	 */
	private $clock;

	/**
	 * Crea el lector.
	 *
	 * @param (callable(string): array<int, string>)|null $resolver    Resuelve un host a sus IP (v4 y v6); por omisión, el DNS del sistema.
	 * @param (callable(mixed, int, mixed): bool)|null    $curl_setopt Instala una opción en el manejador de curl; por omisión, `curl_setopt()`.
	 * @param (callable(): bool)|null                     $curl_available Indica si curl puede usarse; por omisión, `Curl::test()` de Requests (o `curl_init`).
	 * @param (callable(): float)|null                    $clock          Reloj en segundos para el plazo total; por omisión, `microtime( true )`.
	 */
	public function __construct( ?callable $resolver = null, ?callable $curl_setopt = null, ?callable $curl_available = null, ?callable $clock = null ) {
		$this->clock          = $clock ?? static fn(): float => microtime( true );
		$this->resolver       = $resolver ?? array( self::class, 'resolve_host' );
		$this->curl_setopt    = $curl_setopt ?? static fn( $handle, int $option, $value ): bool => curl_setopt( $handle, $option, $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- fija la conexión a la IP validada.
		$this->curl_available = $curl_available ?? static fn(): bool => class_exists( '\WpOrg\Requests\Transport\Curl' )
			? (bool) \WpOrg\Requests\Transport\Curl::test()
			: function_exists( 'curl_init' );
	}

	/**
	 * Descarga una URL.
	 *
	 * @param string     $url       URL absoluta.
	 * @param int        $max_bytes Tope del cuerpo en bytes.
	 * @param string     $kind      `KIND_HTML` o `KIND_CSS`.
	 * @param float|null $max_seconds Plazo total de esta lectura si es menor a 20 s (0 = no pide nada).
	 * @return array{final_url: string, body: string, content_type: string}|WP_Error
	 */
	public function fetch( string $url, int $max_bytes, string $kind, ?float $max_seconds = null ) {
		$allowed = self::TYPES[ $kind ] ?? null;

		if ( null === $allowed || $max_bytes < 1 ) {
			return new WP_Error( 'nexo_mcp_clone_url_invalid', __( 'Petición de lectura no válida.', 'nexo-mcp' ) );
		}

		$current  = trim( $url );
		$limit    = null === $max_seconds ? (float) self::DEADLINE : min( (float) self::DEADLINE, max( 0.0, $max_seconds ) );
		$deadline = ( $this->clock )() + $limit;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$checked = $this->validate( $current );

			if ( $checked instanceof WP_Error ) {
				return $checked;
			}

			$remaining = $deadline - ( $this->clock )();

			if ( $remaining <= 0 ) {
				return new WP_Error( 'nexo_mcp_clone_timeout', __( 'La lectura de la URL superó el tiempo total permitido.', 'nexo-mcp' ) );
			}

			$response = $this->request( $current, $checked, $max_bytes, $allowed, min( (float) self::TIMEOUT, $remaining ) );

			if ( is_wp_error( $response ) && 'nexo_mcp_clone_not_pinned' === $response->get_error_code() ) {
				return $response;
			}

			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'nexo_mcp_clone_fetch_failed', __( 'No se pudo leer la URL: el sitio no respondió o la conexión falló.', 'nexo-mcp' ) );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_array( $location ) ? (string) ( $location[0] ?? '' ) : (string) $location;

				if ( '' === trim( $location ) ) {
					return new WP_Error( 'nexo_mcp_clone_http_error', __( 'La URL redirige sin indicar a dónde.', 'nexo-mcp' ) );
				}

				if ( self::MAX_REDIRECTS === $hop ) {
					return new WP_Error( 'nexo_mcp_clone_too_many_redirects', __( 'La URL redirige demasiadas veces (máximo 3).', 'nexo-mcp' ) );
				}

				$current = self::resolve_location( $current, str_replace( ' ', '%20', trim( $location ) ) );
				continue;
			}

			if ( $status < 200 || $status > 299 ) {
				return new WP_Error(
					'nexo_mcp_clone_http_error',
					/* translators: %d: HTTP status code. */
					sprintf( __( 'La URL respondió con el estado HTTP %d.', 'nexo-mcp' ), $status )
				);
			}

			$type = wp_remote_retrieve_header( $response, 'content-type' );
			$type = is_array( $type ) ? (string) ( $type[0] ?? '' ) : (string) $type;
			$type = strtolower( trim( explode( ';', $type )[0] ) );

			if ( ! in_array( $type, $allowed, true ) ) {
				return new WP_Error(
					'nexo_mcp_clone_content_type',
					/* translators: %s: expected content types. */
					sprintf( __( 'El contenido no es del tipo esperado (%s).', 'nexo-mcp' ), implode( ', ', $allowed ) )
				);
			}

			$body = (string) wp_remote_retrieve_body( $response );

			// WordPress corta el cuerpo en el tope: llegar a él significa que pudo quedar truncado.
			if ( strlen( $body ) >= $max_bytes ) {
				return new WP_Error(
					'nexo_mcp_clone_too_large',
					/* translators: %d: size limit in bytes. */
					sprintf( __( 'El contenido supera el tamaño máximo permitido (%d bytes).', 'nexo-mcp' ), $max_bytes )
				);
			}

			return array(
				'final_url'    => $current,
				'body'         => $body,
				'content_type' => $type,
			);
		}

		return new WP_Error( 'nexo_mcp_clone_too_many_redirects', __( 'La URL redirige demasiadas veces (máximo 3).', 'nexo-mcp' ) );
	}

	/**
	 * Hace la petición con la conexión fijada a la IP validada.
	 *
	 * @param string                                                                    $url       URL ya validada.
	 * @param array{hosts: array<int, string>, port: int, ips: array<int, string>|null} $target Destino validado.
	 * @param int                                                                       $max_bytes Tope del cuerpo.
	 * @param array<int, string>                                                        $allowed   Tipos de contenido aceptados.
	 * @param float                                                                     $timeout   Plazo de esta petición, en segundos.
	 * @return array<string, mixed>|WP_Error
	 */
	private function request( string $url, array $target, int $max_bytes, array $allowed, float $timeout ) {
		$args   = array(
			'timeout'             => $timeout,
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => $max_bytes,
			'headers'             => array( 'Accept' => implode( ', ', $allowed ) ),
		);
		$pinned = false;
		$ips    = $target['ips'];

		// Una IP literal no se resuelve: no hay nada que fijar.
		if ( null === $ips ) {
			return wp_safe_remote_get( $url, $args );
		}

		// Sin curl la petición saldría sin fijar: no se hace.
		if ( ! ( $this->curl_available )() ) {
			return new WP_Error( 'nexo_mcp_clone_not_pinned', __( 'No se pudo fijar la conexión a la dirección verificada (se requiere curl); se rechaza la lectura por seguridad.', 'nexo-mcp' ) );
		}

		// Todas las IP validadas (curl >= 7.59 admite la lista y puede pasar a la siguiente si una falla),
		// para cada grafía del host que curl pueda ver (con y sin punto final).
		$list    = implode( ',', array_map( static fn( string $ip ): string => str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip, $ips ) );
		$entries = array_map( static fn( string $host ): string => $host . ':' . $target['port'] . ':' . $list, $target['hosts'] );
		$on_curl = function ( $handle, $parsed_args = null, $request_url = null ) use ( $entries, $url, &$pinned ): void {
			if ( is_string( $request_url ) && $request_url !== $url ) {
				return;
			}

			$option = defined( 'CURLOPT_RESOLVE' ) ? (int) CURLOPT_RESOLVE : 10203;
			$pinned = true === ( $this->curl_setopt )( $handle, $option, $entries );

			// Sin fijar no se envía nada: se aborta antes de la conexión.
			if ( ! $pinned ) {
				throw new PinFailure( 'No se pudo instalar CURLOPT_RESOLVE.' );
			}
		};

		add_action( 'http_api_curl', $on_curl, 10, 3 );

		try {
			$response = wp_safe_remote_get( $url, $args );
		} catch ( PinFailure $e ) {
			$response = new WP_Error( 'nexo_mcp_clone_not_pinned', __( 'No se pudo fijar la conexión a la dirección verificada; se rechaza la lectura por seguridad.', 'nexo-mcp' ) );
		} finally {
			remove_action( 'http_api_curl', $on_curl, 10 );
		}

		if ( ! $pinned && ! is_wp_error( $response ) ) {
			return new WP_Error( 'nexo_mcp_clone_not_pinned', __( 'No se pudo fijar la conexión a la dirección verificada (se requiere curl); se rechaza la lectura por seguridad.', 'nexo-mcp' ) );
		}

		return $response;
	}

	/**
	 * Valida esquema, host, credenciales y DNS de una URL.
	 *
	 * @param string $url URL a validar.
	 * @return array{hosts: array<int, string>, port: int, ips: array<int, string>|null}|WP_Error Destino validado: `ips` son las direcciones a las que se fija la conexión (null si el host ya es una IP).
	 */
	private function validate( string $url ) {
		$invalid = new WP_Error( 'nexo_mcp_clone_url_invalid', __( 'La URL no es válida: debe ser absoluta, http o https, con dominio y sin usuario ni contraseña.', 'nexo-mcp' ) );

		if ( 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return $invalid;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return $invalid;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $invalid;
		}

		$url_host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$host     = rtrim( trim( $url_host, '[]' ), '.' );

		// `%` en el host sirve para codificar (127.0.0.%31) o para zonas IPv6 (fe80::1%25eth0).
		if ( '' === $host || str_contains( $url_host, '%' ) ) {
			return $invalid;
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( (string) $parts['scheme'] ) ? 443 : 80 );

		$private = new WP_Error( 'nexo_mcp_clone_url_private', __( 'La URL apunta a una dirección privada, reservada o que no se puede resolver; sólo se leen sitios públicos.', 'nexo-mcp' ) );

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host ) ? array(
				'hosts' => array( $host ),
				'port'  => $port,
				'ips'   => null,
			) : $private;
		}

		// Formas numéricas raras de IPv4 (entera, hexadecimal, octal) que el sistema resuelve a una IP.
		if ( 1 === preg_match( '/^(0x[0-9a-f]*|\d+)(\.(0x[0-9a-f]*|\d+))*$/i', $host ) ) {
			return $invalid;
		}

		$ips = ( $this->resolver )( $host );

		if ( array() === $ips ) {
			return $private;
		}

		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return $private;
			}
		}

		return array(
			'hosts' => array_values( array_unique( array( $url_host, $host ) ) ),
			'port'  => $port,
			'ips'   => array_values( array_unique( $ips ) ),
		);
	}

	/**
	 * Resuelve un host a sus IPv4 e IPv6 con el DNS del sistema.
	 *
	 * @param string $host Nombre de host.
	 * @return array<int, string>
	 */
	public static function resolve_host( string $host ): array {
		$ips  = array();
		$ipv4 = gethostbynamel( $host );

		if ( is_array( $ipv4 ) ) {
			$ips = $ipv4;
		}

		if ( function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- un fallo de DNS equivale a "sin AAAA".

			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return $ips;
	}

	/**
	 * Indica si una IP es pública (ni privada, ni reservada, ni de loopback, link-local, multicast…).
	 *
	 * @param string $ip Dirección IPv4 o IPv6 (con o sin corchetes).
	 */
	private static function is_public_ip( string $ip ): bool {
		$packed = @inet_pton( trim( $ip, '[]' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- IP malformada => false.

		if ( false === $packed ) {
			return false;
		}

		if ( 16 === strlen( $packed ) ) {
			// IPv4 mapeada (::ffff:a.b.c.d), compatible (::a.b.c.d) y NAT64 (64:ff9b::/96): se juzga la IPv4 que lleva dentro.
			$prefix = substr( $packed, 0, 12 );

			if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix || "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix ) {
				return self::is_public_ip( (string) inet_ntop( substr( $packed, 12 ) ) );
			}

			if ( str_repeat( "\0", 12 ) === $prefix && "\0\0\0\0" !== substr( $packed, 12 ) && "\0\0\0\1" !== substr( $packed, 12 ) ) {
				return self::is_public_ip( (string) inet_ntop( substr( $packed, 12 ) ) );
			}

			return ! self::in_any( $packed, self::BLOCKED_V6 );
		}

		return ! self::in_any( $packed, self::BLOCKED_V4 );
	}

	/**
	 * Indica si la IP en binario cae en alguna de las redes.
	 *
	 * @param string             $packed IP en binario.
	 * @param array<int, string> $cidrs  Redes `ip/prefijo`.
	 */
	private static function in_any( string $packed, array $cidrs ): bool {
		foreach ( $cidrs as $cidr ) {
			list( $net, $bits ) = explode( '/', $cidr );
			$base               = (string) inet_pton( $net );

			if ( strlen( $base ) !== strlen( $packed ) ) {
				continue;
			}

			$bits  = (int) $bits;
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;

			if ( substr( $packed, 0, $bytes ) !== substr( $base, 0, $bytes ) ) {
				continue;
			}

			if ( 0 === $rest ) {
				return true;
			}

			$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

			if ( ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resuelve el `Location` de una redirección contra la URL actual (RFC 3986 §5.2).
	 *
	 * @param string $base     URL actual.
	 * @param string $location Valor de la cabecera `Location`.
	 */
	private static function resolve_location( string $base, string $location ): string {
		$b = wp_parse_url( $base );
		$b = is_array( $b ) ? $b : array();

		$scheme    = (string) ( $b['scheme'] ?? 'http' );
		$authority = (string) ( $b['host'] ?? '' ) . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );

		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) ) {
			return $location;
		}

		if ( str_starts_with( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}

		$base_path = (string) ( $b['path'] ?? '/' );
		$base_path = '' === $base_path ? '/' : $base_path;

		if ( str_starts_with( $location, '?' ) ) {
			return $scheme . '://' . $authority . $base_path . $location;
		}

		if ( str_starts_with( $location, '#' ) ) {
			return $scheme . '://' . $authority . $base_path . ( isset( $b['query'] ) ? '?' . $b['query'] : '' );
		}

		if ( str_starts_with( $location, '/' ) ) {
			$path = $location;
		} else {
			$path = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 ) . $location;
		}

		$tail = '';

		if ( 1 === preg_match( '/^([^?#]*)([?#].*)?$/s', $path, $m ) ) {
			$path = $m[1];
			$tail = $m[2] ?? '';
		}

		$out = array();

		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
			} elseif ( '.' !== $segment ) {
				$out[] = $segment;
			}
		}

		$last = basename( $path );
		$path = implode( '/', $out );

		if ( '.' === $last || '..' === $last ) {
			$path .= '/';
		}

		return $scheme . '://' . $authority . ( str_starts_with( $path, '/' ) ? '' : '/' ) . $path . $tail;
	}
}
