<?php
/**
 * Lee una URL pública y la convierte en el diseño neutro.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * `analyze-site-design`: HTML y hojas de estilos con `SafeFetcher` (S2) y análisis con `DesignAnalyzer` (S4).
 *
 * El HTML que falla es un error (el de `SafeFetcher`, sin cambios). Cada hoja de estilos enlazada (hasta 5) que falla
 * se omite y queda en `warnings` con su host y ruta: el diseño se arma con lo que sí se pudo leer. No escribe nada.
 */
final class SiteDesignReader {

	/**
	 * Lector seguro.
	 *
	 * @var SafeFetcher
	 */
	private SafeFetcher $fetcher;

	/**
	 * Analizador.
	 *
	 * @var DesignAnalyzer
	 */
	private DesignAnalyzer $analyzer;

	/**
	 * Constructor.
	 *
	 * @param SafeFetcher|null    $fetcher  Lector seguro (por defecto el real).
	 * @param DesignAnalyzer|null $analyzer Analizador (por defecto el real).
	 */
	public function __construct( ?SafeFetcher $fetcher = null, ?DesignAnalyzer $analyzer = null ) {
		$this->fetcher  = $fetcher ?? new SafeFetcher();
		$this->analyzer = $analyzer ?? new DesignAnalyzer();
	}

	/**
	 * Lee una URL.
	 *
	 * @param string $url URL pública de la página.
	 * @return array{design: array<string, mixed>, warnings: list<array{source: string, message: string}>, stats: array<string, int>}|WP_Error
	 */
	public function read( string $url ) {
		$page = $this->fetcher->fetch( $url, SafeFetcher::MAX_HTML_BYTES, SafeFetcher::KIND_HTML );

		if ( $page instanceof WP_Error ) {
			return $page;
		}

		$sheets   = array();
		$warnings = array();
		$failed   = 0;

		foreach ( $this->analyzer->stylesheet_urls( $page['body'], $page['final_url'] ) as $sheet_url ) {
			$sheet = $this->fetcher->fetch( $sheet_url, SafeFetcher::MAX_CSS_BYTES, SafeFetcher::KIND_CSS );

			if ( $sheet instanceof WP_Error ) {
				++$failed;
				$warnings[] = array(
					'source'  => 'stylesheet',
					/* translators: 1: stylesheet host and path, 2: reason. */
					'message' => sprintf( __( 'Hoja de estilos omitida (%1$s): %2$s', 'nexo-mcp' ), DesignAnalyzer::source_url( $sheet_url ), $sheet->get_error_message() ),
				);
				continue;
			}

			$sheets[] = $sheet['body'];
		}

		$result = $this->analyzer->analyze( $page['body'], $page['final_url'], $sheets );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		$result['warnings']                    = array_merge( $warnings, $result['warnings'] );
		$result['stats']['stylesheets_read']   = count( $sheets );
		$result['stats']['stylesheets_failed'] = $failed;

		return $result;
	}
}
