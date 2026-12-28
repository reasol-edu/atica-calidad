# Manual de usuario

Fuente del manual de usuario de ÁTICA Calidad, escrito en Markdown y publicado en dos formatos: un
PDF descargable y una web navegable. Todos los comandos de esta página se ejecutan desde la raíz
del repositorio con `make`, no directamente desde esta carpeta.

## Ficheros

- `index.md` y `01-*.md` a `25-*.md` — los capítulos del manual. El orden, en la web y en el PDF, es el
  de `nav` en `mkdocs.yml`; el número del fichero no cuenta, y no se cambia porque el botón «Ayuda» y los
  enlaces lo usan. Un capítulo nuevo que no esté en `nav` no sale en el PDF.
  Los capítulos 21 a 24 son las guías rápidas por perfil: **cada una cabe en una página del PDF**
  (sus apartados llevan la clase `{.tarea}`, que los hace más compactos al imprimir).
  Los anexos van en este orden: primero los que sirven a cualquiera (tutorial de modelos y resolución de problemas), luego los
  técnicos (instalación, sus variantes y administrar la plataforma) y el glosario, siempre el último.
  Los capítulos 15 a 18 son las guías de despliegue (Plesk, Ubuntu a mano, despliegue continuo y
  Cloudflare Tunnel), que antes vivían aparte en `docs/despliegue/`. Los enlaces a ficheros del
  repositorio (scripts de `dist/`, `compose.cloudflare.yaml`…) van como URL de GitHub, no relativos.
- `mkdocs.yml` — configuración de MkDocs Material para la versión web (navegación, tema, exclusiones).
- `requirements.txt` — dependencias de Python para generar la web (MkDocs Material y sus plugins).
- `assets/` — hojas de estilo (`theme.css`, `print.css`) compartidas por el PDF y la web.
  En el PDF una captura nunca pasa de 200 mm de alto: si es más larga que ancha (más de 2 a 1), divídela en dos para que se lea. Las de
  un móvil llevan la clase `{.movil}`, y el título de una tabla que ocupe más de una página, `{.tabla-larga}`.
- `img/` — capturas de pantalla y otras imágenes referenciadas desde los capítulos (ver
  [Regenerar las capturas](#regenerar-las-capturas)).
- `atica-calidad-manual.pdf` y `_build.html` — salidas generadas por `make docs-pdf` (ver abajo); no
  se editan a mano.

## Generar el PDF

```bash
make docs-pdf
```

Genera `docs/manual/atica-calidad-manual.pdf` a partir de todos los capítulos, usando
[pandoc](https://pandoc.org) para convertir el Markdown a HTML (fichero intermedio `_build.html`,
en esta misma carpeta para que las rutas relativas a `assets/` e `img/` resuelvan igual que en la
web) y [`pagedjs-cli`](https://pagedjs.org) (vía `npx`, sobre un Chrome/Chromium local) para
maquetar e imprimir ese HTML a PDF con el mismo tema visual que la web.

Requiere tener instalados `pandoc` y Node.js/`npx`; el mensaje de error del propio comando indica
cómo instalar lo que falte. La versión y la fecha que aparecen en la portada se toman
automáticamente de `app.version`/`app.pub_date` en `config/services.yaml` — no hace falta editar el
manual en cada release.

## Generar / previsualizar la web

```bash
make docs-web      # genera docs/manual-site/ (build estático)
make docs-serve     # sirve el manual en http://127.0.0.1:8000 con recarga en caliente
```

Ambos usan [MkDocs Material](https://squidfunk.github.io/mkdocs-material/). Requieren las
dependencias de `requirements.txt`:

```bash
pip install -r docs/manual/requirements.txt
```

`docs-serve` es la forma más rápida de revisar cambios mientras se edita: recarga el navegador
automáticamente al guardar cualquier fichero Markdown.

## Generar ambas salidas

```bash
make docs
```

Equivale a ejecutar `make docs-pdf` seguido de `make docs-web`: genera el PDF y construye la web en
un solo paso, útil antes de publicar una nueva versión.

## Regenerar las capturas

Las capturas de `img/` salen de scripts de Node/[Playwright](https://playwright.dev) en
`scripts/capture-*-shots.mjs`, uno por capítulo o grupo de pantallas: `acceso` (inicio de sesión y
selección de centro), `perfil` (Mi perfil), `actividades`, `arbol`, `calendar`, `centro` (Centro educativo: cursos,
docentes y su importación, días no lectivos, registro de avisos), `sustituciones` (sustituir a un docente: **registra un docente y empieza una sustitución**, así que va después de los de solo lectura y antes de `gestion`), `informes` (portada y PDF; necesita
`pdftoppm`), `plataforma` (administración global y ajustes), `responsabilidades` (listas, perfiles,
asignaciones e importaciones de Séneca; necesita la CLI `sqlite3`), `mejora` (Mejora continua; solo lee, no envía nada), `modelos` (modelos de documento rellenables; **rellena y entrega** un formulario, y necesita `app:load-demo-form-models` y la CLI `sqlite3`), `redactar` (documentos redactados en la aplicación; necesita su propia base con `app:load-demo-writing`, y `pdftoppm`) y `gestion` (preparar el nuevo
curso, papelera y registro de actividad). Se ejecutan contra un servidor local con una **base de
datos desechable** sembrada con los datos de demostración, **nunca contra la real**: `gestion`
elimina una actividad y una entrega para que la papelera tenga contenido, y `responsabilidades`
desactiva un grupo y añade otro para que la previsualización de Séneca tenga de todo.

Qué contiene cada dato de demostración (la lista anidada «Enseñanza», los perfiles con subperfiles
sin docente, el docente que ya no está en el curso, el aviso fallido...) y para qué imagen está,
con el procedimiento completo, está en [`skills/screenshots.md`](https://github.com/reasol-edu/atica-calidad/blob/main/skills/screenshots.md).

```bash
# 1. Base de datos desechable (SQLite) con los datos de demostración
export DATABASE_URL="sqlite:///$PWD/var/capturas.db" MIGRATIONS_PATH=migrations/sqlite
rm -f var/capturas.db
php bin/console doctrine:migrations:migrate -n
php bin/console app:load-demo-data -n
php bin/console app:load-demo-form-models -n   # solo para `capture-modelos-shots.mjs`
php bin/console app:load-demo-module-programs -n   # para `capture-docentes`, `capture-evaluaciones` y el tutorial
php bin/console app:load-demo-evaluations -n       # para `capture-evaluaciones` y el tutorial
php bin/console app:load-demo-tutorial -n          # solo para `capture-tutorial-shots.mjs` (capítulo 19)
# php bin/console app:load-demo-writing -n         # solo para `capture-redactar-shots.mjs`, en otra base, tras load-demo-data
php bin/console app:index-documents   # lee el texto de los PDF de la demo (no hay worker): imprescindible para `arbol-busqueda-contenido`
php bin/console tailwind:build

# 2. Servidor en el puerto 8744 (en otra terminal, con las mismas variables exportadas)
php -d variables_order=EGPCS -S 127.0.0.1:8744 -t public scripts/router-shots.php

# 3. Capturas: responsabilidades después de las de solo lectura, y gestion, la última
node scripts/capture-acceso-shots.mjs
node scripts/capture-perfil-shots.mjs
node scripts/capture-actividades-shots.mjs
node scripts/capture-arbol-shots.mjs
SHOTS_OUT_DIR=docs/manual/img node scripts/capture-calendar-shots.mjs
node scripts/capture-centro-shots.mjs
node scripts/capture-informes-shots.mjs
node scripts/capture-plataforma-shots.mjs
SHOTS_BACKUP_DIR="$APP_BACKUP_DIR" node scripts/capture-copias-shots.mjs   # el servidor y el script con APP_BACKUP_DIR = una carpeta vacía y desechable
node scripts/capture-mejora-shots.mjs
node scripts/capture-responsabilidades-shots.mjs
node scripts/capture-modelos-shots.mjs   # entrega un formulario: después de las de solo lectura
node scripts/capture-evaluaciones-shots.mjs
node scripts/capture-docentes-shots.mjs
node scripts/capture-tutorial-shots.mjs   # abre borradores (no entrega nada): capítulo 19, tutorial de modelos
node scripts/capture-gestion-shots.mjs
```

!!! danger "`-d variables_order=EGPCS` es imprescindible"
    El servidor integrado de PHP no pasa las variables de entorno a `$_SERVER`, así que sin esa
    opción Symfony ignora el `DATABASE_URL` exportado y usa el de `.env.local`: la base de datos
    de desarrollo real.

!!! warning "`-t public` también"
    Sin él, el servidor responde 404 a `/static/logo.svg` y las capturas salen con el logotipo
    roto.

El calendario guarda por defecto en `img/calendario/`; el manual usa `img/`, de ahí la llamada con
`SHOTS_OUT_DIR`. Para volver a capturar, vuelve a sembrar la base de datos (paso 1): los scripts dan
por hecho los datos recién creados.

Con las capturas del manual se actualizan también las de otros documentos:

- **Presentación** (`docs/slides/img/`): siete imágenes que son copias de capturas del manual (la tabla
  está en [`docs/slides/README.md`](../slides/README.md)); después, `make slides`.
- **Fichas** (`docs/cheatsheets/img/`, capturas de móvil): `node scripts/capture-cheatsheet-shots.mjs`,
  con la base recién sembrada (antes de `gestion`).
