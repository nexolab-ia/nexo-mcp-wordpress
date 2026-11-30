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

	/** Segundos que puede durar toda la lectura (páginas, hojas y análisis), por debajo de un `max_execution_time` típico de 30 s. */
	public const TOTAL_BUDGET = 25.0;

	/** Segundos que se reservan para el análisis: las hojas no se piden si no queda más que esto. */
	public const ANALYSIS_RESERVE = 5.0;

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
	 * Reloj en segundos (inyectable en las pruebas).
	 *
	 * @var callable(): float
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param SafeFetcher|null         $fetcher  Lector seguro (por defecto el real).
	 * @param DesignAnalyzer|null      $analyzer Analizador (por defecto el real).
	 * @param (callable(): float)|null $clock    Reloj en segundos (por defecto `microtime( true )`).
	 */
	public function __construct( ?SafeFetcher $fetcher = null, ?DesignAnalyzer $analyzer = null, ?callable $clock = null ) {
		$this->fetcher  = $fetcher ?? new SafeFetcher();
		$this->analyzer = $analyzer ?? new DesignAnalyzer();
		$this->clock    = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Lee una URL.
	 *
	 * Plazo total de `TOTAL_BUDGET` s: la página puede usar todo menos `ANALYSIS_RESERVE`; cada hoja recibe lo que
	 * queda menos esa reserva y, si es menos de 1 s, se omite con una advertencia; el análisis recibe lo que reste.
	 *
	 * @param string $url URL pública de la página.
	 * @return array{design: array<string, mixed>, warnings: list<array{source: string, message: string}>, stats: array<string, int>}|WP_Error
	 */
	public function read( string $url ) {
		$deadline = ( $this->clock )() + self::TOTAL_BUDGET;

		$page = $this->fetcher->fetch( $url, SafeFetcher::MAX_HTML_BYTES, SafeFetcher::KIND_HTML, self::TOTAL_BUDGET - self::ANALYSIS_RESERVE );

		if ( $page instanceof WP_Error ) {
			return $page;
		}

		$sheets   = array();
		$warnings = array();
		$failed   = 0;

		foreach ( $this->analyzer->stylesheet_urls( $page['body'], $page['final_url'] ) as $sheet_url ) {
			$left = $deadline - ( $this->clock )() - self::ANALYSIS_RESERVE;

			if ( $left < 1.0 ) {
				++$failed;
				$warnings[] = array(
					'source'  => 'stylesheet',
					/* translators: %s: stylesheet host and path. */
					'message' => sprintf( __( 'Hoja de estilos omitida (%s): se agotó el tiempo total de lectura.', 'nexo-mcp' ), DesignAnalyzer::source_url( $sheet_url ) ),
				);
				continue;
			}

			$sheet = $this->fetcher->fetch( $sheet_url, SafeFetcher::MAX_CSS_BYTES, SafeFetcher::KIND_CSS, $left );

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

		$result = $this->analyzer->analyze( $page['body'], $page['final_url'], $sheets, max( 1.0, $deadline - ( $this->clock )() ) );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		$result['warnings']                    = array_merge( $warnings, $result['warnings'] );
		$result['stats']['stylesheets_read']   = count( $sheets );
		$result['stats']['stylesheets_failed'] = $failed;

		return $result;
	}
}
