# Anexo: Instalación y puesta en marcha

Este capítulo es para quien va a instalar ÁTICA Calidad o mantener el servidor donde se ejecuta. Si
tu centro ya tiene la aplicación en marcha, puedes saltártelo por completo.

## Requisitos

- PHP 8.4 o superior, con las extensiones `ctype`, `curl`, `dom`, `gd`, `iconv`, `libxml` y `zip`.
- Una base de datos: PostgreSQL, MySQL/MariaDB o SQLite.
- Opcionalmente, Docker y Docker Compose para el despliegue en contenedores.

## Despliegue con Docker

`compose.yaml` levanta la aplicación (servidor [FrankenPHP](https://frankenphp.dev)), el worker
(tareas programadas) y la base de datos. Copia `.env.example` a `.env.local`, ajusta al menos
`APP_SECRET` y `DB_PASSWORD`, y arranca con:

```bash
docker compose up -d
```

`DB_PASSWORD` es obligatoria: no hay contraseña por defecto, y el contenedor se niega a arrancar si
`APP_SECRET` o la contraseña conservan el valor de ejemplo de `.env.example`. Genera valores propios
con `php -r 'echo bin2hex(random_bytes(32));'` (solo letras y números, para que valgan tal cual en la
dirección de conexión).

### Datos persistentes

El volumen `/data` dentro del contenedor contiene la base de datos (si usas SQLite) y los ficheros
subidos. Haz copia de seguridad de ese volumen con regularidad — ver
[Copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad).

### Arranque automático al reiniciar el servidor

Con Docker Compose y `restart: unless-stopped` (ya configurado en `compose.yaml`), los contenedores
se recuperan solos tras un reinicio del servidor siempre que el propio Docker esté configurado para
arrancar al inicio del sistema (`systemctl enable docker`).

## Despliegue en Plesk

Ver el anexo [Despliegue en Plesk](15-despliegue-en-plesk.md) para instalar la aplicación en un
servidor gestionado con Plesk (PHP-FPM, sin Docker).

## Despliegue en Ubuntu Server 26.04

El binario nativo con systemd en un VPS o servidor dedicado se instala con el script de abajo, o paso
a paso con el anexo [Instalación manual en Ubuntu Server](16-ubuntu-instalacion-manual.md); la
actualización se puede dejar [automatizada](17-despliegue-continuo.md).

El script `dist/install-ubuntu.sh` pregunta **cómo se accederá a la plataforma** y ofrece tres
modos:

1. **HTTPS directo** — FrankenPHP obtiene el certificado TLS solo (Let's Encrypt); necesita el
   dominio apuntando al servidor y los puertos 80/443 abiertos.
2. **Detrás de un proxy inverso propio** (nginx, Apache, HAProxy, Traefik, un balanceador…) —
   FrankenPHP sirve HTTP plano en un puerto local, sin Let's Encrypt; el TLS lo termina el proxy.
   El script pregunta el puerto y la IP del proxy, que guarda en `SYMFONY_TRUSTED_PROXIES` para
   registrar la IP real del usuario. Ver
   [Variante: detrás de un proxy inverso](16-ubuntu-instalacion-manual.md#5b-variante-detras-de-un-proxy-inverso).
3. **[Cloudflare Tunnel](18-cloudflare-tunnel.md)** — exposición sin abrir puertos,
   para servidores detrás de un NAT o cortafuegos. La red tiene que dejar
   [salir por el puerto 7844](18-cloudflare-tunnel.md#salida-7844).

### Instalación con un solo comando {#instalacion-remota}

En un Ubuntu Server 26.04 recién instalado, con acceso por SSH y un usuario con `sudo`, la
instalación se descarga y se lanza directamente desde GitHub. Hace falta **`curl` instalado antes**:
es lo que descarga el script, y algunas instalaciones mínimas de Ubuntu Server no lo traen.

```bash
sudo apt-get update && sudo apt-get install -y curl
curl -fsSL https://raw.githubusercontent.com/reasol-edu/atica-calidad/main/dist/install-ubuntu.sh | sudo bash
```

El script es interactivo (aunque se reciba por una tubería, las preguntas se leen del teclado):
pide el **nombre de dominio**, la **contraseña de la base de datos** (mínimo 12 caracteres, sin
comillas ni `\`, `$` o `` ` ``), el **correo remitente** y el **modo de acceso** descrito arriba, y
antes de empezar pide confirmación. Después instala PostgreSQL, el cortafuegos (UFW), el usuario
del sistema `aticacalidad`, la última versión publicada en GitHub Releases (comprobando su suma
SHA256), la configuración (`.env.local`) y los servicios `atica-calidad` y `atica-calidad-worker`,
que arrancan solos con el servidor. Requisitos: acceso a Internet, ejecutarlo como root (con
`sudo`) y, para el modo HTTPS directo, el dominio ya apuntando al servidor con los puertos 80 y 443
abiertos.

Si prefieres **leer el script antes de ejecutarlo** (recomendable en un servidor de producción),
descárgalo, revísalo y lánzalo:

```bash
curl -fsSL -o install-ubuntu.sh https://raw.githubusercontent.com/reasol-edu/atica-calidad/main/dist/install-ubuntu.sh
less install-ubuntu.sh
sudo bash install-ubuntu.sh
```

Para instalarlo **paso a paso**, sin el script, está el
anexo [Instalación manual en Ubuntu Server](16-ubuntu-instalacion-manual.md).
Al terminar, la plataforma se actualiza con el comando de [Actualizar a la última
versión](#actualizar).

## Actualizar a la última versión publicada {#actualizar}

Cada versión se anuncia con sus cambios en el
[registro de cambios](https://github.com/reasol-edu/atica-calidad/blob/main/CHANGELOG.md). Antes de
actualizar, revisa si incluye algún cambio que requiera **intervención manual** (poco frecuente,
siempre indicado de forma explícita) y **haz una copia de seguridad** de la base de datos y de
`.env.local` (ver [Copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad)). Las
migraciones de base de datos son seguras de re-ejecutar: si la versión no cambia el esquema,
`doctrine:migrations:migrate` termina en segundos sin tocar nada.

### Docker

Con el `compose.yaml` del repositorio, que compila la imagen en el propio servidor:

```bash
git pull
docker compose up -d --build
```

Si has cambiado la imagen por la publicada `reasoledu/atica-calidad` en lugar de compilarla:

```bash
docker compose pull
docker compose up -d
```

En ambos casos, el contenedor `app` aplica las migraciones pendientes y regenera la caché al
arrancar. El directorio `./data` (base de datos si usas SQLite, ficheros subidos, secreto) no forma
parte de la imagen y se conserva intacto.

#### Si instalaste sin definir `DB_PASSWORD` (versiones anteriores a la 1.19)

Hasta la 1.18, si no definías `DB_PASSWORD` se usaba la contraseña `changeme`. Desde la 1.19 la
variable es obligatoria, y hay un detalle que importa: PostgreSQL **solo lee** esa contraseña la
primera vez que crea `./data/postgres`. Si instalaste con la de por defecto, `changeme` es la que
tiene guardada tu base de datos, y poner una nueva en `.env.local` sin más hace que la aplicación no
pueda conectarse. Hay que cambiarla dentro de la base de datos primero, con la aplicación parada:

```bash
# 1. Arranca solo la base de datos con la contraseña que tiene guardada (la antigua).
DB_PASSWORD=changeme docker compose up -d database

# 2. Cámbiala dentro de PostgreSQL (genera una con: php -r 'echo bin2hex(random_bytes(32));').
DB_PASSWORD=changeme docker compose exec database \
  psql -U atica -d atica -c "ALTER USER atica WITH PASSWORD 'LA_NUEVA'"

# 3. Guarda la nueva en .env.local (DB_PASSWORD=LA_NUEVA) y arranca todo.
docker compose up -d
```

El paso 3 no puede hacerse antes: con `changeme` en `.env.local` el contenedor `app` se niega a
arrancar a propósito. Si no estás seguro de qué contraseña usa tu instalación, haz antes una
[copia de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad).

### Plesk

Ver [Actualizar a una nueva versión](15-despliegue-en-plesk.md#actualizar-a-una-nueva-version) en el
anexo de Plesk. En resumen: `git pull`, `composer install --no-dev --optimize-autoloader` (que
recompila solo el CSS y los assets), `doctrine:migrations:migrate` y regenerar la caché de `prod`.

### Ubuntu Server (binario nativo)

El repositorio incluye `dist/update-ubuntu.sh`, que compara la versión instalada con la última
publicada en GitHub Releases y, si difieren, para los servicios, descarga y extrae el paquete
nuevo (sin tocar `data/` ni `.env.local`) y los vuelve a arrancar. Si ya está en la última versión
no hace nada. Para una actualización puntual, ejecútalo directamente desde GitHub:

```bash
curl -fsSL https://github.com/reasol-edu/atica-calidad/releases/latest/download/update-ubuntu.sh | sudo bash
```

Añade `--force` para reinstalar aunque la versión parezca la misma (p. ej. tras mover una etiqueta
a otro commit):

```bash
curl -fsSL https://github.com/reasol-edu/atica-calidad/releases/latest/download/update-ubuntu.sh | sudo bash -s -- --force
```

Para dejarlo **automatizado** (con un temporizador del propio servidor), ver el anexo
[Despliegue continuo en Ubuntu Server](17-despliegue-continuo.md).

## Variables de entorno {#variables-de-entorno-opcionales}

Todas las variables admitidas están documentadas, con su valor por defecto, en `.env.example` en la
raíz del repositorio. Las más habituales:

| Variable | Para qué sirve |
| --- | --- |
| `DATABASE_URL` | Cadena de conexión a la base de datos. |
| `MAILER_DSN` | Transporte de correo saliente (por defecto, descarta los correos). |
| `APP_TIMEZONE` | Zona horaria de la aplicación: la hora que ve cada persona y la de «hoy», los plazos y los avisos. PHP ignora la zona del servidor, así que se indica aquí. Las fechas con hora se guardan siempre en UTC. Por defecto, `Europe/Madrid` (Canarias: `Atlantic/Canary`). |
| `APP_MANUAL_URL` | Dirección del manual que abre el enlace [Ayuda](index.md#ayuda) de cada pantalla. Por defecto, la web pública del manual. Si los equipos del centro no tienen salida a Internet, publica una copia en un servidor de la red (el fichero `atica-calidad-manual-web-*.zip` de cada versión) y pon aquí su dirección. Vacía (`APP_MANUAL_URL=`), el enlace no se muestra. |
| `APP_BACKUP_DIR` | Carpeta de las [copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad) guardadas en el servidor. Por defecto, `var/backups` (en Docker, dentro del volumen `data/var`; en el ejecutable nativo, `data/backups`). |
| `APP_OCR_TESSERACT` / `APP_OCR_PDFTOPPM` / `APP_OCR_PDFINFO` | Ruta completa de las herramientas del [OCR opcional](10-administrar-la-plataforma.md#ocr-documentos-escaneados), solo si no están en el `PATH` (típico en Windows). |
| `APP_EXTERNAL_ENABLED` / `APP_EXTERNAL_URL` | Autenticación externa del profesorado (iSéneca). |
| `SYMFONY_TRUSTED_PROXIES` | IPs de proxies de confianza, si la app va detrás de uno. |

## Desarrollo local

```bash
# 1. Clona el repositorio y copia el entorno
cp .env.example .env.local

# 2. Edita .env.local y rellena APP_SECRET con un valor aleatorio
php -r 'echo bin2hex(random_bytes(32));'

# 3. Instala las dependencias
composer install

# 4. Levanta la base de datos e inicialízala
make dev
make migrate
make setup

# 5. Arranca el servidor de desarrollo (si no usas "make dev")
symfony serve
```

## Comandos de consola

### app:setup

Inicializa la aplicación con un usuario administrador (`admin` / `admin`, con cambio de contraseña
forzado en el primer acceso) si la base de datos está vacía. Es seguro ejecutarlo varias veces: si
ya hay datos, no hace nada.

```bash
php bin/console app:setup
```

### app:create-educational-centre

Crea un nuevo centro educativo con su primer curso académico, junto con las tres raíces por
defecto de Responsabilidades → Catálogo del centro (Departamento, Grupo, Materia — ver
[Administrar la plataforma](10-administrar-la-plataforma.md#centros-educativos)).

```bash
php bin/console app:create-educational-centre <código> <nombre> <localidad>
```

### app:create-admin {#app-create-admin}

Crea una cuenta de docente con privilegios de administrador global.

```bash
php bin/console app:create-admin <usuario> <contraseña>
```

### app:backup

Crea una copia de seguridad completa de la base de datos en un único fichero ZIP. Sin argumento la
deja en `var/backups/`; también acepta una carpeta de destino o la ruta de un `.zip`. Con
`--password=…` (o `--password` sin valor, que la pide por consola) el ZIP se cifra con AES-256. Ver
[Administrar la plataforma → Copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad).

```bash
php bin/console app:backup [carpeta-o-fichero.zip] [--password[=CONTRASEÑA]]
```

### app:restore

Restaura una copia creada con `app:backup`, **reemplazando todos los datos actuales**. Pide
confirmación (salvo `--force`). Una copia de una versión anterior se actualiza sola al esquema actual;
si es de una versión más reciente que la instalada, se niega (salvo `--force`). Pone la
aplicación en «Restaurando…» mientras dura y cierra las sesiones al terminar;
`--unlock` quita un bloqueo atascado. También se puede hacer desde el panel de administración. En
PostgreSQL necesita un rol con privilegios. Ver
[Administrar la plataforma → Copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad).

```bash
php bin/console app:restore <copia.zip> [--password[=CONTRASEÑA]] [--force]
```
