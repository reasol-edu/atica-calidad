# Presentación de ÁTICA Calidad

Presentación de ÁTICA Calidad, escrita en [Marp](https://marp.app) (Markdown → diapositivas), en dos partes:

- **La presentación** (15 diapositivas), para contar la aplicación a un claustro o a un equipo directivo: el problema, qué ve
  cada persona al entrar, una historia de principio a fin (se pide una programación, se rellena, se aprueba y alimenta el
  informe), la mejora continua y por dónde empezar.
- **El anexo técnico**, para quien la configura o mantiene el servidor.

Una idea por diapositiva; lo que solo interese a quien administra va al anexo, y el detalle, al manual.
Se actualiza cuando cambian las funciones o las pantallas (ver `skills/release.md`).

## Ficheros

- `atica-calidad.md` — fuente de las diapositivas (Marp).
- `img/` — capturas, cada una en una diapositiva de clase `captura`. No son las del manual: muestran solo la parte de la
  pantalla de la que se habla, para que se lea proyectada. Las genera `scripts/capture-slides-shots.mjs` (su cabecera dice qué
  datos de demostración necesita).

## Generar el PDF

Desde la raíz del repositorio:

```bash
make slides
```

Genera `docs/slides/atica-calidad.pdf`. Requiere **Node.js** (usa `npx @marp-team/marp-cli`, sin
instalación global): `--allow-local-files` incrusta las capturas locales, `--prefer-offline` usa la copia en caché
de marp en vez de consultar el registro de npm cada vez, y `--no-stdin` evita que se quede esperando a leer de la
entrada estándar cuando no es un terminal (CI, scripts: sin esta opción se cuelga).

## Otros formatos

Cambia la extensión de salida al invocar marp-cli directamente:

```bash
npx --yes @marp-team/marp-cli docs/slides/atica-calidad.md --allow-local-files -o docs/slides/atica-calidad.pptx   # PowerPoint
npx --yes @marp-team/marp-cli docs/slides/atica-calidad.md --allow-local-files -o docs/slides/atica-calidad.html   # HTML
```

## Editar y previsualizar

La extensión [Marp for VS Code] ofrece vista previa en vivo.

[Marp for VS Code]: https://marketplace.visualstudio.com/items?itemName=marp-team.marp-vscode
