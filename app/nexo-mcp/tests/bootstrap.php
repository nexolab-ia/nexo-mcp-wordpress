<?php
/**
 * Arranque de las pruebas: un WordPress mínimo en memoria.
 *
 * Las reglas de permisos de Nexo MCP son lógica pura sobre unas pocas
 * funciones de WordPress (capacidades, opciones, metadatos). Aquí se
 * sustituyen por dobles en memoria para probar esas reglas sin base de datos.
 * La prueba de punta a punta contra un WordPress real está en el README
 * (docker compose).
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'NEXO_MCP_VERSION', '1.0.0-test' );
define( 'NEXO_MCP_FILE', dirname( __DIR__ ) . '/nexo-mcp.php' );
define( 'NEXO_MCP_PATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

require dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Estado del WordPress simulado. Se reinicia en cada prueba.
 */
final class WP_Test_State {

	/** @var array<string, mixed> */
	public static array $options = array();

	/** @var array<string, bool> */
	public static array $caps = array();

	/** @var list<int> Posts on which `edit_post` is denied even when the capability is granted. */
	public static array $denied_edit_posts = array();

	/** @var array<int, WP_Post> */
	public static array $posts = array();

	/** @var array<int, array<string, mixed>> */
	public static array $meta = array();

	/** @var array<string, bool> Claves cuyo PRÓXIMO `add_post_meta()` falla (una sola vez cada una). */
	public static array $fail_add_meta = array();

	/** @var array<string, bool> Claves cuyo PRÓXIMO `delete_post_meta()` no borra nada y devuelve false (una sola vez cada una). */
	public static array $fail_delete_meta = array();

	/** @var array<int, array<string, list<string>>> Metas con varias filas (`add_post_meta()`): contenido => clave => valores. */
	public static array $multi_meta = array();

	/** @var array<string, array<string, mixed>> */
	public static array $abilities = array();

	/** @var array<string, list<string>> Taxonomías por tipo de contenido. */
	public static array $object_taxonomies = array();

	/** @var array<int, array<string, array<string, int>>> Términos por contenido y taxonomía: slug => ID. */
	public static array $terms = array();
	/** Taxonomía cuya lectura de términos falla con WP_Error (doble de una taxonomía sin registrar). */
	public static ?string $terms_error = null;

	/** @var array<int, array<string, mixed>> */
	public static array $audit = array();

	public static int $user_id = 1;

	/** Login del usuario actual (`wp_get_current_user()`). */
	public static string $user_login = 'admin';

	/** @var array<string, WP_Role_Double> Roles de WordPress simulados. */
	public static array $roles = array();

	/** @var list<array{setting: string, code: string, message: string, type: string}> Avisos de `add_settings_error()`. */
	public static array $settings_errors = array();

	/** @var array<string, int> Contador de `nexo_mcp_rate_limits` por bucket_key. */
	public static array $rate_hits = array();

	/** @var array<string, string> Vencimiento (`expires_at`) de cada bucket de `nexo_mcp_rate_limits`. */
	public static array $rate_expires = array();

	/** @var list<string> Tablas borradas con `DROP TABLE`. */
	public static array $dropped_tables = array();

	/** @var array<string, int> Eventos de WP-Cron programados: hook => marca de tiempo. */
	public static array $cron = array();

	/** @var array<string, list<callable>> Acciones registradas con add_action. */
	public static array $actions = array();

	/** Filtros agregados con add_filter: lista de [hook, callback, prioridad, argumentos]. */
	public static array $hooks = array();

	/** @var array<string, mixed> Valor fijo que devuelve `apply_filters()` para un gancho. */
	public static array $filters = array();

	/** @var array<string, mixed> Autocarga pedida en la última escritura de cada opción. */
	public static array $option_autoload = array();

	/** Nombre de una opción cuya escritura falla (`update_option()` devuelve false sin guardar). */
	public static string $fail_update_option = '';

	/** Si es true, get_post() sirve copias cacheadas (como la caché de objetos de WordPress). */
	public static bool $cache_posts = false;

	/** @var array<int, WP_Post> */
	public static array $post_cache = array();

	/** Si no está vacío, `wp_json_encode()` falla (devuelve false) cuando lo llama la función de ese nombre. */
	public static string $json_fail_in = '';

	/** Si es true, `wp_update_post()` devuelve un WP_Error (el guardado falla). */
	public static bool $fail_update_post = false;

	/** Hace que `wp_insert_post()` devuelva un error. */
	public static bool $fail_insert_post = false;

	/** Si no está vacío, `wp_insert_post()` falla sólo para los contenidos de ese tipo. */
	public static string $fail_insert_type = '';

	/** Hace que `wp_insert_post()` guarde un `post_content` distinto del pedido (un filtro que lo reescribe). */
	public static bool $mangle_insert = false;

	/** @var list<bool> Estado de los filtros kses en cada llamada a `wp_insert_post()`. */
	public static array $kses_during_insert = array();
	/** @var array<int, mixed> Valores que pasaron por wp_slash(). */
	public static array $slashed = array();

	/** Si es true, `wp_trash_post()` falla (devuelve false). */
	public static bool $fail_trash = false;

	/** Se llama una sola vez, en el primer `wp_cache_delete( id, 'post_meta' )` (justo tras obtener un bloqueo). */
	public static ?\Closure $on_forget = null;

	/** Si los filtros kses del contenido están activos (`kses_init_filters()` / `kses_remove_filters()`). */
	public static bool $kses_active = false;

	/** @var list<bool> Estado de los filtros kses en cada llamada a `wp_update_post()`. */
	public static array $kses_during_save = array();

	/** @var list<int> Contenidos cuya caché se limpió con `clean_post_cache()`. */
	public static array $cleaned = array();

	/** @var (callable(string, array<string, mixed>): mixed)|null Doble de la red: recibe URL y argumentos, devuelve la respuesta de `wp_safe_remote_get()`. */
	public static $http_handler = null;

	/** @var list<array{url: string, args: array<string, mixed>}> Peticiones HTTP salientes de `wp_safe_remote_get()`. */
	public static array $http_requests = array();

	/** @var list<string> Transportes HTTP que "existen" en el WordPress simulado. */
	public static array $http_transports = array( 'curl', 'streams' );

	/** Si es true, el transporte elegido ignora el filtro `http_api_transports` (un plugin que lo pisa) y usa streams. */
	public static bool $http_force_streams = false;

	public static function reset(): void {
		self::$http_transports   = array( 'curl', 'streams' );
		self::$http_force_streams = false;
		self::$http_handler     = null;
		self::$http_requests    = array();
		self::$cache_posts      = false;
		self::$json_fail_in     = '';
		self::$fail_update_post = false;
		self::$on_forget        = null;
		self::$kses_active      = false;
		self::$kses_during_save = array();
		self::$fail_insert_post = false;
		self::$mangle_insert    = false;
		self::$kses_during_insert = array();
		self::$slashed            = array();
		self::$cleaned          = array();
		self::$fail_trash       = false;
		self::$post_cache  = array();
		self::$options   = array();
		self::$caps      = array();
		self::$denied_edit_posts = array();
		self::$posts     = array();
		self::$meta      = array();
		self::$multi_meta = array();
		self::$fail_add_meta = array();
		self::$fail_delete_meta = array();
		self::$fail_insert_type = '';
		self::$abilities = array();
		self::$object_taxonomies = array();
		self::$terms     = array();
		self::$terms_error = null;
		self::$audit     = array();
		self::$rate_hits = array();
		self::$rate_expires   = array();
		self::$dropped_tables = array();
		self::$cron           = array();
		self::$actions        = array();
		self::$hooks     = array();
		self::$filters   = array();
		self::$user_id   = 1;
		self::$roles           = array();
		self::$settings_errors = array();
		self::$option_autoload = array();
		self::$fail_update_option = '';
	}
}

class WP_Error {
	/** @var array<string, array<int, string>> */
	public array $errors = array();
	/** @var array<string, mixed> */
	public array $error_data = array();

	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' === $code ) {
			return;
		}
		$this->errors[ $code ][] = (string) $message;
		if ( '' !== $data ) {
			$this->error_data[ $code ] = $data;
		}
	}

	public function get_error_code() {
		$codes = array_keys( $this->errors );
		return $codes[0] ?? '';
	}

	public function get_error_message( $code = '' ) {
		$code = '' === $code ? $this->get_error_code() : $code;
		return $this->errors[ $code ][0] ?? '';
	}

	public function get_error_data( $code = '' ) {
		$code = '' === $code ? $this->get_error_code() : $code;
		return $this->error_data[ $code ] ?? null;
	}

	public function has_errors(): bool {
		return array() !== $this->errors;
	}
}

class WP_REST_Request {
	private string $route;

	public function __construct( string $method = 'POST', string $route = '' ) {
		$this->route = $route;
	}

	public function get_route(): string {
		return $this->route;
	}
}

class WP_REST_Response {
	/** @var mixed */
	private $data;
	private int $status;
	/** @var array<string, string> */
	private array $headers = array();

	public function __construct( $data = null, int $status = 200, array $headers = array() ) {
		$this->data    = $data;
		$this->status  = $status;
		$this->headers = $headers;
	}

	public function get_data() { return $this->data; }
	public function set_data( $data ): void { $this->data = $data; }
	public function get_status(): int { return $this->status; }
	public function set_status( $status ): void { $this->status = (int) $status; }
	public function get_headers(): array { return $this->headers; }
	public function header( $key, $value, $replace = true ): void { $this->headers[ $key ] = $value; }
}

class WP_Post {
	public int $ID = 0;
	public string $post_type = 'post';
	public string $post_status = 'draft';
	public string $post_title = '';
	public string $post_content = '';
	public string $post_excerpt = '';
	public string $post_name = '';
	public string $post_modified_gmt = '2026-01-01 00:00:00';
	public int $post_author = 0;
	public int $menu_order = 0;
	public int $post_parent = 0;

	public function __construct( array $data = array() ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}

/**
 * Doble de $wpdb: guarda las filas de auditoría.
 */
class WPDB_Test_Double {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';

	public function insert( string $table, array $row, $format = null ) {
		WP_Test_State::$audit[] = $row;
		return 1;
	}

	/**
	 * Sustituye %s y %d como el real (cadenas entre comillas y escapadas).
	 */
	public function prepare( string $sql, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return (string) preg_replace_callback(
			'/%([sdi])/',
			static function ( array $m ) use ( &$args ) {
				$value = array_shift( $args );
				if ( 'i' === $m[1] ) {
					return '`' . (string) $value . '`';
				}
				return 's' === $m[1] ? "'" . addslashes( (string) $value ) . "'" : (string) (int) $value;
			},
			$sql
		);
	}

	public function get_results( $sql, $output = null ): array {
		return array();
	}

	/**
	 * Cadenas entre comillas de una sentencia, ya sin escapes.
	 *
	 * @return list<string>
	 */
	private function strings( string $sql ): array {
		preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m );
		return array_map( 'stripslashes', $m[1] );
	}

	/**
	 * Lectura directa de una opción (sin caché), como la haría la base.
	 */
	public function get_var( $sql ) {
		if ( str_contains( (string) $sql, 'SELECT hits FROM' ) ) {
			return WP_Test_State::$rate_hits[ $this->strings( (string) $sql )[0] ?? '' ] ?? null;
		}
		if ( ! str_contains( (string) $sql, 'SELECT option_value' ) ) {
			return null;
		}
		$name = $this->strings( (string) $sql )[0] ?? '';
		return array_key_exists( $name, WP_Test_State::$options ) ? WP_Test_State::$options[ $name ] : null;
	}

	/**
	 * Sólo entiende las sentencias de opciones que usa el bloqueo; devuelve filas afectadas.
	 */
	public function query( $sql ) {
		$sql = (string) $sql;
		$q   = $this->strings( $sql );

		// Limpieza por lotes: DELETE … WHERE col < fecha LIMIT n sobre las tablas propias.
		if ( 1 === preg_match( '/^DELETE FROM `?(\w+)`? WHERE (\w+) < \'([^\']*)\' LIMIT (\d+)$/', $sql, $d ) ) {
			$limit   = (int) $d[4];
			$deleted = 0;
			if ( str_ends_with( $d[1], 'nexo_mcp_audit_log' ) && 'occurred_at' === $d[2] ) {
				foreach ( WP_Test_State::$audit as $i => $row ) {
					if ( $deleted < $limit && (string) ( $row['occurred_at'] ?? '' ) < $d[3] ) {
						unset( WP_Test_State::$audit[ $i ] );
						++$deleted;
					}
				}
				WP_Test_State::$audit = array_values( WP_Test_State::$audit );
			} elseif ( str_ends_with( $d[1], 'nexo_mcp_rate_limits' ) && 'expires_at' === $d[2] ) {
				foreach ( WP_Test_State::$rate_expires as $bucket => $expires ) {
					if ( $deleted < $limit && $expires < $d[3] ) {
						unset( WP_Test_State::$rate_expires[ $bucket ], WP_Test_State::$rate_hits[ $bucket ] );
						++$deleted;
					}
				}
			}
			return $deleted;
		}

		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `?(\w+)`?$/', $sql, $d ) ) {
			WP_Test_State::$dropped_tables[] = $d[1];
			return 0;
		}

		// INSERT … ON DUPLICATE KEY UPDATE de `RateLimiter`: suma una unidad al bucket.
		if ( str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'nexo_mcp_rate_limits' ) ) {
			WP_Test_State::$rate_hits[ $q[0] ] = ( WP_Test_State::$rate_hits[ $q[0] ] ?? 0 ) + 1;
			return 1;
		}

		if ( str_starts_with( $sql, 'INSERT IGNORE INTO' ) && str_contains( $sql, 'options' ) ) {
			if ( array_key_exists( $q[0], WP_Test_State::$options ) ) {
				return 0;
			}
			WP_Test_State::$options[ $q[0] ] = $q[1];
			return 1;
		}

		if ( str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, 'options' ) ) {
			// UPDATE options SET option_value = new WHERE option_name = name AND option_value = old.
			if ( ( WP_Test_State::$options[ $q[1] ] ?? null ) !== $q[2] ) {
				return 0;
			}
			WP_Test_State::$options[ $q[1] ] = $q[0];
			return 1;
		}

		if ( str_starts_with( $sql, 'DELETE FROM' ) && str_contains( $sql, 'options' ) ) {
			if ( ( WP_Test_State::$options[ $q[0] ] ?? null ) !== $q[1] ) {
				return 0;
			}
			unset( WP_Test_State::$options[ $q[0] ] );
			return 1;
		}

		return 0;
	}

	public function update( ...$args ) {
		return 0;
	}
}

$GLOBALS['wpdb'] = new WPDB_Test_Double();

// ----------------------------------------------------------- Traducción/escape
function __( $text, $domain = null ) { return $text; }
function _e( $text, $domain = null ): void { echo $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function _n( $single, $plural, $number, $domain = null ) { return 1 === (int) $number ? $single : $plural; }
function esc_html( $text ) { return (string) $text; }
function esc_attr( $text ) { return (string) $text; }
function esc_url( $text ) { return (string) $text; }
function esc_url_raw( $text ) { return (string) $text; }
function sanitize_text_field( $text ) { return trim( (string) $text ); }
function sanitize_textarea_field( $text ) { return trim( (string) $text ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_title( $title ) { return sanitize_key( str_replace( ' ', '-', (string) $title ) ); }
function sanitize_email( $email ) { return (string) $email; }
function wp_kses_post( $text ) { return preg_replace( '#<script[^>]*>.*?</script>#is', '', (string) $text ); }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return $value; }
function wp_slash( $value ) { WP_Test_State::$slashed[] = $value; return $value; }
function wp_json_encode( $data, $flags = 0 ) {
	if ( '' !== WP_Test_State::$json_fail_in ) {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 5 ) as $frame ) { // phpcs:ignore
			if ( WP_Test_State::$json_fail_in === ( $frame['function'] ?? '' ) ) {
				return false;
			}
		}
	}
	return json_encode( $data, $flags );
}
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }

// ------------------------------------------------------------ Bloques del núcleo
// Réplicas mínimas de parse_blocks()/serialize_block() de WordPress (el núcleo no se
// carga en las pruebas). Sólo se definen si faltan, para no pisar el real.
if ( ! function_exists( 'has_blocks' ) ) {
	function has_blocks( $content = null ): bool {
		return false !== strpos( (string) $content, '<!-- wp:' );
	}
}

if ( ! function_exists( 'parse_blocks' ) ) {
	function parse_blocks( $content ): array {
		$content = (string) $content;
		$regex   = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';
		$found   = preg_match_all( $regex, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$out     = array();
		$stack   = array();
		$offset  = 0;

		$add_text = static function ( string $text ) use ( &$out, &$stack ): void {
			if ( '' === $text ) {
				return;
			}
			if ( array() === $stack ) {
				$out[] = array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => $text, 'innerContent' => array( $text ) );
				return;
			}
			$top                   = count( $stack ) - 1;
			$stack[ $top ]['innerHTML']    .= $text;
			$stack[ $top ]['innerContent'][] = $text;
		};
		$attach   = static function ( array $block ) use ( &$out, &$stack ): void {
			if ( array() === $stack ) {
				$out[] = $block;
				return;
			}
			$top                                = count( $stack ) - 1;
			$stack[ $top ]['innerBlocks'][]     = $block;
			$stack[ $top ]['innerContent'][]    = null;
		};

		foreach ( $found ? $matches : array() as $m ) {
			$start = $m[0][1];
			$add_text( substr( $content, $offset, $start - $offset ) );
			$offset = $start + strlen( $m[0][0] );
			$ns     = '' === $m['namespace'][0] ? 'core/' : $m['namespace'][0];
			$name   = $ns . $m['name'][0];
			$attrs  = '' === ( $m['attrs'][0] ?? '' ) ? array() : json_decode( $m['attrs'][0], true );
			$block  = array( 'blockName' => $name, 'attrs' => is_array( $attrs ) ? $attrs : array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() );

			if ( '' !== ( $m['closer'][0] ?? '' ) ) {
				if ( array() !== $stack ) {
					$done = array_pop( $stack );
					$attach( $done );
				}
			} elseif ( '' !== ( $m['void'][0] ?? '' ) ) {
				$attach( $block );
			} else {
				$stack[] = $block;
			}
		}

		$add_text( substr( $content, $offset ) );

		while ( array() !== $stack ) {
			$attach( array_pop( $stack ) );
		}

		return $out;
	}
}

if ( ! function_exists( 'serialize_block' ) ) {
	function serialize_block( array $block ): string {
		$html  = '';
		$index = 0;
		foreach ( $block['innerContent'] as $chunk ) {
			$html .= is_string( $chunk ) ? $chunk : serialize_block( $block['innerBlocks'][ $index++ ] );
		}
		if ( null === $block['blockName'] ) {
			return $html;
		}
		$name = 0 === strpos( $block['blockName'], 'core/' ) ? substr( $block['blockName'], 5 ) : $block['blockName'];
		$attr = '';
		if ( ! empty( $block['attrs'] ) ) {
			$json = json_encode( $block['attrs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$json = str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), (string) $json );
			$attr = $json . ' ';
		}
		return '' === $html ? "<!-- wp:{$name} {$attr}/-->" : "<!-- wp:{$name} {$attr}-->{$html}<!-- /wp:{$name} -->";
	}
}

if ( ! function_exists( 'serialize_blocks' ) ) {
	function serialize_blocks( array $blocks ): string {
		return implode( '', array_map( 'serialize_block', $blocks ) );
	}
}
function rest_sanitize_boolean( $value ) {
	if ( is_string( $value ) ) {
		$value = strtolower( $value );
		if ( in_array( $value, array( 'false', '0', '' ), true ) ) {
			return false;
		}
	}
	return (bool) $value;
}
// HTTP saliente: sin red; la prueba fija `WP_Test_State::$http_handler` (equivale a `pre_http_request`).
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		WP_Test_State::$http_requests[] = array( 'url' => (string) $url, 'args' => (array) $args );

		// Elección de transporte como `WP_Http::_get_first_available_transport()`: filtro `http_api_transports`
		// y, si el elegido es curl, la acción `http_api_curl` con el manejador antes de ejecutar.
		$transports = array( 'curl', 'streams' );
		foreach ( WP_Test_State::$hooks as $registered ) {
			if ( 'http_api_transports' === $registered[0] ) {
				$transports = (array) call_user_func( $registered[1], $transports, $args, (string) $url );
			}
		}
		$transports = array_values( array_intersect( $transports, WP_Test_State::$http_transports ) );
		$chosen     = WP_Test_State::$http_force_streams ? 'streams' : ( $transports[0] ?? null );
		if ( null === $chosen ) {
			return new WP_Error( 'http_failure', 'No hay transporte HTTP disponible.' );
		}
		if ( 'curl' === $chosen ) {
			$handle = new stdClass();
			foreach ( WP_Test_State::$actions['http_api_curl'] ?? array() as $callback ) {
				call_user_func( $callback, $handle, (array) $args, (string) $url );
			}
		}
		if ( null === WP_Test_State::$http_handler ) {
			return new WP_Error( 'http_request_failed', 'Sin red en las pruebas.' );
		}
		return call_user_func( WP_Test_State::$http_handler, (string) $url, (array) $args );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : ''; }
	function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : ''; }
	function wp_remote_retrieve_header( $response, $header ) {
		foreach ( is_array( $response ) ? ( $response['headers'] ?? array() ) : array() as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, (string) $header ) ) {
				return $value;
			}
		}
		return '';
	}
}
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function apply_filters( $hook, $value, ...$args ) { return array_key_exists( $hook, WP_Test_State::$filters ) ? WP_Test_State::$filters[ $hook ] : $value; }
function do_action( $hook, ...$args ): void {}
function add_action( $hook = '', $callback = null, ...$rest ): bool {
	// Como WordPress: el mismo callback en el mismo hook no se registra dos veces.
	if ( ! in_array( $callback, WP_Test_State::$actions[ (string) $hook ] ?? array(), true ) ) {
		WP_Test_State::$actions[ (string) $hook ][] = $callback;
	}
	return true;
}
function wp_next_scheduled( $hook, $args = array() ) {
	return WP_Test_State::$cron[ $hook ] ?? false;
}
function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ): bool {
	WP_Test_State::$cron[ $hook ] = (int) $timestamp;
	return true;
}
function wp_unschedule_event( $timestamp, $hook, $args = array() ): bool {
	unset( WP_Test_State::$cron[ $hook ] );
	return true;
}
function remove_action( $hook, $callback, $priority = 10 ): bool {
	$list = WP_Test_State::$actions[ (string) $hook ] ?? array();
	$key  = array_search( $callback, $list, true );
	if ( false === $key ) {
		return false;
	}
	unset( WP_Test_State::$actions[ (string) $hook ][ $key ] );
	WP_Test_State::$actions[ (string) $hook ] = array_values( WP_Test_State::$actions[ (string) $hook ] );
	return true;
}
function remove_filter( $hook, $callback, $priority = 10 ): bool {
	foreach ( WP_Test_State::$hooks as $i => $registered ) {
		if ( $registered[0] === $hook && $registered[1] === $callback ) {
			unset( WP_Test_State::$hooks[ $i ] );
			WP_Test_State::$hooks = array_values( WP_Test_State::$hooks );
			return true;
		}
	}
	return false;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	WP_Test_State::$hooks[] = array( $hook, $callback, $priority, $accepted_args );
	return true;
}
function did_action( $hook ): int { return 0; }
function current_time( $type, $gmt = false ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_salt( $scheme = 'auth' ) { return 'test-salt'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function site_url( $path = '' ) { return home_url( $path ); }
function rest_url( $path = '' ) { return home_url( '/wp-json/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return home_url( '/wp-admin/' . ltrim( (string) $path, '/' ) ); }
function wp_get_environment_type() { return 'production'; }
function is_ssl(): bool { return true; }
function wp_is_using_https(): bool { return true; }
function is_multisite(): bool { return false; }

// ----------------------------------------------------------------- Usuarios
function get_current_user_id(): int { return WP_Test_State::$user_id; }
function is_user_logged_in(): bool { return WP_Test_State::$user_id > 0; }
function current_user_can( $capability, ...$args ): bool {
	if ( 'edit_post' === $capability && isset( $args[0] ) && in_array( (int) $args[0], WP_Test_State::$denied_edit_posts, true ) ) {
		return false;
	}

	return ! empty( WP_Test_State::$caps[ $capability ] );
}
function user_can( $user, $capability, ...$args ): bool {
	return current_user_can( $capability, ...$args );
}

// ----------------------------------------------------------------- Opciones
function get_option( $name, $default = false ) {
	return array_key_exists( $name, WP_Test_State::$options ) ? WP_Test_State::$options[ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ): bool {
	if ( '' !== WP_Test_State::$fail_update_option && WP_Test_State::$fail_update_option === $name ) {
		return false;
	}
	WP_Test_State::$options[ $name ]         = $value;
	WP_Test_State::$option_autoload[ $name ] = $autoload;
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = null ): bool {
	if ( ! array_key_exists( $name, WP_Test_State::$options ) ) {
		WP_Test_State::$options[ $name ] = $value;
	}
	return true;
}
function delete_option( $name ): bool {
	unset( WP_Test_State::$options[ $name ], WP_Test_State::$option_autoload[ $name ] );
	return true;
}
function get_transient( $name ) { return get_option( '_transient_' . $name ); }
function set_transient( $name, $value, $ttl = 0 ): bool { return update_option( '_transient_' . $name, $value ); }
function delete_transient( $name ): bool { return delete_option( '_transient_' . $name ); }

// ------------------------------------------------------- Contenido y metadatos
function get_post( $post = null ) {
	if ( $post instanceof WP_Post ) {
		return $post;
	}
	$id = (int) $post;
	if ( WP_Test_State::$cache_posts && isset( WP_Test_State::$posts[ $id ] ) ) {
		// Como `WP_Post::get_instance()`: la primera lectura cachea y las siguientes
		// devuelven lo cacheado hasta que alguien limpia la caché del contenido.
		WP_Test_State::$post_cache[ $id ] ??= clone WP_Test_State::$posts[ $id ];
		return WP_Test_State::$post_cache[ $id ];
	}
	return WP_Test_State::$posts[ $id ] ?? null;
}
function maybe_serialize( $data ) {
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
}
function maybe_unserialize( $data ) {
	if ( is_string( $data ) && preg_match( '/^(a|O|s|i|d|b):/', $data ) ) {
		$value = @unserialize( trim( $data ) );
		return false === $value && 'b:0;' !== $data ? $data : $value;
	}
	return $data;
}
function get_post_meta( $post_id, $key = '', $single = false ) {
	// Sin clave, WordPress entrega todas: clave => lista de valores crudos (serializados).
	if ( '' === $key ) {
		$all = array();
		foreach ( WP_Test_State::$meta[ (int) $post_id ] ?? array() as $name => $stored ) {
			$all[ $name ] = array( maybe_serialize( $stored ) );
		}
		foreach ( WP_Test_State::$multi_meta[ (int) $post_id ] ?? array() as $name => $rows ) {
			$all[ $name ] = $rows;
		}
		return $all;
	}
	if ( isset( WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] ) ) {
		$rows = WP_Test_State::$multi_meta[ (int) $post_id ][ $key ];
		return $single ? ( $rows[0] ?? '' ) : $rows;
	}
	$value = WP_Test_State::$meta[ (int) $post_id ][ $key ] ?? '';
	return $single ? $value : array( $value );
}
function add_post_meta( $post_id, $key, $value, $unique = false ) {
	if ( isset( WP_Test_State::$fail_add_meta[ $key ] ) ) {
		unset( WP_Test_State::$fail_add_meta[ $key ] );
		return false;
	}
	$rows = WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] ?? array();
	if ( $unique && array() !== $rows ) {
		return false;
	}
	WP_Test_State::$multi_meta[ (int) $post_id ][ $key ][] = (string) $value;
	return count( $rows ) + 1;
}
function get_post_status( $post = null ) {
	$post = get_post( $post );
	return $post instanceof WP_Post ? $post->post_status : false;
}
function get_preview_post_link( $post = null ) {
	$post = get_post( $post );
	return $post instanceof WP_Post ? home_url( '/?p=' . $post->ID . '&preview=true' ) : null;
}
function get_object_taxonomies( $object_type, $output = 'names' ) {
	return WP_Test_State::$object_taxonomies[ (string) $object_type ] ?? array();
}
function wp_get_object_terms( $object_ids, $taxonomies, $args = array() ) {
	if ( WP_Test_State::$terms_error === (string) $taxonomies ) {
		return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
	}
	$terms  = WP_Test_State::$terms[ (int) $object_ids ][ (string) $taxonomies ] ?? array();
	$fields = $args['fields'] ?? 'all';
	if ( 'slugs' === $fields || 'names' === $fields ) {
		return array_map( 'strval', array_keys( $terms ) );
	}
	if ( 'ids' === $fields ) {
		return array_values( $terms );
	}
	$objects = array();
	foreach ( $terms as $slug => $term_id ) {
		$objects[] = (object) array( 'term_id' => $term_id, 'slug' => (string) $slug, 'taxonomy' => (string) $taxonomies );
	}
	return $objects;
}
function update_post_meta( $post_id, $key, $value, $prev = '' ) {
	$old = WP_Test_State::$meta[ (int) $post_id ][ $key ] ?? null;
	if ( $old === $value ) {
		return false;
	}
	WP_Test_State::$meta[ (int) $post_id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $post_id, $key, $value = '' ): bool {
	if ( isset( WP_Test_State::$fail_delete_meta[ $key ] ) ) {
		unset( WP_Test_State::$fail_delete_meta[ $key ] );
		return false;
	}
	if ( '' === $value ) {
		unset( WP_Test_State::$meta[ (int) $post_id ][ $key ], WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] );
		return true;
	}
	// Con valor, sólo se quitan las filas que lo tienen.
	$rows = WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] ?? null;
	if ( null !== $rows ) {
		$rows = array_values( array_filter( $rows, static fn( $row ): bool => (string) $row !== (string) $value ) );
		if ( array() === $rows ) {
			unset( WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] );
		} else {
			WP_Test_State::$multi_meta[ (int) $post_id ][ $key ] = $rows;
		}
		return true;
	}
	unset( WP_Test_State::$meta[ (int) $post_id ][ $key ] );
	return true;
}
function wp_cache_delete( $key, $group = '' ): bool {
	if ( 'post_meta' === $group && null !== WP_Test_State::$on_forget ) {
		$hook                      = WP_Test_State::$on_forget;
		WP_Test_State::$on_forget = null;
		$hook();
	}
	if ( 'posts' === $group ) {
		unset( WP_Test_State::$post_cache[ (int) $key ] );
	}
	return true;
}
function wp_update_post( $data, $wp_error = false ) {
	$id = (int) ( $data['ID'] ?? 0 );
	WP_Test_State::$kses_during_save[] = WP_Test_State::$kses_active;
	if ( WP_Test_State::$fail_update_post ) {
		return new WP_Error( 'db_update_error', 'No se pudo actualizar.' );
	}
	if ( ! isset( WP_Test_State::$posts[ $id ] ) ) {
		return new WP_Error( 'invalid_post', 'No existe.' );
	}
	// Como el real: parte de `get_post()` (posible copia cacheada) y escribe todos los campos.
	if ( WP_Test_State::$cache_posts ) {
		foreach ( get_object_vars( get_post( $id ) ) as $key => $value ) {
			WP_Test_State::$posts[ $id ]->$key = $value;
		}
		unset( WP_Test_State::$post_cache[ $id ] );
	}
	foreach ( $data as $key => $value ) {
		if ( 'ID' !== $key ) {
			WP_Test_State::$posts[ $id ]->$key = $value;
		}
	}
	return $id;
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $callback = false ) {
		if ( 'content_save_pre' === $hook && 'wp_filter_post_kses' === $callback && WP_Test_State::$kses_active ) {
			return 10;
		}
		// Los filtros que la prueba registró con `add_filter()`.
		foreach ( WP_Test_State::$hooks as $registered ) {
			if ( $registered[0] === $hook && $registered[1] === $callback ) {
				return $registered[2];
			}
		}
		return false;
	}
}
if ( ! function_exists( 'kses_remove_filters' ) ) {
	function kses_remove_filters(): void { WP_Test_State::$kses_active = false; }
}
if ( ! function_exists( 'kses_init_filters' ) ) {
	function kses_init_filters(): void { WP_Test_State::$kses_active = true; }
}
if ( ! function_exists( 'clean_post_cache' ) ) {
	function clean_post_cache( $post_id ): void { WP_Test_State::$cleaned[] = (int) $post_id; }
}

function wp_insert_post( $data, $wp_error = false ) {
	WP_Test_State::$kses_during_insert[] = WP_Test_State::$kses_active;
	if ( WP_Test_State::$fail_insert_post || ( '' !== WP_Test_State::$fail_insert_type && ( $data['post_type'] ?? '' ) === WP_Test_State::$fail_insert_type ) ) {
		return new WP_Error( 'db_insert_error', 'No se pudo insertar.' );
	}
	if ( WP_Test_State::$mangle_insert && isset( $data['post_content'] ) ) {
		$data['post_content'] = str_replace( '<!-- ', '<!--', (string) $data['post_content'] );
	}
	$id = max( array_merge( array( 0 ), array_keys( WP_Test_State::$posts ) ) ) + 1;
	WP_Test_State::$posts[ $id ] = new WP_Post( array_merge( array( 'post_type' => 'post', 'post_status' => 'draft' ), $data, array( 'ID' => $id ) ) );
	return $id;
}
function wp_trash_post( $post_id ) {
	if ( WP_Test_State::$fail_trash ) {
		return false;
	}
	if ( ! isset( WP_Test_State::$posts[ (int) $post_id ] ) ) {
		return false;
	}
	// Como WordPress: un filtro `pre_trash_post` que devuelve algo distinto de null corta el borrado con ese valor.
	foreach ( WP_Test_State::$hooks as $registered ) {
		if ( 'pre_trash_post' === $registered[0] ) {
			$check = call_user_func( $registered[1], null, WP_Test_State::$posts[ (int) $post_id ] );
			if ( null !== $check ) {
				return $check;
			}
		}
	}
	WP_Test_State::$posts[ (int) $post_id ]->post_status = 'trash';
	return WP_Test_State::$posts[ (int) $post_id ];
}
function wp_delete_post( $post_id, $force = false ) {
	$post = WP_Test_State::$posts[ (int) $post_id ] ?? false;
	unset( WP_Test_State::$posts[ (int) $post_id ], WP_Test_State::$meta[ (int) $post_id ], WP_Test_State::$multi_meta[ (int) $post_id ], WP_Test_State::$terms[ (int) $post_id ] );
	return $post;
}

// ---------------------------------------------------------------- Abilities
function wp_register_ability( string $name, array $args ) {
	WP_Test_State::$abilities[ $name ] = $args;
	return true;
}
function wp_register_ability_category( string $slug, array $args ) {
	return true;
}

// El arranque de las pruebas no trae `wp_kses`: réplica mínima (etiquetas y atributos de la
// lista, sin el contenido de script/style) sólo si el núcleo no está cargado.
if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * @param string                              $content           HTML.
	 * @param array<string, array<string, mixed>> $allowed_html      Etiquetas y atributos admitidos.
	 * @param array<int, string>                  $allowed_protocols Esquemas admitidos.
	 */
	function wp_kses( $content, $allowed_html, $allowed_protocols = array() ): string {
		$content = (string) preg_replace( '#<(script|style|iframe)\b[^>]*>.*?</\1>#is', '', $content );

		return (string) preg_replace_callback(
			'#<(/?)([a-z0-9]+)([^>]*)>#i',
			static function ( array $m ) use ( $allowed_html, $allowed_protocols ): string {
				$tag = strtolower( $m[2] );

				if ( ! isset( $allowed_html[ $tag ] ) ) {
					return '';
				}

				if ( '/' === $m[1] ) {
					return '</' . $tag . '>';
				}

				$out = '';

				preg_match_all( '#([a-z-]+)\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $m[3], $attrs, PREG_SET_ORDER );

				foreach ( $attrs as $attr ) {
					$name  = strtolower( $attr[1] );
					$value = '' !== ( $attr[3] ?? '' ) ? $attr[3] : ( $attr[4] ?? '' );

					if ( ! isset( $allowed_html[ $tag ][ $name ] ) ) {
						continue;
					}

					if ( 'href' === $name && 1 === preg_match( '#^([a-z][a-z0-9+.-]*):#i', $value, $scheme ) && ! in_array( strtolower( $scheme[1] ), $allowed_protocols, true ) ) {
						continue;
					}

					$out .= ' ' . $name . '="' . $value . '"';
				}

				return '<' . $tag . $out . '>';
			},
			$content
		);
	}
}


// ----------------------------------------------------------------------- Roles
/**
 * Rol de WordPress en memoria: sólo guarda sus capacidades.
 */
final class WP_Role_Double {

	/** @var array<string, bool> */
	public array $capabilities = array();

	public string $name = '';

	/**
	 * @param array<string, bool> $capabilities Capacidades.
	 */
	public function __construct( string $name, array $capabilities = array() ) {
		$this->name         = $name;
		$this->capabilities = $capabilities;
	}

	public function add_cap( string $capability, bool $grant = true ): void {
		$this->capabilities[ $capability ] = $grant;
	}

	public function has_cap( string $capability ): bool {
		return ! empty( $this->capabilities[ $capability ] );
	}
}

function get_role( $role ) { return WP_Test_State::$roles[ $role ] ?? null; }
function add_role( $role, $display_name, $capabilities = array() ) {
	WP_Test_State::$roles[ $role ] = new WP_Role_Double( (string) $display_name, $capabilities );

	return WP_Test_State::$roles[ $role ];
}

// ------------------------------------------------------- Ajustes y panel (vistas)
function add_settings_error( $setting, $code, $message, $type = 'error' ): void {
	WP_Test_State::$settings_errors[] = array( 'setting' => (string) $setting, 'code' => (string) $code, 'message' => (string) $message, 'type' => (string) $type );
}
function esc_html_e( $text, $domain = null ): void { echo esc_html( $text ); }
function esc_attr_e( $text, $domain = null ): void { echo esc_attr( $text ); }
function esc_textarea( $text ) { return (string) $text; }
function checked( $checked, $current = true, $display = true ) {
	$out = (string) $checked === (string) $current ? " checked='checked'" : '';
	if ( $display ) {
		echo $out;
	}
	return $out;
}
function disabled( $disabled, $current = true, $display = true ) {
	$out = (string) $disabled === (string) $current ? " disabled='disabled'" : '';
	if ( $display ) {
		echo $out;
	}
	return $out;
}
function add_query_arg( ...$args ) { return (string) ( is_array( $args[0] ) ? ( $args[1] ?? '' ) : ( $args[2] ?? '' ) ); }
function get_bloginfo( $show = '' ) { return 'Sitio de prueba'; }
function get_userdata( $user_id ) { return false; }
function plugins_url( $path = '', $plugin = '' ) { return 'https://example.test/wp-content/plugins/nexo-mcp/' . ltrim( (string) $path, '/' ); }
function sanitize_html_class( $class ) { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class ); }
function settings_errors( ...$args ): void {}
function settings_fields( $group ): void {}
function submit_button( ...$args ): void {}
/**
 * Campo de nonce reconocible: sólo se devuelve con `$display = false` (como WordPress);
 * al imprimirlo, sigue sin escribir nada (los renders del panel no lo necesitan).
 */
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
	if ( $display ) {
		return;
	}

	return sprintf( '<input type="hidden" id="%1$s" name="%1$s" value="nonce-for-%2$s" />', $name, $action );
}
function wp_get_current_user(): object { return (object) array( 'user_login' => WP_Test_State::$user_login ); }
function status_header( $code ): void {}
function get_locale(): string { return 'es_ES'; }
