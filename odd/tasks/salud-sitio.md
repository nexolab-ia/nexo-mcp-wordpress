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
- S6. Pruebas PHPUnit con RED primero por regla (S1-S4), docs (README, readme.txt changelog) y versión 1.15.0.

## Tasks

- [ ] T1 (S1, S2, S3) Retención de auditoría, limpieza de límites vencidos y casilla de desinstalar. Ruta: worker. Risk: item 1 (borra datos guardados).
- [ ] T2 (S4) Divi por `CachePurger` y 5 proveedores nuevos. Ruta: worker. Risk: item 3 (cambia el vaciado que usan escrituras existentes) e item 6 (sin pruebas contra los plugins reales).
- [ ] T3 (S6) Docs, versión 1.15.0, suite completa. Ruta: padre inline. Risk: none.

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
