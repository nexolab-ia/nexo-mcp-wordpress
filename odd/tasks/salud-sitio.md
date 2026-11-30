# Operación y salud del sitio: limpieza de tablas y vaciado de cachés de página

El registro de auditoría y los límites de uso crecen sin límite, las tablas `nexo_mcp_*` sobreviven a la desinstalación
y las escrituras de Divi no avisan a los plugins de caché de página. Rama `feat/salud-sitio` desde `origin/main`
(c059a89, v1.14.1). Mapa de partida: exploración del 2026-11-28 (L2).

## Specs

- S1. Retención de auditoría. Decisión del usuario: «Configurable en Sistema, 90 días por defecto (Recomendada)»:
  «Un campo en la pestaña Sistema y una tarea diaria que borra lo más viejo. También se borran los límites de uso
  vencidos.» El ajuste existente `audit_retention_days` (`src/Support/Settings.php:83`, hoy fijo en 90 en
  `src/Admin/SettingsController.php:83` y sin uso) pasa a ser editable en la pestaña Sistema (entero 7-3650, por
  defecto 90; fuera de rango o no numérico se rechaza y el valor guardado no cambia). Una tarea diaria de WP-Cron borra
  las filas de `nexo_mcp_audit_log` con `occurred_at` anterior a ahora menos N días, en lotes acotados.
- S2. Límites de uso vencidos: la misma tarea diaria borra las filas de `nexo_mcp_rate_limits` con `expires_at` ya
  pasado. Las filas vigentes no se tocan (el límite sigue contando igual).
- S3. Desinstalar. Decisión del usuario: «Casilla opcional: borrar datos al desinstalar (Recomendada)»: «Apagada por
  defecto. Si el admin la marca, desinstalar borra las tablas.» Casilla en Sistema; con la casilla apagada
  `uninstall.php` hace exactamente lo de hoy; encendida, además borra (`DROP TABLE IF EXISTS`) las 5 tablas
  `nexo_mcp_audit_log`, `nexo_mcp_rate_limits`, `nexo_mcp_oauth_clients`, `nexo_mcp_oauth_codes`,
  `nexo_mcp_oauth_tokens`. La desactivación desprograma la tarea nueva (como `nexo_mcp_oauth_purge`).
- S4. Cachés de página. Decisión del usuario: «Divi por CachePurger + más plugins (Recomendada)»: «Divi pasa por el
  mismo punto de vaciado y se agregan SG Optimizer, Breeze, WP Super Cache, WP Fastest Cache y Nginx Helper.» Las
  escrituras de Divi que hoy sólo borran su CSS (`Divi5Adapter.php:150-173`, `DiviAdapter.php:55`,
  `DiviTemplateStore.php:647`, `DiviDesignStore.php:1257`, `DiviLibraryEditor.php:1092-1134`) también llaman a
  `CachePurger` (por página cuando afecta a páginas concretas; global cuando afecta a todo el sitio: Theme Builder,
  diseño global, presets, ítem global de biblioteca), respetando `cache_purge_enabled`. `KnownCacheProviders` suma los
  5 plugins con su API pública real (por entrada y global), sin fallar si el plugin no está.
- S5. Historial de presets. Decisión del usuario: «Dejarlo fuera (Recomendada)»: «El tope que ya existe alcanza. Nos
  enfocamos en las tablas y las cachés.» No se toca `nexo_mcp_divi_design_history`.
- S7. Prueba contra MySQL real. Pedido del usuario: «Realicemos la prueba contra Mysql con orbstack»; respuesta:
  «Script versionado + paso en la CI e2e (Recomendada)»: «tools/prueba_datos_mysql.sh queda en el repo y la CI lo
  corre junto a las pruebas punta a punta. Cambia la CI (un PR chico)». Contra el WordPress 6.9 + MySQL 8 de
  `app/docker-compose.yml` (vía `tools/wpcli.sh`) comprueba: (a) retención: con N días, las filas de auditoría más viejas
  se borran y las nuevas quedan, también con más de 1000 filas viejas (lotes `DELETE … LIMIT` con `%i`); (b) límites de
  uso vencidos se borran y los vigentes quedan con sus `hits`; (c) el evento `nexo_mcp_data_cleanup` está programado y
  `wp cron event run` lo ejecuta; (d) con `nexo_mcp_rate_limits` renombrada, el DELETE falla, queda en auditoría una
  fila `data-cleanup` con estado `error` y el mensaje real de MySQL, y la auditoría vieja igual se borra; (e)
  `uninstall.php` (incluido con `WP_UNINSTALL_PLUGIN`, nunca `wp plugin uninstall`, que borraría la carpeta montada)
  con la casilla apagada deja las 5 tablas y con la casilla encendida las borra; las opciones siguen. Al terminar
  restaura tablas (`Installer::install()`), nombre de tabla y ajustes, aun si falla. Sale distinto de 0 si algo falla.
  Localmente corre aislado en OrbStack (otro `COMPOSE_PROJECT_NAME` y `NEXO_WP_PORT`), sin tocar el sitio de 8080.
  Avisos de la review (L7, «Realiza la correcion»): fuera de la CI (`CI` vacía) el script se niega a correr, sin tocar
  nada y con salida distinta de 0, si `COMPOSE_PROJECT_NAME` no está o es `nexo-mcp`; la restauración comprueba cada
  paso y, si alguno falla, lo dice y el script sale distinto de 0; (c) y (d) comprueban que las filas a borrar existen
  antes de la limpieza.
- S6. Pruebas PHPUnit con RED primero por regla (S1-S4), docs (README, readme.txt changelog) y versión 1.15.0.

## Tasks

- [x] T1 (S1, S2, S3) Retención de auditoría, limpieza de límites vencidos y casilla de desinstalar. Ruta: worker. Risk: item 1 (borra datos guardados). Commit: 54eddf2, 543b21e.
- [x] T2 (S4) Divi por `CachePurger` y 5 proveedores nuevos. Ruta: worker. Risk: item 3 (cambia el vaciado que usan escrituras existentes) e item 6 (sin pruebas contra los plugins reales). Commit: be5a403, 543b21e.
- [x] T4 (S7) Script `tools/prueba_datos_mysql.sh`, paso en la CI e2e y docs. Ruta: worker (respaldo de contexto). Risk: item 5 (cambia la CI). Commit: 3874257, 5b9321a, e2e1727.
- [x] T3 (S6) Docs, versión 1.15.0, suite completa. Ruta: padre inline. Risk: none. Commit: ver L3.

## Log

- L1 (2026-11-28) Pedido del usuario, verbatim: «La operacion y salud del sitio». Respuestas: (1) «Configurable en
  Sistema, 90 días por defecto (Recomendada)»; (2) «Casilla opcional: borrar datos al desinstalar (Recomendada)»;
  (3) «Divi por CachePurger + más plugins (Recomendada)»; (4) «Dejarlo fuera (Recomendada)». Antes: «Antes de abrir
  inidcame que mejoras harias mas al plugn y que extras añadirias» (el PR de `feat/divi-library` queda en espera).
- L2 (2026-11-28) Exploración: tablas en `src/Installation/Installer.php:135-210`; sólo existe la tarea diaria
  `nexo_mcp_oauth_purge` (`src/Plugin.php:245-256`, desprogramada en `src/Activation/Deactivator.php:25`) que purga
  códigos/tokens vencidos y clientes huérfanos; auditoría (`AuditRepository::insert`) y `RateLimiter::consume` nunca
  borran; `uninstall.php:19-24` sólo borra opciones. `src/Cache/CachePurger.php` (`after_post_change` :55,
  `after_global_change` :67, `run` :86 con `cache_purge_enabled`) y `src/Cache/KnownCacheProviders.php:33-165` (WP
  Rocket, LiteSpeed, W3TC, Swift, caché de objetos) ya existen; los llaman `WriteGateway.php:249`, `WorkingCopy.php:430`,
  `Fields/FieldGateway.php:169`, `WordPress/AppearanceGateway.php:116`. El bootstrap de pruebas no tiene `$wpdb` ni
  `wp_schedule_event` falsos.
- L3 (2026-11-28) Entrega. T1 (worker): `src/Maintenance/DataRetention.php`, evento diario `nexo_mcp_data_cleanup`
  (lotes de 1000, tope 100 lotes por tabla), sección Sistema › Datos con `form="nexo-mcp-settings-form"`; la casilla
  borra las tablas aunque no esté `NEXO_MCP_REMOVE_DATA` (las opciones siguen dependiendo de la constante). T2 (worker):
  la purga por página va dentro de `Divi5Adapter::flush`/`DiviAdapter::flush`; global en
  `DiviTemplateStore::clear_caches`, `DiviDesignStore::flush` y una vez por ítem global de biblioteca;
  `src/Cache/BestEffortPurge.php` traga excepciones del plugin de caché. WP Super Cache y WP Fastest Cache ya existían;
  se sumaron SG Optimizer, Breeze y Nginx Helper (APIs leídas de su código fuente). Verificaciones independientes: S1-S4
  pasan. Avisos corregidos en 543b21e (RED 3 fallas → verde): retención guardada fuera de 7-3650 se acota; Nginx
  Helper con `enable_purge` apagado cuenta como ausente (ni por URL ni global, no aparece como fallo); texto de
  biblioteca aclara que lo no renovado es el CSS de Divi. Suite: 3107 pruebas OK (1 deprecación previa), PHPCS y
  PHPStan limpios. Review nativa `review-37320227515fdbba` (rango 68d8e55..543b21e, lentes risk/resilience/reliability):
  aprobada y quemada; avisos no bloqueantes R3-001 (doble purga en `WorkingCopy::merge` de una página Divi:
  `WorkingCopy.php:426` y `:430`, sólo trabajo redundante) y R4 (si el DELETE diario falla no queda registro; tampoco
  `BestEffortPurge` registra). Pendientes conocidos, fuera de esta entrega: esos dos avisos, que con proxy y retención
  inválidos a la vez sólo se muestra el error del proxy, y pruebas contra MySQL real y plugins de caché reales.
  Versión 1.15.0 y docs (`app/README.md`, `readme.txt`).
- L4 (2026-11-30) Pedido: «Continuemos con lo pendiente». Respuestas: «Base de #53 a main, mergear ambos y release
  (Recomendada)», «Cerrarlos en un PR chico 1.15.1 (Recomendada)», «Sí, mergearlo» (#55). #53, #54 y #55 mergeados a
  `main` (a191c51, 8ca3ef6, 0f53905). Avisos cerrados en `fix/salud-avisos` (1.15.1), RED 5 fallas → verde: marca
  `Cache\PurgesPageCache` en `DiviAdapter`/`Divi5Adapter`, y `WorkingCopy::merge` no repite la purga si el adaptador la
  hizo (R3-001); `DataRetention` registra un DELETE fallido como `data-cleanup` error y sigue con la otra tabla, y
  `BestEffortPurge` registra la excepción como `cache-purge` error (R4); Sistema avisa a la vez el proxy y la retención
  inválidos. Suite 3114 OK (2 deprecaciones previas, también en la base), PHPCS y PHPStan limpios.
- L5 (2026-11-30) v1.15.1 publicada (PR #56 → 5b69f0f, run 46412370611). Pedido verbatim: «Realicemos la prueba
  contra Mysql con orbstack». Respuesta: «Script versionado + paso en la CI e2e (Recomendada)». Se agrega S7/T4.
- L6 (2026-11-30) T4 (worker) en 3874257: corrida real aislada en OrbStack (proyecto `nexo-mcp-mysqltest`, puerto 8091,
  bajado con `down -v`): 24 OK, exit 0, 18,8 s. Chequeo negativo (expectativa cambiada) → FALLA y exit 1, con
  restauración igual. (d) guardó `Table 'wordpress.wp_nexo_mcp_rate_limits' doesn't exist`. shellcheck no disponible.
- L7 (2026-11-30) PR #57. Review nativa `review-6a2991ed490de3f7` aprobada con avisos R1-001/R3-003 (sin guarda de
  aislamiento), R3-001 (restauración sin comprobar), R3-002 (sin precondición en (c)/(d)). Pedido verbatim: «Realiza la
  correcion». Se reabre T4 para esos avisos.
- L8 (2026-11-30) Avisos de L7 cerrados en e2e1727 (worker): guarda de aislamiento (salida 2 sin crear contenedores), restauración
  comprobada paso a paso (FALLA y salida 1 si falla), precondiciones en (c)/(d). Corrida aislada `nexo-mcp-fix`: todo OK, exit 0.
