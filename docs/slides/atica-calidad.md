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
  section img { display: block; max-width: 100%; max-height: 280px; margin: 12px auto 0; border: 1px solid #c7d8bc; border-radius: 6px; box-shadow: 0 1px 3px rgb(0 0 0 / 0.12); }
---

# ÁTICA Calidad

## Gestión documental de apoyo al sistema de gestión de la calidad

---

## ¿Qué es ÁTICA Calidad?

Una aplicación web para organizar la documentación, los plazos y los responsables del **sistema de
gestión de la calidad (SGC)** de un centro educativo, en un solo lugar y con acceso diferenciado
por docente y por centro.

- **Multi-centro**: un mismo servidor puede alojar varios centros con datos separados.
- Acceso con usuario y contraseña propios, o mediante autenticación externa (iSéneca), y, si se
  activa, un segundo paso con un código del móvil.

---

## Estado del proyecto

La base técnica, el acceso, la administración del centro, el calendario, Responsabilidades, el
**árbol documental** —el contenido central del SGC— y **Actividades**, con sus avisos por correo,
ya están construidos. La aplicación se irá ampliando a partir de aquí (empezando por Informes).

---

# Quién es quién

---

## Docente

Accede a la aplicación con su usuario y consulta el **calendario** del centro.

## Responsable de calidad / Auditor/a interno/a

Perfiles asignables a docentes concretos, con acceso completo al árbol documental del centro para
coordinar y auditar su sistema de gestión de la calidad. El responsable de calidad, además,
gestiona **Responsabilidades** (siguiente sección).

---

## Equipo directivo / Administración del centro

Configura el centro educativo: cursos académicos, docentes, días no lectivos, perfiles y ajustes.
También gestiona Responsabilidades.

## Administración de la plataforma

Mantiene el servidor y gestiona todos los centros alojados en él.

---

# El calendario

---

## Navegación y eventos

El calendario muestra los días lectivos del curso académico, con los festivos y días no lectivos
marcados. El equipo directivo puede programar **eventos** de centro, generales o restringidos a
perfiles o subperfiles concretos de Responsabilidades. El detalle de cada día muestra también las
**actividades** del docente cuyo plazo vence esa fecha.

---

# Centro educativo

---

## Preparar el curso académico

- **Cursos académicos** — crear y activar el curso.
- **Docentes del centro** — altas manuales o importación desde Séneca.
- **Días no lectivos** — importables desde el calendario escolar oficial o desde Séneca.
- **Perfiles** — responsable de calidad y auditor/a interno/a del centro.
- **Registro de avisos por correo** y **ajustes del centro**.

---

## Integridad y seguridad (opcionales)

- **Integridad de los documentos** — cada revisión que entra en vigor queda sellada y encadenada a
  la anterior: se puede demostrar ante una auditoría que lo aprobado no se ha alterado después. Con
  un sello de tiempo RFC 3161 opcional.
- **Verificación en dos pasos** — un código del móvil además de la contraseña: opcional para todos
  u obligatoria para los administradores.
- Las dos vienen **desactivadas**: cada centro decide si las usa.

---

# Responsabilidades

---

## Catálogo del centro

Las listas propias del centro, jerarquías de nombres, con la profundidad que se necesite:

```
Grupo → 1º ESO A, 1º ESO B, 2º DAW...
Enseñanza → Formación Profesional → DAW → 1º DAW, 2º DAW
```

El Catálogo del centro muestra solo las **listas**; cada una se gestiona en **su propia
pantalla**, y se pueden **mover elementos de una lista a otra** (con aviso si cambian los perfiles
que les corresponden).

Cada lista se asocia a **otras listas** (Materia con Departamento y Evaluación) y cada elemento a
**elementos de ellas** (su departamento, sus evaluaciones); quién entrega lo decide cada actividad.
Un elemento tiene también **docentes asociados** (quien imparte esa materia en ese grupo); todo se
acumula a lo largo de la rama. Los grupos y las materias
se importan desde Séneca (por grupo o por materia), con sus docentes. Los elementos inactivos o en
uso no se pierden ni se pueden borrar por accidente.

---

## Perfiles específicos → subperfiles

Cada centro crea sus propias responsabilidades (tutorías, jefaturas...) y les asigna docentes,
directamente o **asociadas a una lista**: entonces cada hoja genera un subperfil automático.

- «Tutor/a» + lista «Grupo» → *Tutor/a 1º ESO A*, *Tutor/a 1º ESO B*...
- «Coordinador/a de FFEOE» + «Formación Profesional» → *… 1º DAM*, *… 2º DAM*, *… 1º DAW*, *… 2º DAW*

Estos mismos perfiles y subperfiles también sirven para restringir eventos del calendario a quien
corresponda.

---

## Asignar perfiles

Vista transversal sobre las asignaciones ya hechas, por perfil o por docente, con aviso de
docentes fuera del curso activo y borrado masivo de esas asignaciones.

---

# Árbol documental

---

## Secciones, carpetas, documentos y revisiones

- **Secciones** — la estructura del árbol (como el índice de una carpeta física), restringible por
  perfil de Responsabilidades. Se editan en la pestaña **Editar árbol**.
- **Carpetas** — dentro de cada sección, con cuatro listas de perfiles independientes: quién la
  **gestiona**, quién puede **subir**, a quién se le **muestra** y quién da el **visto bueno**.
- **Documentos y revisiones** — cada documento guarda su historial completo de versiones; si la
  carpeta lo exige, una revisión nueva queda **pendiente** hasta que se aprueba o se rechaza.

![](img/arbol-documental.png)

---

## Búsqueda

Tres formas de buscar según el contexto —global sobre todo el árbol, local dentro de una sección, o la paleta de comandos (**⌘K**) desde cualquier pantalla— con resultados resaltados y acceso directo a la sección, carpeta o documento que coincide.

---

# Actividades

---

## Plazos y entregas, por categoría

- Categorías propias del centro — misma idea que las secciones del árbol documental.
  Se editan en **Actividades → Editar categorías**.
- Fecha límite (día y mes, se repite cada curso) y, opcionalmente, una **carpeta**
  vinculada: entonces se completa **entregando un documento** (mismo flujo de
  aprobar/rechazar); sin carpeta, se completa a mano.
- Sin carpeta, puede restringirse a uno o varios perfiles/subperfiles: solo es
  pendiente para quien los tenga.
- **Una entrega por** materia y evaluación (o departamento y trimestre…): una sola
  actividad para todo el curso, con las fechas de cada evaluación.
- **Mis actividades** resume lo pendiente y lo vencido; el panel principal y el
  calendario avisan también de los próximos plazos.

![](img/actividades.png)

---

## Avisos por correo

Documento pendiente de revisar, aceptado o rechazado, y actividad pendiente de
completar: cada uno, configurable en **desactivado**, **individual** (al instante)
o **resumen diario** — a nivel global, de centro o personal.

---

# En resumen

---

## Una base sólida para construir encima

ÁTICA Calidad parte de una infraestructura ya probada (Symfony, multi-centro, autenticación,
generación de PDF, sistema de ajustes) para poder centrar el desarrollo en lo específico de la
gestión documental de la calidad, sin reconstruir esa base desde cero.

**Gracias por tu tiempo.**
