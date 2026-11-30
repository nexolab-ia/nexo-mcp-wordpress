<?php
/**
 * Contrato de los traductores del diseño neutro a un constructor.
 *
 * @package NexoDev\NexoMCP
 */

declare(strict_types=1);

namespace NexoDev\NexoMCP\DesignClone;

use WP_Error;

/**
 * Un traductor por constructor (S6): Elementor 4, Divi 5 y Gutenberg.
 *
 * Contrato para T4 (`Divi5Mapper`) y T5 (`GutenbergMapper`): clases finales en este espacio de nombres, archivo
 * `src/DesignClone/<Nombre>.php`, con constructor SIN argumentos obligatorios (el registro las crea con `new`) y que
 * se registran solas: {@see MapperRegistry} ya las conoce por nombre de clase y no hay que tocarlo ni al registrador.
 *
 * - `slug()`: `elementor4`, `divi5` o `gutenberg` (el mismo nombre que usa el parámetro `builder`).
 * - `label()`: nombre legible («Divi 5»).
 * - `builder_slug()`: el identificador de `BuilderRegistry::active_slugs()` que debe estar activo (`elementor`, `divi5`,
 *   `gutenberg`); el registro lo comprueba antes de preguntar `available()`.
 * - `available()`: si, además de estar activo, el constructor sirve para escribir (p. ej. Elementor con elementos atómicos).
 * - `create_draft()`: recibe el diseño ya normalizado ({@see NeutralDesign::normalize()}) y un título no vacío. Crea
 *   SIEMPRE una página NUEVA en `draft` (nunca toca contenido existente) reutilizando el creador existente del
 *   constructor, de modo que valida, deja borrador y deshace si falla. Un nodo que el constructor rechaza se omite
 *   con una advertencia en vez de tumbar la página, cuando se puede. Ningún texto, imagen ni enlace del origen: el
 *   diseño neutro ya viene limpio. Devuelve `{post_id, edit_url, builder, warnings, stats}` o `WP_Error` sin escribir
 *   nada. `warnings` es una lista de `{source, message}`; `stats`, `{nodes: int, dropped: int}`.
 * - `global_styles_proposal()`: recibe `design.tokens` y devuelve `{builder, colors, fonts, apply, note}` (S5) con las
 *   llamadas listas para las herramientas existentes del constructor en `apply` (`[{tool, arguments}]`). NUNCA las ejecuta.
 */
interface DesignMapper {

	/**
	 * Identificador del traductor (el valor del parámetro `builder`).
	 */
	public function slug(): string;

	/**
	 * Nombre legible del constructor.
	 */
	public function label(): string;

	/**
	 * Identificador de `BuilderRegistry::active_slugs()` que debe estar activo.
	 */
	public function builder_slug(): string;

	/**
	 * Indica si el constructor, ya activo, puede recibir la página.
	 */
	public function available(): bool;

	/**
	 * Crea la página nueva en borrador.
	 *
	 * @param array<string, mixed> $design Diseño neutro normalizado.
	 * @param string               $title  Título de la página.
	 * @return array{post_id: int, edit_url: string, builder: string, warnings: list<array{source: string, message: string}>, stats: array{nodes: int, dropped: int}}|WP_Error
	 */
	public function create_draft( array $design, string $title );

	/**
	 * Propuesta de colores y fuentes globales (no se aplica).
	 *
	 * @param array<string, mixed> $tokens `design.tokens`.
	 * @return array{builder: string, colors: list<array<string, mixed>>, fonts: list<array<string, mixed>>, apply: list<array{tool: string, arguments: array<string, mixed>}>, note: string}
	 */
	public function global_styles_proposal( array $tokens ): array;
}
