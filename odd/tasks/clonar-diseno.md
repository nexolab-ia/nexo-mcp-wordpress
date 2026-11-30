# Clonar el diseño de una web y adaptarlo al constructor activo

Dos herramientas MCP: una analiza una URL pública y la convierte en un diseño neutro (sin constructor); otra arma con
ese diseño una página nueva en borrador con el constructor activo del sitio y propone sus colores y fuentes globales.
Rama `feat/clonar-diseno` desde `origin/main` (42d720f, v1.15.1). Mapa de partida: exploración del 2026-11-30 (L2).

## Specs

- S1. Pedido del usuario: «Necesito unsa opcion que permita realizar un clonaje de web del diseño como tal pero que se
  adapte al contructor que se esta utilizando».
- S2. Origen. Decisión: «URL de una web pública (Recomendada)»: «El plugin lee el HTML y el CSS de la URL, con
  protección SSRF, y lo convierte en el diseño neutro». La lectura sólo acepta `http`/`https`, rechaza destinos que
  resuelvan a IP privada, reservada o de loopback (también tras cada redirección, con tope de redirecciones), y tiene
  tope de tiempo y de tamaño (HTML y cada hoja de estilos enlazada). Un rechazo devuelve un error claro y no escribe nada.
- S3. Alcance. Decisión: «Una página por vez (Recomendada)»: «Cada llamada clona una URL en una página nueva en borrador.
  Es lo más acotado y revisable». Nunca modifica páginas existentes; la página nueva queda en `draft`.
- S4. Contenido. Decisión: «Solo diseño, contenido de ejemplo (Recomendada)»: «Respeta la estructura y los estilos,
  pero pone textos de relleno e imágenes de ejemplo. Sin problemas de derechos». Ningún texto, imagen, logo ni enlace de
  la web de origen llega a la página creada ni al diseño neutro (los textos se reemplazan por relleno de longitud
  parecida; las imágenes por un marcador sin URL de origen).
- S5. Estilos globales. Decisión: «Proponerlos, aplicar con confirmación (Recomendada)»: «La página usa estilos locales y
  el clonado devuelve una propuesta de colores y fuentes globales que se aplica con las herramientas de diseño global
  existentes». El clonado no toca ningún ajuste global; devuelve la propuesta con las llamadas listas para las
  herramientas existentes del constructor (Elementor: `update-kit-globals`; Divi 5: `set-divi-global-color` /
  `set-divi-typography`), que sólo se ejecutan si el usuario lo confirma.
- S6. Constructores. «que se adapte al contructor que se esta utilizando»: se resuelve el constructor activo con
  `BuilderRegistry::active_slugs()` y se arma con su formato: Elementor 4 atómico (`ElementorPageCreator`), Divi 5
  (`Divi5PageCreator`), Gutenberg (bloques del núcleo). Sin ninguno de esos disponibles (p. ej. Elementor sólo v3, Divi
  4, WPBakery, Flatsome) responde un error que nombra el constructor detectado y que no está soportado, sin escribir.
  Si hay más de uno activo, quien llama puede elegir con un parámetro `builder`; sin él, se usa el orden Elementor 4,
  Divi 5, Gutenberg.
- S7. Herramientas: `analyze-site-design` (lectura; devuelve el diseño neutro) y `clone-site-design` (escritura; analiza
  o recibe un diseño neutro y crea el borrador). Siguen el registro de `ExtendedAbilityRegistrar` (ABILITIES, permisos
  de módulo y sólo lectura, auditoría). Pruebas PHPUnit con RED primero por regla, docs (README, readme.txt) y versión
  1.16.0.

## Tasks

- [x] T1 (S2) Lector seguro de URL (`src/DesignClone/SafeFetcher.php`): esquemas, IP pública por DNS en cada salto,
  redirecciones, tiempo, tamaño, tipo de contenido. Ruta: worker. Risk: item 2 (seguridad, SSRF). Commit: dc935b1, 7c2c5e4, 60d6215, 1977440.
- [x] T2 (S4, S7) Diseño neutro: esquema, analizador HTML/CSS con DOMDocument, relleno de contenido, paleta y fuentes;
  herramienta `analyze-site-design`. Ruta: worker. Risk: item 2 (nueva entrada de lectura saliente). Commit: 71edd0d, 71d51b7, 6111fe6, b367e7e.
- [x] T3 (S3, S5, S6, S7) `clone-site-design` + traductor a Elementor 4 + propuesta de estilos globales. Ruta: worker. Risk: none (sólo crea borradores nuevos; Elementor real se prueba en T6). Commit: 6ce16c1.
- [x] T4 (S6) Traductor a Divi 5. Ruta: worker (en paralelo con T5). Risk: none (sólo borradores nuevos). Commit: cbd5d1b.
- [x] T5 (S6) Traductor a Gutenberg. Ruta: worker (en paralelo con T4). Risk: none (sólo borradores nuevos). Commit: 40a3f0c.
- [x] T6 (S7) Docs, versión 1.16.0, suite completa y prueba en vivo contra una URL real. Ruta: worker (respaldo de contexto). Risk: none. Commit: dafc4f4, 5009a20.

## Log

- L1 (2026-11-30) Pedido verbatim: «Necesito unsa opcion que permita realizar un clonaje de web del diseño como tal pero
  que se adapte al contructor que se esta utilizando». Respuestas: (1) «URL de una web pública (Recomendada)»; (2) «Una
  página por vez (Recomendada)»; (3) «Solo diseño, contenido de ejemplo (Recomendada)»; (4) «Proponerlos, aplicar con
  confirmación (Recomendada)». Antes: «Ya puedo utlizar el plugin en produccion».
- L2 (2026-11-30) Exploración: herramientas en `ExtendedAbilityRegistrar::ABILITIES` (`:39-121`) y `ability()` (`:3151`),
  catálogo probado en `tests/AbilityCatalogTest.php:27-40`; constructores activos en `BuilderRegistry::active_slugs()`
  (`:100-130`); Elementor 4 `create-elementor-page` (`:737`, nodos e-flexbox/e-div-block/e-heading/e-paragraph/e-button/
  e-image/e-divider, `ElementorTreeValidator`), sin creador v3; Divi 5 `create-divi-page` (`:871`,
  `Divi5PageCreator::create` `:115`, `DiviTreeValidator`); Gutenberg `create-page` (`AbilityRegistrar.php:32`).
  Diseño global: `update-kit-globals` (`:727`), `set-divi-global-color` (`:375`), `set-divi-typography`. HTTP saliente
  sólo con `wp_safe_remote_*` (`ClientRegistry.php:108`); `LocalEnvironment::is_private_ip` (`:57-115`) reutilizable. No
  hay DOMDocument ni parser de CSS en `src/`; `composer.json` sólo exige `ext-json`.
- L3 (2026-11-30) T1 (worker). Verificación independiente: sin bypass de parseo ni de redirecciones; encontró DNS
  rebinding (WordPress revalida con otra resolución y no bloquea 169.254/16 ni 100.64/10). Corregido fijando la IP
  validada con `CURLOPT_RESOLVE` por salto (7c2c5e4, comprobado con curl real: el servidor interno no recibe nada) y
  negándose sin pedir nada si no hay curl (60d6215; en WP 6.9 `http_api_transports` no se consulta). Más rangos bloqueados
  (6to4, Teredo, 64:ff9b:1::/48, fec0::/10, 192.88.99.0/24) y `%`/`\` rechazados. 35 pruebas; suite 3149 OK. Residuales
  documentados: proxy de WordPress, plugin que corta con `pre_http_request`, IP literales sin anclar (no hay DNS).
- L4 (2026-11-30) Review nativa `review-c999272fb9202a31` de T1 (a2a0829..a192640): aprobada con avisos. Corregidos en
  1977440: si el anclaje falla el pedido no sale (`PinFailure`), se anclan todas las IP validadas (y el host con y sin punto
  final), tope total de 20 s por lectura (`nexo_mcp_clone_timeout`), URL recortada y espacios del `Location`
  codificados, pruebas del resolvedor y de curl por defecto. 43 pruebas; suite 3157 OK.
- L5 (2026-11-30) T2 (worker) en 71edd0d: formato neutro v1 (`NeutralDesign`), `CssReader`, `DesignAnalyzer`,
  `SiteDesignReader`, herramienta `analyze-site-design` (lectura, mismo permiso que `get-design-system`). La suite al límite
  de 128 MB ya estaba al borde en la base; `WP_Test_State::reset()` libera ciclos (`gc_collect_cycles`). Verificación
  independiente: S4 sin fugas (32 canales probados) salvo nombres de fuente libres; defectos D1 (`var()` encadenados →
  memoria agotada con ~20 KB de CSS) y D2 (155 s con 2500 reglas × 20 000 elementos). Corregidos en 71d51b7: tope a la
  expansión de `var()`, caché de estilos, corte al llegar a 400 nodos, presupuesto de 10 s; validador con `\z`, sin
  controles ni bidi; `source.url` normalizada; nombres de fuente con forma de fuente o genérico. D2 ahora 0,02 s.
  Aviso abierto: con alcances OAuth, `mcp:read` alcanza (igual que `get-design-system`).
- L6 (2026-11-30) Review nativa `review-b85d3138a2b31686` de T2 (afd37fd..812e945): corrección obligatoria
  R3-container-node-cap-overrun (un contenedor sumaba su nodo después de los hijos y pasaba el tope de 400 → diseño
  inválido); RED con filas flex anidadas, corregido en 6111fe6 (reserva previa), validada y aprobada. Avisos corregidos
  en b367e7e: lector de CSS lineal (hojas hostiles de 512 KB: 1,65 s → 0,017 s), corte en `MAX_RULES`, CSS dentro del
  presupuesto de análisis, lectura total con tope de 25 s (página 20 s, hojas con lo que quede, 5 s para analizar).
  f4d63f6: `memory_limit` 512M en `phpunit.xml.dist` (con 128M por defecto, PHP 8.1 quedaba a 1 MB del límite).
- L7 (2026-11-30) T3 (worker) en 6ce16c1: `DesignMapper`, `MapperRegistry` (orden fijo elementor4, divi5, gutenberg;
  las clases que faltan se saltean), `Elementor4Mapper`, `CloneSiteDesign`, herramienta `clone-site-design` (escritura,
  mismo permiso que `create-elementor-page`; sólo lectura la niega). Decisiones: botones sin enlace (el validador rechaza
  `#` y S4 prohíbe los del origen); `e-image` sin adjunto (Elementor muestra su marcador); nodo rechazado → se omite su
  estilo o el nodo con aviso; tope de 200 elementos del validador; `columns` no se traduce. Assess: riesgo medio, review
  no debida. RED débil (clases inexistentes). Elementor probado con dobles; el real va en T6.
- L8 (2026-11-30) T4 (cbd5d1b) y T5 (40a3f0c) en paralelo. Divi 5: vía `Divi5PageCreator`, columnas iguales hasta 6 (más →
  6 con aviso), filas anidadas aplanadas dentro de una celda, botón sin `linkUrl`, imagen sin `src`, spacer = divider
  oculto; propuesta con `set-divi-global-color` y `set-divi-typography`. Gutenberg: `serialize_blocks()` + `wp_insert_post`
  en borrador, `core/group`/`columns`/`heading`/`paragraph`/`buttons`/`image` sin `src`/`separator`/`spacer`; no hay
  herramienta de estilos globales de bloques → `apply` vacío y nota hacia Editor del sitio › Estilos. RED no observado en
  ninguno (clases escritas antes que las pruebas). Juntos: 3279 pruebas OK, PHPCS y PHPStan limpios. Render real de
  Divi 5 y del editor de bloques pendiente para T6.
- L9 (2026-11-30) Review `review-4dc5b10ec2c0bdd6` de T4/T5 aprobada; avisos corregidos en dafc4f4 (relleno y fondo de
  una sección con columnas aplicados una sola vez en Gutenberg, RED 2≠1; pruebas reales del `edit_url` de Divi). T6 en
  5009a20: README, readme.txt 1.16.0, `nexo-mcp.php` 1.16.0. Review `review-251b1e6552de9a35` aprobada (el aviso de `eval`
  no aplica: la clase ya corre en procesos aparte). Suite 3282 OK, PHPCS y PHPStan limpios. Prueba en vivo aislada
  (`nexo-mcp-clone`, 8094, bajada con `down -v`): Gutenberg con getbootstrap.com/pricing (6 secciones, 82 nodos, 1,6 s)
  y wordpress.org (19 secciones, 99 nodos, 4 s): borradores, `parse_blocks` idéntico al re-serializar, `do_blocks` sin
  avisos, 0 URL/host/marca/palabras del origen. Elementor 4.4.2 atómico: borradores 14 y 16, `_elementor_data` válido,
  render sin avisos, sin URL de origen; propuesta con `update-kit-globals`. 127.0.0.1, 169.254.169.254, localhost:8094 y
  `db` rechazados sin escribir. Divi 5: SKIP (comercial, no instalado).
- L10 (2026-11-30) Entrega. Respuestas: «4 PR encadenados (Recomendada)» y «Exigir mcp:builders (Recomendada)»: «Más
  estricto: un token solo de lectura general no puede disparar pedidos salientes». `PermissionPolicy::
  can_module_read_outbound` (d9a98cc, RED método inexistente → verde) y prueba a nivel herramienta con README/readme.txt.
  Verificación independiente: 83 herramientas × 19 escenarios, sólo cambia `analyze-site-design` (connect+read → DENY,
  +builders → ALLOW; sólo lectura no la bloquea). Aviso: un token emitido en «Solo revisar» no trae `mcp:builders`
  (documentado). Suite 3284 OK.
- L11 (2026-11-30) Pedido: «Corre la prueba en vivo» (Divi 5, antes SKIP). Contenedor local aislado `nexo-mcp-divi`
  (8095, Divi 5.19.1, WP 6.9.4; Divi 5 necesita más de 128M: wp-cli con 1G y `WP_MEMORY_LIMIT` 512M). Verificación
  independiente con `builder: divi5`: getbootstrap.com/pricing (2,2 s, 6 secciones, 79 nodos) y wordpress.org (5 s, 19
  secciones, 135 nodos), 0 omitidos, 0 avisos; borradores `page` con `wp:divi/*` que el `BlockParser` de Divi acepta,
  `get-page-structure` OK, render del servidor y vista previa 200 sin errores, constructor visual (`et_fb=1`) 200. Sin
  URL, host, marca ni palabras del origen. Clonar no cambió ninguna opción global; las 3 llamadas propuestas a
  `set-divi-global-color` funcionan (con `divi_design_tools_enabled`) y se deshicieron con `undo-divi-design-change`.
  Otras páginas intactas; destinos privados rechazados sin crear borradores. No verificado: cómo se ve dentro del
  constructor visual (requiere navegador) y `set-divi-typography` ejecutado.
