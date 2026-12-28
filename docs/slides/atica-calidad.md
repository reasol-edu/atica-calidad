---
marp: true
title: ÁTICA Calidad — Presentación
author: ÁTICA Calidad
lang: es
paginate: true
header: 'ÁTICA Calidad'
footer: 'v{{VERSION}} ({{PUB_DATE}}) · ÁTICA Calidad'
style: |
  :root {
    --nx-ink: #1a2415;
    --nx-accent: #46603d;
    --nx-accent-soft: #f3f6f0;
    --nx-muted: #6b7280;
  }
  section {
    font-family: -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    font-size: 26px;
    color: var(--nx-ink);
    padding: 56px 64px;
  }
  h1 { color: var(--nx-ink); font-size: 52px; }
  h2 { color: var(--nx-accent); font-size: 38px; border-bottom: 2px solid #c7d8bc; padding-bottom: 8px; }
  h3 { color: var(--nx-ink); font-size: 28px; }
  strong { color: var(--nx-accent); }
  table { font-size: 20px; }
  th { background: var(--nx-accent); color: #fff; }
  tr:nth-child(even) { background: var(--nx-accent-soft); }
  code { background: var(--nx-accent-soft); color: var(--nx-ink); }
  header { color: var(--nx-muted); font-size: 16px; }
  section.captura img { max-height: 470px; margin-top: 4px; }
  section img { display: block; max-width: 100%; max-height: 280px; margin: 12px auto 0; border: 1px solid #c7d8bc; border-radius: 6px; box-shadow: 0 1px 3px rgb(0 0 0 / 0.12); }
---

# ÁTICA Calidad

## Gestión documental de apoyo al sistema de gestión de la calidad

---

## ¿Qué es ÁTICA Calidad?

Una aplicación web para organizar la documentación, los plazos y los responsables del **sistema de gestión de la calidad (SGC)** de un centro educativo, y para **gestionar la mejora continua** con los propios documentos, en un solo lugar y con acceso diferenciado por docente y por centro.

- **Multi-centro**: un mismo servidor puede alojar varios centros con datos separados.
- Acceso con usuario y contraseña propios, o mediante autenticación externa (iSéneca), y, si se activa, un segundo paso con un código del móvil.
- **Instalable como app** en el móvil y con búsqueda desde cualquier pantalla (**⌘K**).
- **Fácil de empezar**: el Inicio reúne en una lista todo lo pendiente, y **Ayuda** abre el capítulo del manual de cada pantalla.
- **Accesible y a tu gusto**: tema claro, oscuro o el del dispositivo, con colores que cumplen el nivel **AA de WCAG 2.1**.

---

## Estado del proyecto

La aplicación cubre ya el ciclo completo de un SGC: los **documentos** con sus revisiones y aprobaciones, las **actividades** con plazos y entregas, los **modelos de documento** que se rellenan en línea, los **informes** para auditar, la **mejora continua** (incidencias, plan de mejora, indicadores, auditorías y revisión por la dirección) y la **administración del centro y de la plataforma**, con copias de seguridad y avisos por correo.

---

# Quién es quién

---

## Docente

Entrega las **actividades** que le tocan, rellena los **documentos** que se le piden, comunica **incidencias** y consulta el calendario y «Documentos».

## Responsable de calidad / Auditor/a interno/a

Perfiles asignables a docentes concretos, con acceso completo a los documentos del centro para coordinar y auditar su sistema de gestión de la calidad. El responsable de calidad, además, gestiona **Responsabilidades**, los **modelos de documento** y la **mejora continua**.

---

## Equipo directivo / Administración del centro

Configura el centro educativo: cursos académicos, docentes, días no lectivos, perfiles y ajustes. También gestiona Responsabilidades, y prepara cada **curso nuevo** paso a paso.

## Administración de la plataforma

Mantiene el servidor y gestiona todos los centros alojados en él: ajustes globales, copias de seguridad, actualizaciones y registro de actividad.

---

# El calendario

---

## Navegación y eventos

El calendario muestra los días lectivos del curso académico, con los festivos y días no lectivos marcados. El equipo directivo puede programar **eventos** de centro, generales o restringidos a perfiles o subperfiles concretos de Responsabilidades. El detalle de cada día muestra también las **actividades** del docente cuyo plazo vence esa fecha.

---

# Centro educativo

---

## Preparar el curso académico

- **Cursos académicos** — crear y activar el curso, y **preparar el nuevo** siguiendo una guía de pasos.
- **Docentes del centro** — altas manuales o importación desde Séneca.
- **Días no lectivos** — importables desde el calendario escolar oficial o desde Séneca.
- **Quién hace qué** — los cargos (responsable de calidad y auditor/a interno/a) y los docentes de cada perfil, en una pantalla.
- **Registro de avisos por correo**, **motivos de rechazo** y **ajustes del centro**.

---

## Integridad y seguridad (opcionales)

- **Integridad de los documentos** — cada revisión que entra en vigor queda sellada y encadenada a la anterior: se puede demostrar ante una auditoría que lo aprobado no se ha alterado después. Con un sello de tiempo RFC 3161 opcional.
- **Verificación en dos pasos** — un código del móvil además de la contraseña: opcional para todos u obligatoria para los administradores.
- Las dos vienen **desactivadas**: la integridad se activa en toda la plataforma o centro a centro; la verificación en dos pasos, en toda la plataforma.

---

# Responsabilidades

---

## Catálogo del centro

Las listas propias del centro, jerarquías de nombres, con la profundidad que se necesite:

```
Grupo → 1º ESO A, 1º ESO B, 2º DAW...
Enseñanza → Formación Profesional → DAW → 1º DAW, 2º DAW
```

Cada lista se gestiona en **su propia pantalla**, se asocia a **otras listas** (Materia con Departamento y Evaluación) y cada elemento a **elementos de ellas** (su departamento, sus evaluaciones); todo se acumula a lo largo de la rama, salvo que un elemento marque **«No heredar»**. Un elemento tiene también **docentes asociados** (quien imparte esa materia en ese grupo). Los grupos y las materias se importan desde Séneca, con sus docentes.

---

## Perfiles específicos → subperfiles

Cada centro crea sus propias responsabilidades (tutorías, jefaturas...) y les asigna docentes, directamente o **asociadas a una lista**: entonces cada hoja genera un subperfil automático.

- «Tutor/a» + lista «Grupo» → *Tutor/a 1º ESO A*, *Tutor/a 1º ESO B*...
- «Coordinador/a de FFEOE» + «Formación Profesional» → *… 1º DAM*, *… 2º DAM*, *… 1º DAW*, *… 2º DAW*

Los mismos perfiles sirven para restringir eventos, carpetas y entregas a quien corresponda, y la vista **Quién hace qué** avisa de docentes fuera del curso activo.

---

# Documentos

---

## Secciones, carpetas, documentos y revisiones

- **Secciones** — la estructura del árbol (como el índice de una carpeta física), restringible por perfil de Responsabilidades.
- **Carpetas** — con cuatro listas de perfiles independientes: quién la **gestiona**, quién puede **subir**, a quién se le **muestra** y quién da el **visto bueno**.
- **Documentos y revisiones** — cada documento guarda su historial completo de versiones; si la carpeta lo exige, una revisión nueva queda **pendiente** hasta que se aprueba o se rechaza.
- **Acuse de lectura**, **papelera** con recuperación y **exportar e importar** la estructura.

---

<!-- _class: captura -->

## Documentos, en pantalla

![](img/arbol-documental.png)

---

## Búsqueda

Tres formas de buscar según el contexto —global sobre todo el árbol, local dentro de una sección, o la paleta de comandos (**⌘K**) desde cualquier pantalla— con resultados resaltados y acceso directo a lo que coincide. También **dentro de los documentos** (PDF, Word, Excel, PowerPoint, LibreOffice y texto) y, con el OCR opcional, en los escaneados.

---

# Actividades

---

## Plazos y entregas, por categoría

- Fecha límite (día y mes, se repite cada curso) y, opcionalmente, una **carpeta** vinculada: entonces se completa **entregando un documento** (mismo flujo de aprobar/rechazar); sin carpeta, se completa a mano. Puede entregarse **rellenando un modelo de documento** en línea.
- **Una entrega por** materia y evaluación (o departamento y trimestre…): una sola actividad para todo el curso, con las fechas de cada evaluación.
- **Cola de revisión**, revisión de varias entregas a la vez, **seguimiento** y **recordatorios** a quien no ha entregado, **edición en bloque** e **historial de cambios**.
- **Mis actividades** resume lo pendiente y lo vencido; el Inicio y el calendario avisan también de los próximos plazos.

---

<!-- _class: captura -->

## Mis actividades, en pantalla

![](img/actividades.png)

---

# Modelos de documento

---

## Documentos que se rellenan en línea

Un **modelo** define la estructura —secciones, textos, campos y tablas— de las fichas, actas y memorias que el centro repite cada curso. La entrega queda guardada como **PDF** (también Word y LibreOffice) en el árbol.

- **Campos con datos de verdad**: números, fechas, opciones, escalas, adjuntos y valores **calculados**, con **reglas de coherencia** que impiden entregar lo que no cuadra.
- **Tablas** de filas libres, fijas o tomadas de una lista del catálogo, con **totales al pie**.
- **Secciones que se repiten** por las filas de una tabla, por un número o por cada elemento de una lista.
- **Versiones y aprobación**: lo ya entregado no cambia nunca; los datos se pueden explorar y usar en **indicadores**.
- **Formato de página por modelo**: encabezado y pie propios (por defecto, los del centro) y orientación vertical o apaisada.

---

## Documentos enlazados: mide una vez, copia nunca

Una tabla puede **leer las entregas de otra actividad** y traer sus datos, sin copiar nada a mano:

- **La programación didáctica** lista sus unidades con su temporalización; cada unidad se detalla en una **sección que se repite**.
- **La revisión de la programación** trae esas unidades —una fila por unidad, de su mismo módulo y grupo— y el profesorado solo anota las horas impartidas; los porcentajes salen calculados.
- **El informe del departamento** resume las revisiones de todos sus módulos, con medias, sumas y un total ponderado, y una sección por módulo para las dificultades.

Los datos se leen en vivo mientras el documento es un borrador y se **congelan al entregarlo**.

---

<!-- _class: captura -->

## La revisión rellena sola las unidades de la programación

![](img/modelos.png)

---

## El informe del departamento

La jefatura ve una fila por módulo, con el **estado de su revisión** (entregada, sin empezar), puede **recordar** a quien aún no la ha entregado y escribe sus conclusiones sobre datos que ya están en el sistema. Si una revisión cambia después, el informe avisa de que **hay datos más recientes**.

---

<!-- _class: captura -->

## El informe del departamento, con los datos de las revisiones

![](img/informe-departamento.png)

---

# Informes

---

## Para auditar y para decidir

Nueve informes en **PDF** (con la plantilla de membrete del centro) y **Excel**, y los **datos de modelos** en **CSV** y Excel:

- **Listado maestro de documentos**, **revisiones de documentos** y **acuses de lectura**.
- **Estado** y **cumplimiento** de las actividades.
- **No conformidades**, **plan de mejora** y **cuadro de indicadores**.
- **Perfiles y docentes asignados** y **datos de modelos** (los valores de los documentos rellenados, para filtrar y llevar a una hoja de cálculo).

---

<!-- _class: captura -->

## Portada de Informes

![](img/informes.png)

---

# Mejora continua

---

## Del problema a la eficacia

- **Fichas de incidencia y no conformidad** — cualquier docente comunica una incidencia; el equipo la clasifica, analiza las causas, define **acciones** y verifica su eficacia antes de cerrarla.
- **Plan de mejora** — las acciones preventivas y de mejora del curso, con responsable, plazo y estado; las de cada incidencia están en su ficha.
- **Indicadores** — con meta, umbral de alerta y **calendarios de medición**; pueden calcularse solos desde los **documentos rellenados**, y un valor fuera de meta propone una acción.
- **Auditoría interna** — programa del curso, preparación con listas de comprobación, informe y cierre.
- **Revisión por la dirección** — reúne los datos del curso, se anota la reunión y se registran las decisiones.

---

<!-- _class: captura -->

## Mejora continua: el tablero

![](img/mejora-continua.png)

---

# Administración de la plataforma

---

## Un servidor, varios centros

- **Panel de administración**: centros, docentes y ajustes globales con **bloqueo** (el centro no puede cambiar lo que fija la plataforma).
- **Correo** por cola, con tres modos de aviso —**desactivado**, **individual** o **resumen diario**— a nivel global, de centro o personal.
- **Copias de seguridad** cifradas y **restauración** desde el panel o por comandos.
- **Actualización** guiada con aviso opcional de versión nueva, **modo mantenimiento**, **estado del sistema** y **registro de actividad**.
- **Acceder como** otro docente para ver la aplicación tal y como la ve y reproducir lo que cuenta, sin pedirle su contraseña: queda anotado en el registro de actividad y se protege con un formulario con token, no con un enlace.

---

<!-- _class: captura -->

## Panel de administración de la plataforma

![](img/plataforma.png)

---

## Modelos con IA: un formato abierto y documentado

Los modelos se **exportan e importan como JSON**, y el formato está descrito al detalle (en inglés, con ejemplos comprobados) para que **una persona o una IA pueda leerlo y escribirlo**: [especificación del formato (`model-json-format.md`)](https://github.com/reasol-edu/atica-calidad/blob/main/docs/specs/model-json-format.md)

**¿Para qué sirve?**

- **Convertir** los formularios del centro (Word, Excel, PDF, papel) en modelos, sin rehacerlos a mano.
- **Llevar modelos entre centros** y adaptarlos (textos, listas, encabezado, orientación).
- **Entender o auditar** un modelo: pedir a la IA que explique qué recoge y qué calcula.

**¿Cómo?** Pasa a la IA la especificación y el documento de origen, pide el JSON, impórtalo en **Modelos de documento → Importar** y revisa el borrador: nunca se publica solo.

*Consejo: pide **solo el JSON** y que la IA repase el apartado «Problemas» antes de entregarlo.*

---

## Instrucciones de ejemplo (prompts)

**Convertir un documento**
> Lee la especificación adjunta del formato `atica-modelo` y el documento «Revisión.docx». Genera un JSON válido: una sección por apartado, campos con el tipo adecuado, tablas como tablas, porcentajes como campos calculados y orientación apaisada. Genera tú los UUID y no inventes nada.

**Explicar o revisar un modelo**
> Con la especificación adjunta, lee este JSON exportado y dime en lenguaje llano qué pide a quien lo rellena, qué se calcula solo, qué bloquea la entrega y qué mejorarías.

**Adaptar un modelo**
> Toma este JSON y genera otro igual para grado básico: cambia el título y el código, sustituye «módulo» por «ámbito» y deja el encabezado y el pie por defecto.

---

<!-- _class: captura -->

## Tema claro u oscuro

Cada docente elige su **tema** en **Mi perfil → Ajustes**; la plataforma fija el de quien no ha elegido (y puede bloquearlo). Con «Según el dispositivo» sigue la preferencia del sistema. Solo cambian los colores: el PDF y los correos no.

![h:330](img/tema-oscuro.png)

---

# En resumen

---

## Una herramienta para demostrar que se hace lo que se dice

ÁTICA Calidad reúne en un solo sitio los documentos, los plazos, los responsables y la mejora continua del sistema de calidad, y hace que los documentos **se alimenten unos de otros** en vez de copiarse a mano. Funciona hoy en el centro y sigue creciendo con él.

**Gracias por tu tiempo.**
