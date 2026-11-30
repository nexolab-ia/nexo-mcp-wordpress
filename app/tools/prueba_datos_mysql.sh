#!/usr/bin/env bash
# Prueba de la limpieza de datos de Nexo MCP contra el WordPress 6.9 + MySQL 8 de docker-compose.
#
# (a) Retención: con N días, la auditoría más vieja se borra y la nueva queda, también con más de 1000 filas viejas
#     (lotes `DELETE … LIMIT`).
# (b) Los límites de uso vencidos se borran y los vigentes quedan con sus `hits`.
# (c) El evento `nexo_mcp_data_cleanup` está programado y `wp cron event run` lo ejecuta.
# (d) Con `nexo_mcp_rate_limits` renombrada el DELETE falla: queda una fila `data-cleanup` con estado `error` y el
#     mensaje real de MySQL, y la auditoría vieja igual se borra.
# (e) `uninstall.php` (incluido con WP_UNINSTALL_PLUGIN; nunca `wp plugin uninstall`, que borraría la carpeta montada)
#     con la casilla apagada deja las 5 tablas y con la casilla encendida las borra; las opciones siguen.
#
# Al terminar restaura el nombre de la tabla, las tablas (Installer::install()) y los ajustes, aun si algo falla o
# llega una señal. OJO: (e) borra las tablas de Nexo MCP del sitio y las recrea vacías; usar sólo en el sitio de prueba.
# Sale distinto de 0 si alguna comprobación falla o si la restauración final no se pudo comprobar.
#
# Guarda de aislamiento: fuera de la CI (variable CI vacía) se niega a correr, sin tocar nada y con salida 2, si
# COMPOSE_PROJECT_NAME no está o es `nexo-mcp` (el sitio de desarrollo). GitHub Actions define CI=true.
#
# Uso (desde app/):  tools/prueba_datos_mysql.sh
# Aislado de otro sitio:  COMPOSE_PROJECT_NAME=nexo-mcp-mysqltest NEXO_WP_PORT=8091 docker compose up -d …
#                         y el mismo COMPOSE_PROJECT_NAME al correr el script.
set -uo pipefail

if [ -z "${CI:-}" ] && { [ -z "${COMPOSE_PROJECT_NAME:-}" ] || [ "$COMPOSE_PROJECT_NAME" = "nexo-mcp" ]; }; then
	echo "FALLA: esta prueba borra y recrea las tablas nexo_mcp_* del sitio; no se corre sobre el proyecto de desarrollo («${COMPOSE_PROJECT_NAME:-sin COMPOSE_PROJECT_NAME}»)." >&2
	echo "Correla aislada, p. ej.: COMPOSE_PROJECT_NAME=nexo-mcp-mysqltest NEXO_WP_PORT=8091 (levantar con docker compose up -d y usar los mismos valores aquí)." >&2
	exit 2
fi

cd "$(dirname "$0")/.."
# shellcheck source=wpcli.sh
source tools/wpcli.sh

fallas=0
ok() { echo "OK: $1"; }
falla() { echo "FALLA: $1"; fallas=$((fallas + 1)); }
# Compara el valor obtenido con el esperado.
verificar() { # descripción esperado obtenido
	if [ "$2" = "$3" ]; then ok "$1 ($3)"; else falla "$1: se esperaba «$2» y fue «$3»"; fi
}
php() { wpcli eval "$1" 2>/dev/null; }

wpcli_levantar || { echo "FALLA: no se pudo levantar el contenedor de wp-cli"; exit 1; }

original="$(wpcli option get nexo_mcp_settings --format=json 2>/dev/null)"
[ -n "$original" ] || { echo "FALLA: no se pudieron leer los ajustes"; wpcli_bajar; exit 1; }
with_settings() { printf '%s' "$original" | python3 -I -c "import json,sys; s=json.load(sys.stdin); s.update($1); print(json.dumps(s))"; }
# Guarda ajustes y comprueba que lo guardado es lo pedido (la opción tiene un saneador).
guardar_ajustes() { # cambios de python
	wpcli option update nexo_mcp_settings "$(with_settings "$1")" --format=json >/dev/null 2>&1
}
ajuste() { wpcli option get nexo_mcp_settings --format=json 2>/dev/null | python3 -I -c "import json,sys; print(json.load(sys.stdin).get('$1'))"; }

restaurar() {
	local rc=$? restauracion=0
	trap - EXIT INT TERM
	echo
	echo "### Restaurando"
	# Si la tabla quedó renombrada, volver al nombre original (sólo si no se recreó ya).
	if [ "$(php 'global $wpdb; $p = $wpdb->prefix . "nexo_mcp_rate_limits"; $b = $p . "_bak_prueba";
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $b ) ) ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $p ) ) ) { $r = $wpdb->query( "DROP TABLE `$b`" ); }
			else { $r = $wpdb->query( "RENAME TABLE `$b` TO `$p`" ); }
			echo false === $r ? "error" : "ok";
		} else { echo "ok"; }')" != "ok" ]; then
		echo "FALLA: no se pudo devolver el nombre original de la tabla nexo_mcp_rate_limits"; restauracion=1
	fi
	if [ "$(php '(new \NexoDev\NexoMCP\Installation\Installer())->install(); echo "ok";')" != "ok" ]; then
		echo "FALLA: Installer::install() no terminó bien"; restauracion=1
	fi
	if ! wpcli option update nexo_mcp_settings "$original" --format=json >/dev/null 2>&1; then
		echo "FALLA: no se pudieron restaurar los ajustes"; restauracion=1
	fi
	local n_tablas actuales
	n_tablas="$(tablas)"
	if [ "$n_tablas" != "5" ]; then
		echo "FALLA: tras restaurar hay $n_tablas tablas nexo_mcp_* y se esperaban 5"; restauracion=1
	fi
	actuales="$(wpcli option get nexo_mcp_settings --format=json 2>/dev/null)"
	if ! python3 -I -c "import json,sys; sys.exit(0 if json.loads(sys.argv[1]) == json.loads(sys.argv[2]) else 1)" "$original" "$actuales" 2>/dev/null; then
		echo "FALLA: los ajustes restaurados no coinciden con los originales"; restauracion=1
	fi
	[ "$restauracion" -eq 0 ] && echo "Tablas y ajustes restaurados."
	wpcli_bajar
	if [ "$rc" -ne 0 ]; then exit "$rc"; fi
	[ "$restauracion" -eq 0 ] || exit 1
}
trap restaurar EXIT
trap 'exit 130' INT TERM

marca="mysql$RANDOM$RANDOM"

# Inserta $1 filas de auditoría de la herramienta $2 con antigüedad de $3 días (una sola consulta).
insertar_auditoria() {
	php "global \$wpdb; \$t = \$wpdb->prefix . 'nexo_mcp_audit_log'; \$n = (int) $1; \$when = gmdate( 'Y-m-d H:i:s', time() - $3 * DAY_IN_SECONDS );
		\$vals = array(); for ( \$i = 0; \$i < \$n; \$i++ ) { \$vals[] = \$wpdb->prepare( '(%s,%s,%s,%s)', \$when, '$2', 'read', 'success' ); }
		foreach ( array_chunk( \$vals, 500 ) as \$c ) { \$wpdb->query( 'INSERT INTO ' . \$t . ' (occurred_at, tool, operation, status) VALUES ' . implode( ',', \$c ) ); }"
}
contar_auditoria() { php "global \$wpdb; echo (int) \$wpdb->get_var( \$wpdb->prepare( 'SELECT COUNT(*) FROM ' . \$wpdb->prefix . 'nexo_mcp_audit_log WHERE tool = %s', '$1' ) );"; }
# Inserta un límite de uso con clave $1 (texto), $2 hits y vencimiento a $3 segundos desde ahora (negativo = vencido).
insertar_limite() {
	php "global \$wpdb; \$wpdb->insert( \$wpdb->prefix . 'nexo_mcp_rate_limits', array( 'bucket_key' => substr( hash( 'sha256', '$1' ), 0, 64 ), 'window_start' => gmdate( 'Y-m-d H:i:s', time() - 7200 ), 'hits' => $2, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + ( $3 ) ) ) );" >/dev/null
}
hits_limite() { php "global \$wpdb; \$v = \$wpdb->get_var( \$wpdb->prepare( 'SELECT hits FROM ' . \$wpdb->prefix . 'nexo_mcp_rate_limits WHERE bucket_key = %s', substr( hash( 'sha256', '$1' ), 0, 64 ) ) ); echo null === \$v ? 'ninguna' : \$v;"; }
limpiar() { php 'NexoDev\NexoMCP\Maintenance\DataRetention::run();' >/dev/null; }
tablas() { php 'global $wpdb; $n = 0; foreach ( array( "audit_log", "rate_limits", "oauth_clients", "oauth_codes", "oauth_tokens" ) as $t ) { if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . "nexo_mcp_" . $t ) ) ) { $n++; } } echo $n;'; }

php '(new \NexoDev\NexoMCP\Installation\Installer())->install();' >/dev/null
[ "$(tablas)" = "5" ] || { falla "las 5 tablas no existen antes de empezar"; exit 1; }

echo "### (a) Retención de auditoría (30 días, más de 1000 filas viejas)"
guardar_ajustes "audit_retention_days=30"
verificar "el ajuste audit_retention_days quedó guardado" "30" "$(ajuste audit_retention_days)"
viejo="$marca-viejo"; nuevo="$marca-nuevo"
insertar_auditoria 2500 "$viejo" 60
insertar_auditoria 5 "$nuevo" 1
verificar "filas viejas insertadas" "2500" "$(contar_auditoria "$viejo")"
limpiar
verificar "filas viejas tras la limpieza" "0" "$(contar_auditoria "$viejo")"
verificar "filas nuevas tras la limpieza" "5" "$(contar_auditoria "$nuevo")"

echo
echo "### (b) Límites de uso vencidos"
insertar_limite "$marca-vencido-1" 4 -3600
insertar_limite "$marca-vencido-2" 9 -60
insertar_limite "$marca-vigente-1" 7 3600
insertar_limite "$marca-vigente-2" 3 600
verificar "límite vencido 1 antes" "4" "$(hits_limite "$marca-vencido-1")"
verificar "límite vencido 2 antes" "9" "$(hits_limite "$marca-vencido-2")"
limpiar
verificar "límite vencido 1 tras la limpieza" "ninguna" "$(hits_limite "$marca-vencido-1")"
verificar "límite vencido 2 tras la limpieza" "ninguna" "$(hits_limite "$marca-vencido-2")"
verificar "hits del límite vigente 1" "7" "$(hits_limite "$marca-vigente-1")"
verificar "hits del límite vigente 2" "3" "$(hits_limite "$marca-vigente-2")"

echo
echo "### (c) Evento programado y ejecutado por wp cron"
eventos="$(wpcli cron event list --fields=hook --format=csv 2>/dev/null)"
if printf '%s\n' "$eventos" | grep -qx 'nexo_mcp_data_cleanup'; then ok "el evento nexo_mcp_data_cleanup está programado"; else falla "el evento nexo_mcp_data_cleanup no está programado"; fi
viejo_c="$marca-cron-viejo"; nuevo_c="$marca-cron-nuevo"
insertar_auditoria 3 "$viejo_c" 60
insertar_auditoria 2 "$nuevo_c" 1
insertar_limite "$marca-cron-vencido" 5 -60
verificar "auditoría vieja antes del cron" "3" "$(contar_auditoria "$viejo_c")"
verificar "límite vencido antes del cron" "5" "$(hits_limite "$marca-cron-vencido")"
if wpcli cron event run nexo_mcp_data_cleanup >/dev/null 2>&1; then ok "wp cron event run nexo_mcp_data_cleanup terminó bien"; else falla "wp cron event run nexo_mcp_data_cleanup falló"; fi
verificar "auditoría vieja tras el cron" "0" "$(contar_auditoria "$viejo_c")"
verificar "auditoría nueva tras el cron" "2" "$(contar_auditoria "$nuevo_c")"
verificar "límite vencido tras el cron" "ninguna" "$(hits_limite "$marca-cron-vencido")"

echo
echo "### (d) Fallo del DELETE de límites de uso (tabla renombrada)"
viejo_d="$marca-falla-viejo"
ultimo_id="$(php 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM " . $wpdb->prefix . "nexo_mcp_audit_log" );')"
insertar_auditoria 1200 "$viejo_d" 60
verificar "auditoría vieja antes de la limpieza" "1200" "$(contar_auditoria "$viejo_d")"
php 'global $wpdb; $p = $wpdb->prefix . "nexo_mcp_rate_limits"; $wpdb->query( "RENAME TABLE `$p` TO `{$p}_bak_prueba`" );' >/dev/null
limpiar
errores="$(php "global \$wpdb; echo (int) \$wpdb->get_var( 'SELECT COUNT(*) FROM ' . \$wpdb->prefix . 'nexo_mcp_audit_log WHERE tool = \'data-cleanup\' AND operation = \'admin\' AND status = \'error\' AND id > $ultimo_id' );")"
detalle="$(php "global \$wpdb; echo \$wpdb->get_var( 'SELECT result_summary FROM ' . \$wpdb->prefix . 'nexo_mcp_audit_log WHERE tool = \'data-cleanup\' AND status = \'error\' AND id > $ultimo_id ORDER BY id DESC LIMIT 1' );")"
verificar "filas data-cleanup con estado error" "1" "$errores"
if printf '%s' "$detalle" | grep -q "doesn't exist" && printf '%s' "$detalle" | grep -q 'nexo_mcp_rate_limits'; then
	ok "el mensaje real de MySQL quedó en la auditoría ($detalle)"
else
	falla "el mensaje de MySQL no quedó en la auditoría: «$detalle»"
fi
verificar "auditoría vieja borrada pese al fallo" "0" "$(contar_auditoria "$viejo_d")"
# Se devuelve el nombre y se quitan las filas de error que dejó la prueba.
php 'global $wpdb; $p = $wpdb->prefix . "nexo_mcp_rate_limits"; $wpdb->query( "RENAME TABLE `{$p}_bak_prueba` TO `$p`" );' >/dev/null
verificar "tabla de límites de nuevo con su nombre" "5" "$(tablas)"
php "global \$wpdb; \$wpdb->query( 'DELETE FROM ' . \$wpdb->prefix . 'nexo_mcp_audit_log WHERE tool = \'data-cleanup\' AND id > $ultimo_id' );" >/dev/null

echo
echo "### (e) uninstall.php con la casilla apagada y encendida"
desinstalar() { php "define( 'WP_UNINSTALL_PLUGIN', 'nexo-mcp/nexo-mcp.php' ); include WP_PLUGIN_DIR . '/nexo-mcp/uninstall.php';" >/dev/null; }
guardar_ajustes "delete_data_on_uninstall=False"
verificar "casilla apagada guardada" "False" "$(ajuste delete_data_on_uninstall)"
desinstalar
verificar "tablas con la casilla apagada" "5" "$(tablas)"
guardar_ajustes "delete_data_on_uninstall=True"
verificar "casilla encendida guardada" "True" "$(ajuste delete_data_on_uninstall)"
desinstalar
verificar "tablas con la casilla encendida" "0" "$(tablas)"
opciones="$(php 'echo get_option( "nexo_mcp_settings" ) ? "si" : "no";')"
verificar "la opción nexo_mcp_settings sigue" "si" "$opciones"

echo
if [ "$fallas" -eq 0 ]; then
	echo "OK: todas las comprobaciones de datos contra MySQL pasaron."
else
	echo "FALLA: $fallas comprobación(es) fallaron."
	exit 1
fi
