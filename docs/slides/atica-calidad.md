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
  table { font-size: 24px; }
  th { background: var(--nx-accent); color: #fff; }
  tr:nth-child(even) { background: var(--nx-accent-soft); }
  code { background: var(--nx-accent-soft); color: var(--nx-ink); }
  header { color: var(--nx-muted); font-size: 16px; }
  section.captura { place-content: start; padding-top: 64px; }
  section.captura p { margin: 8px 0; }
  section.captura img { max-height: 445px; margin-top: 14px; }
  section.portada h2 { border-bottom: 0; }
  section.pasos li { margin: 10px 0; }
  section img { display: block; max-width: 100%; max-height: 280px; margin: 12px auto 0; border: 1px solid #c7d8bc; border-radius: 6px; box-shadow: 0 1px 3px rgb(0 0 0 / 0.12); }
---

<!-- _class: portada -->

# ÁTICA Calidad

## Los documentos, los plazos y los responsables de la calidad, en un solo sitio

---

## ¿Te suena?

- El documento bueno está en un correo, en una carpeta compartida o en el ordenador de alguien. **¿Cuál es la última versión?**
- Los plazos se olvidan, y **perseguir a quien falta** es trabajo de una persona.
- Los mismos datos se **copian a mano** de la programación a la revisión, y de la revisión al informe.
- Llega la auditoría y toca **reunirlo todo deprisa**.

---

## Qué hace ÁTICA Calidad

Es una aplicación web para llevar el **sistema de gestión de la calidad** de un centro educativo:

- **Pide** a cada persona lo que le toca, con su plazo.
- **Guarda** cada documento con sus versiones y su aprobación.
- **Aprovecha** los datos ya escritos, sin copiarlos otra vez.
- **Demuestra** ante una auditoría que se hizo, cuándo y quién.

---

## Cada persona ve lo suyo

| Quién | Para qué la usa |
|---|---|
| **Docente** | Entrega lo que se le pide, consulta documentos y comunica incidencias |
| **Responsable de calidad** | Pide, sigue, revisa y coordina la mejora continua |
| **Equipo directivo** | Prepara el curso, reparte responsabilidades y toma las decisiones |
| **Auditoría interna** | Consulta los documentos y registra lo que encuentra |

El manual tiene una **guía de una página** para cada uno.

---

<!-- _class: captura -->

## Al entrar: qué tengo que hacer

El Inicio reúne lo pendiente, con lo vencido primero y un botón para resolverlo.

![](img/inicio.png)

---

<!-- _class: pasos -->

## Un ejemplo: la programación didáctica

1. Calidad **la pide** una vez, y le llega a cada docente.
2. El docente **la rellena** en la propia aplicación.
3. La jefatura de departamento **la revisa**, y jefatura de estudios la **aprueba**.
4. El informe del departamento **toma los datos** ya escritos.
5. Todo queda **guardado** y localizable para la auditoría.

---

<!-- _class: captura -->

## 1. Se pide, y se ve quién falta

Cuánto lleva hecho cada actividad, y a quién hay que recordárselo.

![](img/seguimiento.png)

---

<!-- _class: captura -->

## 2. Se rellena en línea

Las sumas se hacen solas y la aplicación avisa de lo que falta.

![](img/rellenar.png)

---

<!-- _class: captura -->

## 3. La jefatura la revisa

Quien tiene que revisar o aprobar lo ve en su lista, y ahí comenta y decide.

![](img/aprobar.png)

---

<!-- _class: captura -->

## 4. El informe se completa solo

El informe del departamento lee la revisión de cada módulo, y dice cuáles faltan.

![](img/informe-departamento.png)

---

<!-- _class: captura -->

## 5. Queda guardado en su sitio

Cada documento, subido o escrito aquí mismo, con sus versiones y su aprobación.

![](img/documentos.png)

---

<!-- _class: captura -->

## De dónde sale cada versión en vigor

Se sube, se escribe aquí o se rellena; siempre se sabe quién la aprueba.

![](../manual/img/ciclo-de-vida.svg)

---

<!-- _class: captura -->

## Cuando algo no funciona

Cualquiera comunica una incidencia. Se sigue hasta comprobar que la solución ha servido.

![](img/mejora-continua.png)

---

<!-- _class: captura -->

## ¿Vamos bien?

Cada indicador, con su meta y la comparación con el curso anterior. Si se sale, avisa.

![](img/indicadores.png)

---

<!-- _class: captura -->

## Y la auditoría, preparada

El programa del curso, las listas de comprobación y los informes.

![](img/auditorias.png)

---

## Por dónde empezar

1. **Mírala con datos de ejemplo.** Descarga el paquete para tu ordenador y abre `demo`: carga un instituto inventado, sin instalar un servidor.
2. **Empieza por poco.** Una sola actividad, con un solo departamento, basta para ver si encaja.
3. **Lee tu guía rápida.** Es una página, y está al principio del manual.

**Manual:** [reasol-edu.github.io/atica-calidad](https://reasol-edu.github.io/atica-calidad/)
**Descargas y dudas:** [github.com/reasol-edu/atica-calidad](https://github.com/reasol-edu/atica-calidad)

---

<!-- _class: portada -->

# Anexo técnico

## Para quien va a configurarla o a mantener el servidor

---

## Preparar un curso

La aplicación guía paso a paso la preparación del **curso nuevo**:

- **Docentes**, **grupos** y **materias**, a mano o importados de Séneca.
- **Días no lectivos**, del calendario escolar oficial o de Séneca.
- **Quién hace qué**: los cargos y los docentes de cada perfil, en una pantalla que avisa de quien ya no está en el curso.

---

## Responsabilidades: listas y perfiles

El centro define sus **listas** (grupos, materias, departamentos…) y sus **perfiles** (tutorías, jefaturas…). Al asociar un perfil a una lista, se crea uno por cada elemento:

- «Tutor/a» + «Grupo» → *Tutor/a 1º ESO A*, *Tutor/a 1º ESO B*…

Esos perfiles deciden a quién se pide cada actividad y quién accede a cada carpeta. Al cambiar de docente **solo se cambia la asignación**.

---

## Permisos de una carpeta

Cada carpeta tiene cuatro listas de perfiles independientes:

| Lista | Qué permite |
|---|---|
| Quién la **gestiona** | Organizar la carpeta y sus documentos |
| Quién puede **subir** | Entregar documentos y versiones nuevas |
| A quién se le **muestra** | Consultarla |
| Quién **aprueba** | Dar por bueno lo que llega, con revisiones previas si hacen falta |

Es el **circuito de aprobación**, el mismo para ficheros, documentos escritos aquí, modelos y entregas.

Además: **acuse de lectura**, **papelera** y búsqueda **dentro de los documentos**, también en los escaneados si se activa el OCR.

---

## Modelos de documento

- **Campos** de número, fecha, opciones, escalas y adjuntos; valores **calculados** y **reglas** que impiden entregar lo que no cuadra.
- **Tablas** con filas libres, fijas o tomadas de una lista, y **secciones que se repiten**.
- **Datos de otras entregas**: se leen en vivo mientras es un borrador y se **congelan al entregar**.
- **Versiones**: cambiar el modelo no altera lo ya entregado.
- Se guarda en **PDF**, y también en Word y LibreOffice.

---

## Informes

En **PDF**, con el membrete del centro, y en **Excel**:

- **Documentos**: listado maestro, revisiones y acuses de lectura.
- **Actividades**: estado y cumplimiento.
- **Mejora**: no conformidades, plan de mejora e indicadores.
- **Organización**: perfiles y docentes asignados.

Los **datos de modelos** (los valores de los documentos rellenados) se exportan en CSV y Excel.

---

## Integridad y acceso

- **Integridad de los documentos**: cada versión que entra en vigor queda sellada y encadenada a la anterior, con sello de tiempo RFC 3161 opcional. Permite demostrar que lo aprobado no se ha alterado.
- **Verificación en dos pasos**: un código del móvil además de la contraseña, opcional u obligatoria para los administradores.
- **Autenticación externa** con iSéneca, si se configura.

La integridad y la verificación en dos pasos vienen **desactivadas**.

---

## Mantener el servidor

- **Varios centros** en el mismo servidor, con los datos separados y ajustes que la plataforma puede bloquear.
- **Copias de seguridad** cifradas y restauración, desde el panel o por comandos.
- **Actualización** guiada, o automática con un temporizador.
- **Correo** por cola: desactivado, individual o resumen diario.
- **Estado del sistema**, modo mantenimiento y registro de actividad.

---

## Modelos con IA

Los modelos se exportan e importan como **JSON**, con un [formato documentado](https://github.com/reasol-edu/atica-calidad/blob/main/docs/specs/model-json-format.md) que una IA puede leer y escribir. Sirve para convertir los formularios que el centro ya tiene:

1. Pasa a la IA la especificación y el documento de origen.
2. Pide **solo el JSON**.
3. Impórtalo en **Modelos de documento → Importar** y revisa el borrador: nunca se publica solo.

> Lee la especificación adjunta del formato `atica-modelo` y el documento «Revisión.docx». Genera un JSON válido: una sección por apartado, tablas como tablas y porcentajes como campos calculados. No inventes nada.
