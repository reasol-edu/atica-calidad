#!/usr/bin/env bash
# ÁTICA Calidad - script de arranque (Linux / macOS)
# Uso: ./start.sh [puerto]          (por defecto: 8080)
set -euo pipefail

PORT="${1:-${PORT:-8080}}"

# -- Rutas absolutas ------------------------------------------------------------
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DATA="${ROOT}/data"
APP="${ROOT}/app"
FP="${ROOT}/frankenphp"

# -- macOS: eliminar la cuarentena de Gatekeeper --------------------------------
if [[ "$(uname)" == "Darwin" ]]; then
    xattr -d com.apple.quarantine "${FP}" 2>/dev/null || true
fi

# -- Variables de entorno para la aplicación ------------------------------------
export APP_ENV=prod
export APP_DEBUG=0
export DOCUMENT_ROOT="${APP}/public"
export SERVER_ADDR=":${PORT}"
export DATABASE_URL="sqlite:///${DATA}/atica-calidad.db"
export MIGRATIONS_PATH=migrations/sqlite
# Copias de seguridad guardadas en el servidor: fuera de app/ para que sobrevivan a las actualizaciones.
export APP_BACKUP_DIR="${APP_BACKUP_DIR:-${DATA}/backups}"
export DEFAULT_URI="http://localhost:${PORT}"
export APP_LOG="${APP_LOG:-false}"
export APP_LOG_RETENTION_DAYS="${APP_LOG_RETENTION_DAYS:-90}"
export APP_EXTERNAL_ENABLED="${APP_EXTERNAL_ENABLED:-true}"
export APP_EXTERNAL_URL="${APP_EXTERNAL_URL:-https://seneca.juntadeandalucia.es/seneca/jsp/ComprobarUsuarioExt.jsp}"
export APP_EXTERNAL_URL_FORCE_SECURITY="${APP_EXTERNAL_URL_FORCE_SECURITY:-true}"
export MAILER_DSN="${MAILER_DSN:-null://null}"
export MAILER_FROM="${MAILER_FROM:-no-responder@example.com}"
export MESSENGER_TRANSPORT_DSN="${MESSENGER_TRANSPORT_DSN:-doctrine://default?auto_setup=0}"

# -- Carpeta de datos -----------------------------------------------------------
mkdir -p "${DATA}"

# php-cli (migraciones, precalentamiento de la caché, worker) no lee el php_ini del
# Caddyfile y con el límite por defecto de PHP (128M) el precalentamiento de la caché
# se queda sin memoria. PHPRC apunta a un php.ini mínimo con el mismo límite que el servidor.
mkdir -p "${DATA}/php"
printf 'memory_limit = 256M\n' > "${DATA}/php/php.ini"
export PHPRC="${DATA}/php"

# -- APP_SECRET: generar en el primer arranque ----------------------------------
if [[ ! -f "${DATA}/.secret" ]]; then
    echo "Generando APP_SECRET..."
    "${FP}" php-cli -r 'echo bin2hex(random_bytes(32));' 2>/dev/null > "${DATA}/.secret"
fi
export APP_SECRET="$(cat "${DATA}/.secret")"

# -- .env: exponer variables a PHP (bootEnv requiere el fichero .env) -----------
cat > "${APP}/.env" <<EOF
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=${APP_SECRET}
DATABASE_URL=${DATABASE_URL}
MIGRATIONS_PATH=${MIGRATIONS_PATH}
APP_BACKUP_DIR=${APP_BACKUP_DIR}
DEFAULT_URI=${DEFAULT_URI}
APP_LOG=${APP_LOG}
APP_LOG_RETENTION_DAYS=${APP_LOG_RETENTION_DAYS}
APP_EXTERNAL_ENABLED=${APP_EXTERNAL_ENABLED}
APP_EXTERNAL_URL=${APP_EXTERNAL_URL}
APP_EXTERNAL_URL_FORCE_SECURITY=${APP_EXTERNAL_URL_FORCE_SECURITY}
MAILER_DSN=${MAILER_DSN}
MAILER_FROM=${MAILER_FROM}
MESSENGER_TRANSPORT_DSN=${MESSENGER_TRANSPORT_DSN}
EOF

# -- Caché: limpiar posibles compilaciones parciales de arranques anteriores -----
rm -rf "${APP}/var/cache/"

# -- Base de datos SQLite --------------------------------------------------------
cd "${APP}"
echo "Precalentando caché. Espere por favor.."
"${FP}" php-cli bin/console cache:warmup --no-interaction

echo "Aplicando migraciones..."
"${FP}" php-cli bin/console doctrine:migrations:migrate --no-interaction

# -- Datos iniciales: el centro de demostración (IES Ada Lovelace) o, si no se
# pide, solo la cuenta admin/admin por defecto de app:setup. Son mutuamente
# excluyentes: app:load-demo-data falla si el usuario "admin" ya existe, así
# que nunca se llama a app:setup primero cuando se cargan datos de demo.
if [[ "${LOAD_DEMO_DATA:-false}" == "true" ]]; then
    echo "Cargando datos de demostración..."
    "${FP}" php-cli bin/console app:load-demo-data --no-interaction || true
else
    echo "Inicializando datos por defecto..."
    "${FP}" php-cli bin/console app:setup --no-interaction || true
fi

# -- Worker de Messenger (envío de emails en segundo plano) ---------------------
# FrankenPHP es monoproceso y el Caddyfile no puede supervisar workers, así que
# lanzamos el consumidor en segundo plano. El --time-limit recicla el proceso
# periódicamente; el bucle lo relanza si termina o falla.
#
# El php-cli de FrankenPHP no sabe atender señales: con un Ctrl+C o un kill, el worker se
# cae (Linux) o no se entera (macOS), y puede dejar un envío a medias. Por eso va en su
# propio grupo de procesos (set -m), para que el Ctrl+C no le llegue, y al salir se le pide
# que termine con messenger:stop-workers y se le espera.
cd "${APP}"
set -m
(
    while true; do
        "${FP}" php-cli bin/console messenger:consume async scheduler_default --time-limit=3600 --memory-limit=128M --quiet || true
        sleep 2
    done
) < /dev/null &
WORKER_PID=$!
set +m
disown "${WORKER_PID}"

SERVER_PID=""
cleanup() {
    # Al cerrar la ventana ya no hay dónde escribir: nada de lo que falle aquí debe cortar la parada.
    set +e
    trap '' HUP INT TERM
    echo ""
    echo "  Deteniendo ÁTICA Calidad. Espere por favor..."
    [[ -n "${SERVER_PID}" ]] && kill -TERM "${SERVER_PID}" 2>/dev/null

    # Primero el bucle, para que no vuelva a lanzar el worker; después, el worker.
    local consumer
    consumer="$(pgrep -P "${WORKER_PID}")"
    kill -KILL "${WORKER_PID}" 2>/dev/null
    if [[ -n "${consumer}" ]]; then
        (cd "${APP}" && "${FP}" php-cli bin/console messenger:stop-workers --quiet)
        for _ in {1..30}; do
            kill -0 "${consumer}" 2>/dev/null || break
            sleep 1
        done
        kill -KILL "${consumer}" 2>/dev/null
    fi

    [[ -n "${SERVER_PID}" ]] && wait "${SERVER_PID}"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# -- Arrancar servidor ----------------------------------------------------------
cd "${ROOT}"
echo ""
echo "  ÁTICA Calidad disponible en → http://localhost:${PORT}"
echo "  Pulsa Ctrl+C para detener."
echo ""
# En segundo plano y con wait: así bash atiende las señales al momento y no cuando el servidor termine.
"${FP}" run --config Caddyfile &
SERVER_PID=$!
wait "${SERVER_PID}"
