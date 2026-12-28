---
marp: true
theme: atica-calidad-cheatsheet
html: true
title: ÁTICA Calidad — Ficha rápida — Configurar un curso académico nuevo
author: ÁTICA Calidad
lang: es
footer: 'v{{VERSION}} ({{PUB_DATE}}) · ÁTICA Calidad'
---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# Configurar un curso académico nuevo

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text"><p>Crear y activar el curso académico.</p></div>
</div>

<div class="step">
  <span class="num">2</span>
  <div class="text"><p>Añadir el profesorado (importación desde Séneca).</p></div>
</div>

<div class="step">
  <span class="num">3</span>
  <div class="text"><p>Actualizar las materias y sus docentes (importación desde Séneca).</p></div>
</div>

<div class="step">
  <span class="num">4</span>
  <div class="text"><p>Definir los días no lectivos, importándolos desde el calendario escolar oficial.</p></div>
</div>

<div class="step">
  <span class="num">5</span>
  <div class="text"><p>Asignar los cargos de responsable de calidad y auditor/a interno/a.</p></div>
</div>

</div>

<div class="nota">
  <p>Con los ficheros de Séneca a mano, todo el proceso lleva pocos minutos y se repite una vez
  al año, al abrir cada curso nuevo. <strong>Centro educativo › Cursos académicos › Preparar el
  nuevo curso</strong> guía todos estos pasos y marca los que ya están hechos; allí también se
  pueden copiar los docentes del curso anterior. Detalle completo en el capítulo «Preparar el curso
  académico» del manual.</p>
</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# 1. Crear y activar el curso académico

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text">
    <p>Desde <strong>Centro educativo › Cursos académicos</strong>, crea el curso nuevo (por
    ejemplo, <strong>2026-2027</strong>) y márcalo como <strong>activo</strong>.</p>
    <p>Solo puede haber un curso activo por centro: es el curso de referencia para las altas de
    docentes. Los cursos anteriores no se pierden — quedan disponibles como histórico.</p>
    <img class="captura-escritorio" src="img/ficha-curso-1-cursos.png" alt="Centro educativo › Cursos académicos">
  </div>
</div>

</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# 2. Añadir el profesorado

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text">
    <p>Desde <strong>Centro educativo › Docentes del centro › Importar desde Séneca</strong>, sube el CSV
    que exporta Séneca (perfil de Dirección: <strong>Personal › Personal del centro › Exportar
    datos</strong>).</p>
    <p>La aplicación crea los docentes que no existan y añade al curso activo tanto los recién
    creados como los que ya existieran, sin modificar sus datos. Se aceptan ficheros en UTF-8 y
    en Windows-1252.</p>
    <img class="captura-escritorio" src="img/ficha-curso-2-docentes.png" alt="Importar los docentes desde el CSV de Séneca">
  </div>
</div>

</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# 3. Actualizar las materias y sus docentes

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text">
    <p>Desde <strong>Responsabilidades › Catálogo del centro › Importar materias desde
    Séneca</strong>, sube el CSV de Séneca (perfil de Dirección: <strong>Personal › Personal del
    centro › Materias y grupos › Unidad: Cualquiera › Exportar datos</strong>) con el mismo nombre de
    raíz que el curso pasado.</p>
  </div>
</div>

<div class="step">
  <span class="num">2</span>
  <div class="text">
    <p>Deja marcada <strong>Asociar también los docentes</strong>: cada materia de cada grupo queda
    con los docentes que le da el fichero. La previsualización dice quién entra y quién sale, y qué
    nombres no encuentra en el curso; las asociaciones con perfiles no se tocan.</p>
    <img class="captura-escritorio" src="img/ficha-curso-3-materias.png" alt="Previsualización de la importación de materias con los docentes asociados">
  </div>
</div>

</div>

<div class="nota">
  <p>Hazlo <strong>después de añadir el profesorado</strong>: los nombres se buscan entre los docentes
  del curso activo. En <strong>Preparar el nuevo curso</strong>, el paso «Materias y sus docentes»
  enlaza con esta importación y lista las materias que siguen a nombre de quien ya no está.</p>
</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# 4. Definir los días no lectivos

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text">
    <p>Desde <strong>Centro educativo › Días no lectivos › Importar días no lectivos</strong>
    tienes dos vías:</p>
    <ul>
      <li><strong>CSV de Séneca</strong> (recomendado) — en Séneca: <em>Centro › Organización del
      centro › Calendario y Jornada › Calendario escolar › Días festivos › Exportar a CSV</em>. Solo
      se importan los días que afectan al personal docente.</li>
      <li><strong>iCal</strong> — descarga el <code>.ics</code> desde la Secretaría Virtual de la
      Consejería de Educación (la pantalla enlaza directamente).</li>
    </ul>
    <p>Las fechas repetidas se detectan y no se duplican, así que el mismo fichero se puede
    reimportar sin riesgo. También se pueden añadir, editar o eliminar días sueltos a mano.</p>
    <img class="captura-escritorio" src="img/ficha-curso-4-dias.png" alt="Días no lectivos del centro">
  </div>
</div>

</div>

<div class="nota">
  <p>Una vez declarados, se reflejan en el calendario del centro.</p>
</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# 5. Asignar los cargos de calidad

<div class="steps sin-capturas">

<div class="step">
  <span class="num">1</span>
  <div class="text">
    <p>Desde <strong>Centro educativo › Quién hace qué</strong>, busca y asigna a los docentes que
    ejercerán como <strong>responsable de calidad</strong> y <strong>auditor/a interno/a</strong>
    del centro. La asignación es permanente: no hace falta repetirla cada curso.</p>
    <img class="captura-escritorio" src="img/ficha-curso-5-perfiles.png" alt="Quién hace qué, cargos que dan permisos: responsable de calidad y auditor/a interno/a">
  </div>
</div>

</div>

---

<p class="kicker">ÁTICA Calidad · Ficha rápida · Equipo directivo</p>

# Resultado: el centro, listo para trabajar

<div class="steps sin-capturas">

<div class="step">
  <span class="num">✓</span>
  <div class="text">
    <p>Con los pasos anteriores, el curso <strong>2026-2027</strong> queda activo, con su
    profesorado, las materias con sus docentes, días no lectivos y cargos de calidad asignados.</p>
  </div>
</div>

</div>
