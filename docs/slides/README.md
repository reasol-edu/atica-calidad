# Presentación de ÁTICA Calidad

Presentación de ÁTICA Calidad, escrita en [Marp](https://marp.app) (Markdown → diapositivas): qué es,
quién es quién y un recorrido por lo que hace (centro, Responsabilidades, árbol documental,
actividades, modelos de documento, informes, mejora continua y administración de la plataforma).
Se actualiza cuando cambian las funciones o las pantallas (ver `skills/release.md`).

## Ficheros

- `atica-calidad.md` — fuente de las diapositivas (Marp).
- `img/` — capturas incrustadas en la presentación, cada una en su propia diapositiva (clase
  `captura`). Son copias de capturas del manual (`docs/manual/img/`), así que se actualizan al
  [regenerar las del manual](../manual/README.md#regenerar-las-capturas):

  | Imagen | Es la del manual |
  |---|---|
  | `arbol-documental.png` | `arbol-carpeta-contenido.png` |
  | `actividades.png` | `actividades-mias.png` |
  | `informes.png` | `informes-indice.png`, recortada a 1360×900 (`magick … -crop 1360x900+0+0`) |
  | `modelos.png` | `tutorial-revision-rellenar.png` |
  | `informe-departamento.png` | `tutorial-informe-rellenar.png` |
  | `mejora-continua.png` | `mejora-tablero.png` |
  | `plataforma.png` | `plataforma-panel.png` |
  | `tema-oscuro.png` | `tema-oscuro.png` |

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
