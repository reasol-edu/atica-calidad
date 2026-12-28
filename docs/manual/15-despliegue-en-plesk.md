# Anexo: Despliegue en Plesk

Guía para centros que ya disponen de un **VPS o servidor dedicado gestionado con Plesk**. El stack
es PHP-FPM + MySQL + Apache/Nginx estándar: no requiere Docker ni FrankenPHP. Se requiere
**acceso SSH** a la suscripción.

Este anexo complementa al capítulo
[Instalación y puesta en marcha](01-instalacion-y-puesta-en-marcha.md),
donde están la referencia de variables de entorno y la de los comandos de consola.

## Requisitos previos

- **PHP 8.4** en modo **PHP-FPM** con las siguientes extensiones activas:
  `ctype`, `curl`, `dom`, `gd`, `iconv`, `intl`, `libxml`, `mbstring`, `pdo_mysql`, `xml`, `zip`, `opcache`
- **MySQL 8.0+** o **MariaDB 10.6+** (o PostgreSQL 12+ si el servidor lo ofrece; ver la nota del
  [apartado 4](#4-variables-de-entorno))
- **Composer** (disponible en la mayoría de servidores Plesk vía SSH; compruébalo con `composer --version`)
- Acceso SSH a la suscripción

## 1. Obtener los archivos

!!! tip "Usa Git para facilitar las actualizaciones"
    Clona el repositorio en un directorio **fuera de `httpdocs/`** (por ejemplo `~/apps/atica-calidad/`):

    ```bash
    git clone https://github.com/reasol-edu/atica-calidad.git ~/apps/atica-calidad
    ```

    Así, actualizar a una nueva versión se reduce a un `git pull` y tres comandos.

Si prefieres no usar Git, descarga el código fuente desde la
[página de Releases](https://github.com/reasol-edu/atica-calidad/releases) en **Assets → Source code (zip)**
y descomprímelo en el servidor.

## 2. Configurar el dominio en Plesk

En el panel de Plesk, ve a **Dominios → [tu dominio] → Configuración de alojamiento web** y cambia el
campo **«Directorio raíz del documento»** para que apunte a la carpeta `public/` del proyecto:

```
/var/www/vhosts/tudominio.es/apps/atica-calidad/public
```

(Ajusta la ruta según donde hayas colocado los archivos.)

## 3. Configurar PHP 8.4 en Plesk

En la sección **PHP** del dominio:

1. Selecciona la versión **8.4** y el modo **FPM**.
2. En **«Configuración adicional del manejador PHP»** añade o ajusta:

   ```ini
   memory_limit = 256M
   max_execution_time = 60
   ```

3. Activa las extensiones necesarias si aparecen desactivadas en la lista.

## 4. Variables de entorno

Crea el fichero `.env.local` en la raíz del proyecto con los valores mínimos obligatorios:

```bash
APP_ENV=prod
APP_SECRET=pon_aqui_64_caracteres_hexadecimales_aleatorios
DATABASE_URL="mysql://usuario:contraseña@localhost:3306/nombre_bd?serverVersion=8.0&charset=utf8mb4"
MIGRATIONS_PATH=migrations/mysql
DEFAULT_URI=https://tudominio.es
```

!!! tip "Generar APP_SECRET"
    Ejecuta este comando en el servidor y copia el resultado:

    ```bash
    php -r "echo bin2hex(random_bytes(32));"
    ```

El resto de variables (correo, autenticación externa, registro de actividad…) son opcionales;
consulta la
[referencia de variables de entorno](01-instalacion-y-puesta-en-marcha.md#variables-de-entorno-opcionales)
del capítulo de instalación.

!!! note "PostgreSQL como alternativa"
    Si el servidor dispone de PostgreSQL en lugar de MySQL, cambia `DATABASE_URL` al formato:

    ```
    postgresql://usuario:contraseña@localhost:5432/nombre_bd?serverVersion=16&charset=utf8
    ```

    y ajusta también `MIGRATIONS_PATH=migrations/postgresql`.

## 5. Instalar dependencias y compilar los assets

```bash
cd ~/apps/atica-calidad
composer install --no-dev --optimize-autoloader
```

`composer install --no-dev` **compila también el CSS y los assets** al terminar: ejecuta él mismo
`tailwind:build --minify` y `asset-map:compile` (solo en producción, es decir, con `--no-dev`; en
desarrollo no los toca). No hay que lanzarlos a mano.

!!! note "Por qué hace falta compilar los assets"
    Los archivos CSS y JS generados no se incluyen en el repositorio. `tailwind:build` genera el CSS
    a partir de las plantillas (sin necesidad de Node.js) y `asset-map:compile` copia y versiona
    todos los assets en `public/assets/`. Un CSS sin recompilar deja sin estilo las pantallas nuevas
    de cada versión: por eso se hace en cada `composer install`.

!!! warning "Si la compilación automática falla"
    Si el servidor no tiene salida a internet para descargar el binario de Tailwind la primera vez, o
    el hosting no permite ejecutar procesos, `composer install` **no se interrumpe**: termina con un
    aviso que empieza por «AVISO: no se pudieron compilar los assets» y repite estas dos órdenes, que
    hay que ejecutar a mano antes de usar la aplicación:

    ```bash
    php bin/console tailwind:build --minify --env=prod
    php bin/console asset-map:compile --env=prod
    ```

    Para saltarse la compilación automática (por ejemplo, si compilas en otra máquina y subes
    `public/assets/`), define `ATICA_SKIP_ASSET_BUILD=1` al ejecutar Composer.

## 6. Crear la base de datos y configurar la aplicación

1. Crea la base de datos y el usuario desde el panel de Plesk (**Bases de datos**).
2. Ajusta el usuario y la contraseña en `DATABASE_URL` del `.env.local`.
3. Por SSH, ejecuta:

```bash
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:setup --no-interaction
```

`app:setup` crea únicamente el usuario `admin`, sin ningún centro educativo: tras iniciar sesión,
la pantalla de selección de centro ofrece un enlace directo para dar de alta el centro real desde
**Administración → Centros educativos → Nuevo centro** (ver
[Comandos de consola](01-instalacion-y-puesta-en-marcha.md#appsetup)).

!!! danger "Cambia la contraseña por defecto"
    `app:setup` crea el usuario `admin` con contraseña `admin`, con el cambio de contraseña
    obligatorio en el primer inicio de sesión: la cuenta queda confinada a la pantalla de cambio de
    contraseña hasta que se establece una nueva. Si has usado `--no-force-password-change`, cambia la
    contraseña manualmente en **Mi perfil → Cambiar contraseña** antes de que nadie más acceda.

## 7. Correos y tareas programadas (worker vía cron)

Los correos automáticos y las tareas programadas (copia de seguridad nocturna, limpieza del registro
de actividad y de la papelera, indexado de los documentos subidos, recordatorios y resúmenes de
revisión por correo) los procesa un *worker* de Symfony Messenger. Sin él la aplicación funciona,
pero **no se envían emails ni se ejecutan las tareas programadas**.

Ve a **Tareas programadas** en el panel de Plesk y crea una tarea con periodicidad **cada hora**:

```
/usr/bin/php /ruta/absoluta/a/atica-calidad/bin/console messenger:consume async scheduler_default --time-limit=3540 --memory-limit=128M
```

El parámetro `--time-limit=3540` (59 minutos) hace que el proceso termine antes de que arranque la
siguiente ejecución, evitando solapamientos.

El transporte `async` lleva los correos pendientes y `scheduler_default` gestiona las tareas
programadas. Consulta
[Correos en cola (Messenger)](10-administrar-la-plataforma.md#correos-en-cola-messenger)
para los comandos de diagnóstico de la cola.

## 8. HTTPS y dominio definitivo

Activa **Let's Encrypt** desde la sección **SSL/TLS** del dominio en Plesk. Una vez habilitado el
certificado, actualiza `DEFAULT_URI` en `.env.local`:

```bash
DEFAULT_URI=https://tudominio.es
```

Y limpia la caché para que Symfony la regenere con la URL nueva:

```bash
php bin/console cache:clear
```

## Actualizar a una nueva versión

1. Descarga o actualiza los archivos (con Git: `git pull`).
2. Instala las dependencias actualizadas (esto **recompila también el CSS y los assets**, ver el paso 5
   de la instalación; no hace falta lanzar `tailwind:build` ni `asset-map:compile`):
   ```bash
   composer install --no-dev --optimize-autoloader
   ```
3. Aplica las migraciones de base de datos:
   ```bash
   php bin/console doctrine:migrations:migrate --no-interaction
   ```
4. Regenera la caché:
   ```bash
   rm -rf var/cache/prod
   php bin/console cache:warmup --env=prod --no-debug
   ```

!!! tip "Las migraciones son seguras de re-ejecutar"
    Si una versión no incluye cambios de esquema, `doctrine:migrations:migrate` termina en segundos
    sin modificar nada. Puedes ejecutarlo en cada actualización sin riesgo.

## Copias de seguridad

Guarda periódicamente un volcado de la base de datos:

```bash
mysqldump -u usuario -p nombre_bd > backup-$(date +%Y%m%d).sql
```

Consulta
[Copias de seguridad](10-administrar-la-plataforma.md#copias-de-seguridad)
para más contexto sobre protección de datos y política de conservación.
