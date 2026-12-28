# Actividades

**Actividades** organiza los plazos y tareas periódicas del sistema de gestión de la calidad —
programaciones didácticas, planes de acción tutorial, lecturas obligatorias, cualquier cosa que
haya que completar o entregar antes de una fecha— agrupadas en **categorías** propias del centro.
Aparece en el menú lateral para todo el profesorado; lo que cada docente ve y puede hacer depende
de sus perfiles de [Responsabilidades](06-responsabilidades.md), igual que en [Documentos](07-arbol-documental.md).

Una actividad puede llevar, o no, una **carpeta de «Documentos»** vinculada:

- **Con carpeta** — la entrega consiste en subir un documento a esa carpeta. Los permisos de la
  carpeta (perfiles de subida y quién aprueba, ver
  [Permisos sobre una carpeta](07-arbol-documental.md#permisos-sobre-una-carpeta)) gobiernan
  también quién entrega en la actividad y quién decide.
- **Sin carpeta** — es un simple recordatorio con fecha límite, que se completa a mano con un
  botón (ver [Completar una actividad manual](#completar-una-actividad-manual)). Por defecto le
  corresponde a todo el profesorado del centro, pero puede restringirse a uno o varios
  [perfiles o subperfiles](06-responsabilidades.md#asignar-perfiles): solo le es pendiente —y solo
  puede completarla— quien tenga alguno de ellos (ver [Campos de una
  actividad](#campos-de-una-actividad)).

La sección tiene tres pestañas: **Mis actividades** (vista personal, la que se abre por defecto),
**Todas** (todas las actividades del centro, por categorías) y [**Seguimiento**](#seguimiento), solo para
quien puede verlo. El equipo directivo, la administración y la persona responsable de calidad —el mismo
papel que edita «Documentos»— crean y editan las categorías y las actividades en la propia pestaña
**Todas**, y tienen además, junto a las pestañas, el botón [**Nueva actividad**](#nueva-actividad).

## Inicio {#panel-principal}

![Inicio con el resumen personal de actividades y lo pendiente de aprobar](img/actividades-dashboard.png)

Al entrar, el **Inicio** de la aplicación resume lo que hay pendiente:

- **Tus próximos pasos** — una sola lista con todo lo que el docente puede hacer ahora
  mismo: actividades, tareas de Mejora continua y [documentos por
  leer](07-arbol-documental.md#acuse-de-lectura), en cuatro bloques (*Vencidas*, *Esta semana*,
  *Sin fecha límite* y *Más adelante*). Enseña las ocho primeras líneas y un botón para ver el resto,
  con una línea de progreso: cuántas lleva hechas de
  su total y cuántas esperan que otra persona las apruebe. Las vencidas se cuentan junto al
  título. Cuando una misma actividad se debe varias veces (la programación de cada materia, por
  ejemplo), sale en **una sola línea** con cuántas quedan («5 por hacer»), que se despliega para
  actuar sobre cada una. Si
  no le queda nada por hacer, indica cuál es la próxima actividad que se abrirá. El detalle
  completo está en [Mis actividades](#mis-actividades). Desde la propia lista se puede actuar sin
  abrir la actividad:
    - **Marcar hecha** una actividad manual (sin carpeta).
    - **Subir** el fichero cuando la entrega tiene un único hueco por rellenar: al elegir el
      fichero se envía y se vuelve al Inicio con el aviso del resultado.
    - **Nueva versión** cuando una entrega ha sido rechazada.

  Si la entrega tiene varios huecos por rellenar, la línea abre la actividad y lleva directamente
  al primer hueco vacío (lo mismo hacen los enlaces de los correos de aviso, la campana y el
  calendario).
- **Pendiente de aprobar** — documentos, de cualquier carpeta, que el docente debe revisar o aprobar
  personalmente (ver [Entregas y revisión](#entregas-y-revision)).
- **Pendiente de aprobar en el centro** — solo para responsable de calidad y administración: todo
  lo que espera una decisión en el centro, no solo lo propio, para tener una vista de conjunto sin
  depender de a quién le toque cada paso. El resto del profesorado no ve esta tarjeta.

En esas dos tarjetas, las entregas de una misma actividad aparecen **juntas en una
sola línea** —p. ej. «Programación didáctica · 6 entregas pendientes · la más antigua, del
02/10/2025»—, que abre la actividad con todas sus entregas a la vista, en lugar de una línea por
documento. Los documentos de carpetas que no son de ninguna actividad siguen apareciendo uno a uno.

### Lo básico para empezar {#lo-basico-para-empezar}

![Tarjeta «Lo básico para empezar» en el Inicio de un docente, con tres líneas (lo que está pendiente, los documentos y si algo no funciona como debería) y el botón «Entendido»](img/actividades-bienvenida.png)

La primera vez, el Inicio muestra arriba una tarjeta con tres líneas: dónde está lo pendiente, dónde están
los documentos y cómo comunicar una incidencia. Cada línea abre su pantalla, y el texto cambia según lo que
haces en el centro (docente, responsable de calidad, auditoría interna o equipo directivo).

Al pulsar **Entendido** desaparece, también en tus otros dispositivos. Si quieres volver a verla, activa
**Mostrar la bienvenida en el Inicio** en **Mi perfil → Ajustes → Visualización**. En un centro nuevo, el
equipo directivo ve primero [Primeros pasos](02-preparar-el-curso-academico.md#primeros-pasos), y esta
tarjeta cuando ha terminado con ellos.

## Mis actividades

![Pestaña «Mis actividades»: el resumen personal y la lista, con una actividad de cada estado y su color de fondo](img/actividades-mias.png)

Lista plana de todas las actividades que le corresponden al docente, en cualquier categoría, junto
con sus tareas de Mejora continua y los documentos que tiene por leer (lo que no tiene fecha límite va
después de lo vencido y de lo que vence en una semana), con buscador, un interruptor **Lo que tengo
que hacer ahora** (oculta lo que no requiere nada del docente ahora mismo: lo que está por aprobar, lo que aún no se ha abierto, lo cerrado y lo hecho) y filtros por
fecha límite, perfil, categoría y estado. Es la vista pensada para el día a día: «¿qué me queda por
hacer?», sin tener que navegar por la estructura de categorías.

Arriba, cuatro recuentos según **a quién le toca mover ficha**: **Por hacer** (con las vencidas
destacadas dentro, y contando las tareas de Mejora continua y los documentos por leer), **Por aprobar** (entregadas, a la espera de que alguien decida), **Hechas** y
**Próximamente** (aún no abiertas). Lo que aún no se ha abierto no cuenta como pendiente.

Si un docente tiene **varias obligaciones en la misma actividad** (por ejemplo, la jefatura de dos
departamentos en una actividad por perfil), las vistas por fecha límite y por categoría las muestran
en **una sola fila desplegable**, con cuántas están hechas («1/2») y el estado de la más urgente. Al
desplegarla aparece cada perfil con su propio estado. Las vistas por perfil y por estado las siguen
mostrando por separado, porque agrupan precisamente por eso.

### Estado de cada actividad {#estado-de-cada-actividad}

Todas las pantallas —el Inicio, esta lista, las tarjetas de la pestaña **Todas** y la
campana— muestran el mismo estado para cada actividad, con la misma etiqueta y el mismo color, y
los recordatorios por correo se basan en él:

| Estado | Color | Qué significa | ¿Te toca? |
| --- | --- | --- | --- |
| **Pendiente** | Ámbar | Abierta y en plazo. Indica cuánto falta: «Vence hoy», «Vence mañana», «Vence en 3 días»… | Sí |
| **Rechazada** | Rosa | Se rechazó tu entrega: hay que volver a entregarla. | Sí |
| **Fuera de plazo** | Naranja | Ya pasó la fecha de fin, pero la actividad aún admite entregas (periodo de gracia). | Sí |
| **Vencida** | Rojo | Ya pasó la fecha de fin y sigue sin completar. | Sí |
| **Por aprobar** | Azul | Todo entregado; falta que lo apruebe quien corresponda. Nunca aparece como vencida ni genera recordatorios. | No: le toca a quien aprueba |
| **Completada** | Verde | Hecha para este curso. | No |
| **Próximamente** | Sin color | Su plazo de este curso aún no se ha abierto. | Todavía no |
| **Cerrada** | Gris | El plazo (obligatorio) y su periodo de gracia terminaron sin completarla; ya no admite entregas. | No |

Si un docente tiene varias obligaciones en la misma actividad (por ejemplo, dos perfiles), la
tarjeta de la pestaña **Todas** muestra la más urgente. Una actividad que no le corresponde al
docente no se colorea: su fecha no es asunto suyo.

En la pestaña **Todas**, dentro de una categoría, las tarjetas de actividad llevan el mismo color en
un tono más suave:

![Tarjetas de actividad en la pestaña «Todas», con el borde y el fondo teñidos según el estado](img/actividades-ver-colores.png)

## Todas las actividades {#ver-categorias}

![Pestaña «Todas», con las categorías de actividades del centro](img/actividades-ver.png)

Navegación por migas de pan, igual que en «Documentos», con un **índice** lateral (en
pantallas anchas) que lista todas las categorías y subcategorías para saltar directamente a
cualquiera de ellas. Por defecto se ven todas las categorías y actividades del centro; el botón
**Solo mis perfiles** las restringe a las que le corresponden al docente por sus propios perfiles,
tanto en el índice como en las tarjetas. Si con ese filtro no queda nada, la pantalla lo dice y ofrece
**Ver todas las del centro**.

Las tarjetas de una categoría salen **plegadas**: título, plazo, estado y avance. Se despliegan
pulsando su título o **Ver detalles y entregas**, y entonces muestran la descripción, los documentos
relacionados, las entregas y el resto de acciones. Al buscar una actividad o una entrega, o al llegar
por un enlace (la campana, el Inicio, un correo, el calendario), la actividad buscada sale desplegada
y la página se desplaza hasta ella; las demás siguen plegadas. Al cambiar de categoría, todo vuelve a
plegarse.

Quien **gestiona la carpeta** de una actividad, o decide en su circuito, ve además, en su tarjeta, el **avance
global** de las entregas de este curso: una barra y una línea como «14/20 entregadas · 3 por
aprobar · 1 rechazada», contando todas las entregas esperadas, no solo las propias. El detalle por
perfil sigue en **Estadísticas**, dentro de la actividad. El resto del profesorado no ve esta línea.

### Seguimiento {#seguimiento}

> La barra de pestañas se ve también en Seguimiento y en la edición en bloque, así que se pasa de una a
> otra sin volver atrás.

La pestaña **Seguimiento** (para quien gestiona las actividades) lista una fila por actividad con
su plazo y los días que quedan, el progreso y los pendientes. Al abrir una, muestra **quién falta**,
cuándo se le avisó por última vez y el historial de recordatorios enviados.

### Recordar a pendientes {#recordar-a-pendientes}

Bajo el plazo de una actividad ya abierta, **Recordar a pendientes** envía un correo a los docentes
del curso que aún la tienen por hacer: abierta, rechazada, fuera de plazo o vencida. Se puede
**elegir a quién avisar** y **añadir un mensaje propio**. El correo le
lista sus obligaciones pendientes en esa actividad, con un enlace al hueco que le falta. Quien ya la entregó
y espera a que se apruebe, quien la completó y quien no tiene dirección de correo no lo reciben. Cada
envío queda registrado (a quién, cuándo, quién lo envió, el texto y si el correo salió).

El botón lo ven la dirección, la persona responsable de calidad y quien gestiona la carpeta de la
actividad o decide en ella. Pide confirmación antes de enviar, y cada actividad admite **un recordatorio por hora**,
aunque lo pulsen varias personas. El envío queda anotado en el
[registro de actividad](10-administrar-la-plataforma.md#registro-de-actividad).

### Nueva actividad {#nueva-actividad}

El botón **Nueva actividad**, a la derecha de las pestañas, pregunta **en qué categoría** va y abre su
formulario (ver [Campos de una actividad](#campos-de-una-actividad)). Si el centro no tiene todavía
ninguna categoría, ofrece crear la primera. Solo lo ve quien puede editar actividades.

## Crear y editar categorías {#editar-categorias}

Se hace en la misma pestaña **Todas**, si eres responsable de calidad, del equipo directivo o de la
administración — mismo papel que [edita las secciones](07-arbol-documental.md#secciones-pestana-editar-arbol)
de «Documentos». Las categorías pueden tener subcategorías, con la profundidad que se necesite:

- **Nueva categoría**, encima de la lista, pide el nombre y la crea en el nivel que se está viendo. Dentro
  de una categoría, el botón es **Nueva subcategoría**.
- El menú **⋮** de cada categoría la **renombra**, la **sube** o la **baja** en la lista, o la **elimina**.
  Solo se puede eliminar una categoría vacía: si tiene subcategorías o actividades, lo dice.
- Al entrar en una categoría se ven sus subcategorías y sus actividades, y **Añadir actividad** abre el
  formulario de una nueva.

Una actividad eliminada, con sus completados, pasa a la
[papelera](07-arbol-documental.md#papelera), desde donde se puede recuperar.

![Pestaña «Todas» de quien puede editar: «Nueva categoría» y «Edición en bloque» encima de las cinco categorías del centro de demostración, con el menú ⋮ de una de ellas abierto (Renombrar, Subir, Bajar y Eliminar)](img/actividades-editar-categorias.png)

### Historial de cambios {#historial-de-cambios}

En el menú **⋮** de cada actividad, **Historial de cambios** abre un panel (solo para quien puede
editar actividades) con quién la creó, duplicó o modificó y cuándo. Cada modificación lista **qué
ajuste cambió, de qué valor a cuál**: título, categoría, plazo general, número de elementos con plazo
propio, lista, carpeta, quién entrega, obligatoria, oculta, completado automático, fechas
respetadas, días de gracia, prefijo del nombre del fichero, a quién se le pide y documentos
relacionados. De la descripción solo se anota que se ha modificado. Un guardado que no cambia nada no
deja entrada. El historial empieza con la primera modificación posterior a su puesta en marcha, se
conserva aunque la actividad pase por la papelera y se borra solo si se elimina del todo.

![Panel de historial de una actividad, con el cambio de plazo y quién lo hizo](img/actividades-historial.png)

### Edición en bloque {#edicion-en-bloque}

El botón **Edición en bloque**, en la pestaña **Todas**, aplica un mismo cambio a varias actividades a la vez, en tres pasos:

1. **Qué cambiar**: *mover a otra categoría* (pasan al final de la lista de la categoría de destino),
   *ocultar o mostrar*, *cambiar el plazo general* (día y mes de inicio y de fin) o *marcar como
   obligatoria u opcional*. Los plazos propios de cada elemento de una lista no se tocan.
2. **En qué actividades**: todas las del centro, ocultas incluidas, agrupadas por categoría, con
   «Marcar o desmarcar todas» en cada grupo.
3. **Vista previa**: una tabla con cada actividad, su valor **ahora** y **después**; las que no
   cambiarían salen en gris y no cuentan. Nada se guarda hasta pulsar **Aplicar**.

![Edición en bloque: el cambio elegido y las actividades marcadas](img/actividades-bloque.png)

![Vista previa de la edición en bloque, con el plazo de cada actividad antes y después](img/actividades-bloque-previa.png)

Cada actividad que cambia deja su entrada en el [historial](#historial-de-cambios), a nombre de quien
aplicó el cambio.

### Campos de una actividad

El formulario pide primero lo que toda actividad necesita: **título y descripción**, **fechas**, **qué se
pide** (un recordatorio manual o una entrega, con su carpeta y, si se rellena, su modelo) y **a quién**.
Con eso ya se puede guardar. El resto está en **Opciones avanzadas**, que se despliega al pie y se
agrupa en: *Fuera de plazo*, *Una entrega por cada…*, *Cómo se entrega*, *Cómo se completa*, *Quién la
gestiona* y *Otras opciones*. Al editar una actividad que ya usa alguna de ellas, o si al guardar hay un
error en una, el bloque sale desplegado.

| Campo | Significado |
| --- | --- |
| Título / Descripción | Texto libre. |
| Fecha de inicio / Fecha de fin | Solo **día y mes** (sin año): la actividad se repite automáticamente cada curso académico en esas fechas. Cada fecha se sitúa dentro del curso en vigor según el ajuste [Inicio del curso académico](10-administrar-la-plataforma.md#curso-academico) (15 de septiembre por defecto): una actividad de enero a febrero, consultada en octubre, se refiere a la del próximo enero, no a la del enero ya pasado. |
| Carpeta | Opcional. Si se elige una, la actividad pasa a tener entregas (ver [Entregas y revisión](#entregas-y-revision)); si se deja vacía, se completa a mano. |
| Una entrega por cada… | Solo con carpeta. Opcional. Un elemento del [Catálogo del centro](06-responsabilidades.md#catalogo-del-centro) (p. ej. «Materia», o una rama concreta): **cada hoja que cuelga de él** —a cualquier profundidad— es una entrega esperada, con nombre igual a su **ruta bajo el elemento elegido** (p. ej. «Ciencias › Física»; ver *Nombre del documento* abajo para dejar solo «Física»). Si la carpeta tiene un único perfil de subida, todas las hojas cuentan; si tiene varios, solo cuentan las hojas [asociadas](06-responsabilidades.md#asociar-un-elemento-con-un-perfil) (directamente o por heredarlo de su elemento padre) a un elemento de la lista de alguno de ellos —o a ese perfil, si no tiene lista—, que además determina a quién le corresponde. Una hoja con varias asociaciones, o asociada a un elemento intermedio de esa lista, se pide **una vez por cada subperfil** que abarca (p. ej. «FP» abarca «Informática» y «Sanidad»: cada jefatura entrega la suya), siempre que la carpeta acepte subidas de ese subperfil. Si dos perfiles de la carpeta usan la misma lista, los dos la deben. |
| Y además, por cada… | Solo con carpeta. Hasta tres listas del catálogo por las que se multiplican las entregas (una por materia y evaluación, una por departamento y trimestre…), cuál marca los plazos y si se pide una por cada elemento o una por responsable con todos sus elementos — ver [Una entrega por…](#una-entrega-por). |
| Plazos por elemento | Aparece al rellenar «Una entrega por cada…»: un plazo propio opcional para cada elemento hoja (ver [Plazos propios de cada elemento](#plazos-propios-de-cada-elemento)). Con una lista que marca los plazos en «Y además, por cada…», son las fechas de cada uno de sus elementos (cada evaluación). |
| Nombre del documento de cada entrega | Aparece al rellenar «Una entrega por cada…» y se elige con dos opciones: **La ruta completa** («Ciencias › Física») o **Solo el último nombre** («Física»), más corto. Con la segunda, cada hoja necesita un nombre distinto: si dos se llaman igual (por ejemplo, «Física» en «Ciencias» y en «Letras»), el formulario no deja guardar y dice cuáles. Si la actividad ya tiene entregas, al cambiar la opción se **renombran** con el nuevo criterio para que cada una siga en su fila. Si todas las hojas cuelgan directamente del elemento, las dos opciones dan el mismo nombre y el formulario lo indica. |
| Los docentes asociados a cada elemento también lo entregan | Casilla que aparece solo con un elemento del catálogo, desmarcada por defecto. Con entrega **Individual**, cada docente asociado entrega su propio documento (ver abajo). Marcada, cada docente [asociado al elemento](06-responsabilidades.md#docentes-asociados) ve su entrega en «Mis actividades» y puede rellenarla y entregarla; quien tenga el perfil asociado al elemento (por ejemplo, la jefatura del departamento) también puede. Ver [Docentes asociados a cada elemento](#docentes-asociados-a-cada-elemento). El resumen del formulario añade, con la casilla marcada, cuántos elementos están «sin docente asociado» («· 3 sin docente asociado»). Duplicar la actividad copia la casilla; la edición en bloque no la toca. |
| Datos de otras entregas | Solo cuando se entrega rellenando un modelo con [tablas de una fila por entrega de otra actividad](12-modelos-de-documento.md#tablas-de-entregas): de qué actividad salen los datos de cada una (de las que se rellenan con el modelo que pide la tabla). Es obligatorio, y avisa si esa actividad vence después que esta, porque al rellenar puede que todavía falten entregas (con [Una entrega por…](#una-entrega-por), evaluación por evaluación). |
| Documentos relacionados | Documentos del centro enlazados como lectura de apoyo, independientes de la carpeta de entregas. |
| Obligatoria / Opcional | Solo informativo: se muestra como etiqueta, no cambia ningún permiso. |
| Completado: Al entregar / A mano | Solo si hay carpeta. **Al entregar**: la actividad se da por completada en cuanto se publican todos los documentos que hay que entregar, sin botón de completar; el docente solo tiene que entregar. **A mano**: entregar no la completa, hay que pulsar el botón. Está justo debajo de Obligatoria / Opcional, en las opciones avanzadas. |
| Ámbito de entrega | **Por perfil** (una entrega compartida por todo el que tenga el perfil/subperfil) o **Individual** (cada docente con ese perfil entrega la suya). En un recordatorio para todo el profesorado está en las opciones avanzadas. |
| A quién se le pide | Solo si **no** hay carpeta (con carpeta, lo deciden sus propios perfiles de subida — ver [Permisos sobre una carpeta](07-arbol-documental.md#permisos-sobre-una-carpeta)). **A todo el profesorado** (por defecto) o **Solo a ciertos perfiles**, eligiendo uno o varios perfiles o subperfiles en un desplegable con buscador — igual que al [restringir un evento del calendario](03-calendario.md). El resto del profesorado la sigue viendo en **Todas**, pero no le es pendiente ni puede completarla. |
| Perfiles responsables | Solo si **no** hay carpeta (con carpeta, lo deciden sus propios perfiles responsables). Opcional: uno o varios perfiles o subperfiles que, además de responsable de calidad y equipo directivo/admin., pueden ver las **estadísticas de completado** de la actividad (ver [Completar una actividad manual](#completar-una-actividad-manual)). |
| Prefijo de entrega | Opcional. Sustituye al título como lo primero que lleva el nombre del fichero al descargar una entrega — ver [Nombre del fichero descargado](#nombre-del-fichero-descargado). Vacío por defecto: se usa el título. Un guion («-») a solas quita el prefijo del todo. |

## Entregas y revisión {#entregas-y-revision}

![Entregas de una actividad, con una pendiente de aprobar o rechazar](img/actividades-entregas.png)

Al abrir una actividad con carpeta aparecen **Mis entregas** (una fila por cada entrega que le
corresponde al docente, con zona de arrastrar-y-soltar) y, para quien gestiona la carpeta o decide en ella,
**Todas las entregas** (colapsada por defecto, con las de todo el mundo; se abre ya desplegada
cuando se llega desde «Pendiente de aprobar» o desde la campana, con la entrega en cuestión
resaltada). El icono de reloj de cada
fila abre el mismo panel de versiones que en «Documentos», con los botones para decidir
cuando es tu turno — ver
[Circuito de aprobación](07-arbol-documental.md#circuito-de-aprobacion), que se
aplica aquí sin cambios: una entrega **es** un documento de esa carpeta. Si la carpeta tiene
[formatos de fichero aceptados](07-arbol-documental.md#carpetas-pestana-ver) configurados y al
docente todavía le queda alguna entrega propia por hacer, un aviso **«Formatos aceptados: ...»**
aparece encima de «Mis entregas».

**«Mis entregas»** solo incluye las de los perfiles que **tienes de verdad**; su contador («Entregadas
3/5») cuenta solo esas. Quien gestiona la carpeta, es responsable de calidad o administra el centro
puede además subir, sustituir y aprobar las de los demás, y las ve aparte, en una sección plegable
**«Entregas que gestionas»**, con un resumen («12 sin entregar, 3 por aprobar (de 20)») y con sus
propias zonas de arrastre. Si no tienes ninguna entrega propia, «Mis entregas» lo dice y esa sección
sale ya desplegada. **«Todas las entregas»** queda para quien no gestiona la carpeta y solo quiere ver
el estado de las de otros perfiles, en modo lectura.

### Un elemento que entregan varios perfiles {#varios-perfiles}

![Entregas de una actividad en las que «Tecnología» la entregan dos jefaturas de departamento, agrupadas y con el perfil de cada una](img/actividades-entregas-varios-perfiles.png)

Si un elemento de la lista de la actividad lo entregan **varios perfiles** (p. ej. dos jefaturas de
FP, o una materia impartida desde dos departamentos; ver [Catálogo del centro](06-responsabilidades.md#catalogo-del-centro)),
cada fila indica **a qué perfil corresponde**, en verde bajo el nombre del elemento. Las filas de un
mismo elemento van **juntas, ordenadas alfabéticamente por perfil**, y se agrupan con una línea a la
izquierda y un pequeño hueco que las separa de los demás elementos. Mientras ningún elemento tenga más
de un perfil, las filas no muestran el perfil, como siempre.

### Docentes asociados a cada elemento {#docentes-asociados-a-cada-elemento}

![Formulario de la actividad «Entrega de programaciones de los módulos», con la casilla «Los docentes asociados a cada elemento también lo entregan» marcada](img/actividades-docentes-casilla.png)

Con la casilla marcada, la entrega de cada elemento del catálogo la hacen **los docentes asociados a
él** (o a un elemento del que cuelga; ver [Docentes asociados](06-responsabilidades.md#docentes-asociados)).
Sigue siendo **un documento por elemento**, compartido por sus docentes (también en un desdoble) y
por la jefatura. Quién hace qué:

| Quién | Rellenar y entregar | Es tarea suya (Mis actividades, campana, recordatorios, retrasos) | Ver el documento |
| --- | --- | --- | --- |
| Docente asociado al elemento (y en el curso activo) | Sí | Sí | Sí |
| Quien tiene el perfil o subperfil de la entrega (la jefatura) | Sí | Solo si el elemento no tiene docentes en el curso | Sí, como siempre |
| Quien gestiona la carpeta | Sí, como siempre | No, como siempre | Sí, como siempre |
| Cualquier otro | No | No | Según la visibilidad de la carpeta, como siempre |

Un docente que ya no está en el curso no rellena, no tiene la tarea y no se la quita a la jefatura. La
casilla no crea ni quita entregas ni cambia su identidad: si un docente sustituye a otro en el catálogo,
el borrador sigue donde estaba y el nuevo lo abre tal cual.

**Con ámbito Individual**, la casilla funciona de otra forma: cada docente asociado a un elemento
entrega **su propio documento** de ese elemento, además de quienes tienen el perfil de la entrega (que
entregan el suyo como siempre). En una materia de un desdoble, cada uno de sus docentes entrega el
suyo. Es tarea de cada uno, solo él la rellena y la ve aunque no tenga el perfil de la carpeta. Aquí sí
cuentan los cambios del catálogo, como con los perfiles: un docente que se asocia a un elemento pasa a
deber su entrega, y uno que deja el elemento o el curso deja de tenerla. Lo que ya hubiera rellenado o
entregado no se borra, pero deja de aparecer en la lista de entregas de la actividad. Por eso conviene
cambiar los docentes del catálogo antes de que empiecen las entregas.

Bajo el nombre de cada entrega, en gris, salen sus docentes («Noelia Bravo Escudero, Marcos Pardo
Esteban»), o «Sin docente asociado» en ámbar. La jefatura ve entre sus entregas las de los elementos
sin docente (son suyas) y, en **«Entregas que gestionas»**, las que sí tienen: puede rellenarlas, pero
no le salen como pendientes ni retrasadas. En los datos de demostración, la actividad «Entrega de
programaciones de los módulos» lo enseña: Noelia Bravo ve en «Mis actividades» solo «Programación» y
«Bases de Datos»; Claudia Núñez, jefa de Informática, tiene como suyas «Sistemas Informáticos» (sin
docente), la FFEOE (su docente dejó el centro) y «Tecnología», que también entrega su departamento
y no tiene docente asociado, y ve el resto de Informática en «Entregas que gestionas».

![«Entregas que gestionas» de la jefa del departamento de Informática: las entregas de los módulos con sus docentes en gris bajo el nombre y «Sin docente asociado» en ámbar](img/actividades-docentes-entregas.png)

Para que la jefatura **revise** lo que entrega cada docente antes de darlo por bueno, el modelo lleva
un circuito de aprobación con un paso limitado al elemento del documento: lo decide solo la jefatura
del departamento de esa materia, y después, si se quiere, jefatura de estudios (ver
[Quién decide cada paso](12-modelos-de-documento.md#quien-decide-cada-paso)). En la demo, «Programación»
espera a Claudia Núñez y no a Pablo Sánchez (Matemáticas), y
«Sistemas Informáticos», que entregó la propia Claudia, tiene ese paso ya decidido y espera a jefatura de
estudios.

### Plazos propios de cada elemento {#plazos-propios-de-cada-elemento}

Si un elemento (una materia, un grupo) tiene su propio plazo, **ese es el que manda** en su entrega: en «Mis actividades», el Inicio, el
calendario, los recordatorios, «Pendiente de aprobar» y los informes, y también para saber si se puede entregar o va con retraso. Un elemento
sin plazo propio sigue el general de la actividad.

Con ámbito **Individual**, quien entrega varios elementos ve una tarea por cada uno, con su plazo. Si ninguno tiene plazo propio, ve una sola
tarea. En la lista de entregas, el plazo propio aparece debajo del nombre.

Una sola entrega para varios elementos (**Cada elemento**, desmarcada) no sigue el plazo de ninguno, sino el general.

### Una entrega por… (evaluación, trimestre…) {#una-entrega-por}

Una misma actividad puede pedir **una entrega por cada combinación** de su elemento con los elementos de
otras listas del catálogo. Por ejemplo, una **revisión de la programación por materia y evaluación**, un
**informe por departamento y evaluación** o un **acta por departamento y trimestre**: una sola actividad
que dura todo el curso, en vez de una por evaluación.

![Campo «Y además, por cada…» del formulario de la «Revisión de la programación»: la lista «Evaluación», «Según cada elemento» y «Marca los plazos», el aviso de que ya hay entregas y la tabla con las fechas de cada evaluación](img/actividades-una-entrega-por-formulario.png)

Se configura en **Opciones avanzadas**, en el campo **Y además, por cada…**, con hasta tres listas:

- **Añadir lista…** ofrece las listas del catálogo y sus ramas (por ejemplo, «Evaluación»). Cada una sale
  con una etiqueta que dice qué valores toma cada elemento:
    - **Según cada elemento**: la lista está [asociada](06-responsabilidades.md#asociar-un-elemento-con-un-perfil)
      a la de los elementos, así que cada materia solo usa sus evaluaciones. Una materia de FP pide la
      1ª, la 2ª, Final 1 y Final 2, y nunca la «Ord.». Una materia sin ninguna evaluación no pide nada, y
      el resumen del formulario lo avisa («2 elementos sin «Evaluación» no piden entrega»).
    - **Todos sus elementos**: la lista no está asociada. Cada entrega se repite por todos sus elementos;
      por ejemplo, el acta de cada departamento en el 1T, el 2T y el 3T.

  Si la actividad **no tiene nada en «Una entrega por cada…»**, los elementos son los subperfiles del perfil de
  subida. Con «Tutor/a (todos)», por ejemplo, cada subperfil es un grupo. Si la lista de esos
  subperfiles («Grupo») tiene la lista asociada, cada uno usa solo sus valores. Basta con asociar la
  rama «ESO» con 1ª, 2ª y Ord., y la rama «FP» con las suyas: cada grupo hereda las de su rama, y el
  tutor de un grupo de FP no ve nunca la «Ord.».
- **Marca los plazos** elige la lista cuyos elementos tienen fechas propias. La tabla de plazos pasa a
  tener una fila por cada uno («Fechas de cada «Evaluación»»): cada evaluación con sus fechas. Con una
  lista que marca los plazos no hay plazos por elemento.
- **Cada elemento** viene marcada: una entrega por materia y evaluación. **Desmarcada**, se pide **una
  sola entrega a cada responsable con todos sus elementos**. Así, el informe de evaluación del
  departamento es uno por departamento y evaluación, y **solo se pide en las evaluaciones en las que el
  departamento tiene materias**: un departamento solo de ESO no tiene informe de Final 1.
- Las flechas ordenan las listas (el orden en que se nombran las entregas: «Programación · Final 1») y
  la **×** quita una.

El resumen del formulario cuenta las entregas que se pedirán. Una vez que la actividad tiene alguna
entrega o borrador en el curso, **ya no se puede cambiar cómo se reparten** (las listas, «Cada
elemento» ni la lista de «Una entrega por cada…»): el formulario lo dice y, para repartirlas de otra forma, se
duplica la actividad. Las fechas sí se pueden cambiar. **Duplicar** copia las listas y las fechas de
cada valor.

En la tarjeta de la actividad, la línea «Una entrega por cada elemento de «Materia» y Evaluación.» lo
recuerda, y las entregas se **agrupan por evaluación**. La evaluación en curso (o, si no hay ninguna,
la próxima) va abierta y marcada «En curso»; las demás van plegadas, cada una con sus fechas y cuántas
entregas tiene. La barra de progreso es la de esa evaluación («2ª: 0/13 entregadas»).

![Tarjeta de la «Revisión de la programación»: «Plazos de cada «Evaluación»», «2ª: 0/13 entregadas», la línea «Una entrega por…» y las entregas agrupadas: la 1ª plegada y la 2ª abierta, «En curso»](img/actividades-una-entrega-por-tarjeta.png)

Cada evaluación es **una tarea aparte**, con sus fechas, en el calendario, en «Mis actividades», en
los recordatorios y en «Tus próximos pasos». Entregar o completar la 1ª no completa la 2ª. En
«Tus próximos pasos» solo sale lo que se puede hacer ya; las evaluaciones siguientes esperan en «Mis
actividades», entre las próximas.

![«Tus próximos pasos» de Noelia Bravo: la 2ª de «Programación» y de «Bases de Datos», con su fecha; la 1ª ya entregada no sale](img/actividades-una-entrega-por-tareas.png)

**Ninguna marca los plazos.** Debajo de las listas, la opción **Ninguna marca los plazos** deshace la
elección de la lista que da las fechas: cada elemento vuelve a tener sus propios plazos y todas sus
entregas siguen el plazo general o el del elemento.

**Empezar desde la evaluación anterior.** Con un modelo de documento, la casilla **Empezar cada una con lo
entregado en la anterior** (marcada por defecto) hace que el borrador de la 2ª de una materia salga
relleno con lo que se entregó en la 1ª de esa misma materia; si la 1ª no se entregó, con la anterior que
sí. Se cuenta entre las evaluaciones de cada materia: el de Final 1 de un módulo de FP sale de la 2ª,
nunca de la «Extr.». La página del borrador lo dice («Se ha rellenado con lo que se entregó en «1ª»») y
ofrece «Volver a copiar» y «Empezar desde cero», como cualquier relleno. Si no hay nada anterior, se usa lo
de siempre: la actividad de la que se rellena (para la 1ª, por ejemplo, la programación entregada) o el
curso anterior. En cualquier borrador sin entregar, además, **Copiar de otro documento…** permite elegir
la entrega de otro documento del mismo modelo, ver [Rellenar un documento](12-modelos-de-documento.md).

![Borrador de «Programación · 2ª» con el aviso «Se ha rellenado con lo que se entregó en «1ª»» y los botones «Volver a copiar» y «Empezar desde cero»](img/actividades-una-entrega-por-copia.png)

**Informes que leen las entregas de su evaluación.** Si el modelo del informe tiene una tabla con una
fila por entrega de otra actividad (ver [Tablas con una fila por entrega de otra actividad](12-modelos-de-documento.md#tablas-de-entregas)) y las dos actividades
se reparten por la misma lista (las dos por «Evaluación»), cada informe lee **solo las entregas de su
evaluación**. El de la 1ª de Informática muestra las revisiones de la 1ª de las materias de Informática.

![Tabla «Revisión de las materias» del informe de Informática de la 1ª: «solo las de «1ª»», las seis materias del departamento con su estado, el cumplimiento de las entregadas, la valoración del departamento y la media](img/actividades-una-entrega-por-informe.png)

En los datos de demostración, el comando opcional `php bin/console app:load-demo-evaluations` crea las
tres actividades del ejemplo. La 1ª de la revisión ya está entregada en Programación, Bases de Datos y
Matemáticas, y la 2ª está en curso, con un borrador de Programación.

### Subir los ficheros {#subir-varios-ficheros}

Cada hueco vacío tiene su propia zona: se **arrastra el fichero encima** o se hace clic para elegirlo
(con Intro, si está enfocado). Se pueden preparar varios huecos seguidos, uno por fichero, y se
envían **todos a la vez** con el botón **Enviar entregas**; hasta pulsarlo no se sube nada.

Al llegar desde la campana, el Inicio, «Mis actividades», un correo de aviso o el calendario, la
página se desplaza hasta el primer hueco pendiente, lo resalta y lo deja enfocado (con Intro se abre
el selector de ficheros; el navegador no permite abrirlo solo).

### Entregas rechazadas {#entregas-rechazadas}

Bajo la fila de una entrega rechazada y aún no sustituida se muestra **quién la rechazó y el
motivo**, y un formulario **«Subir nueva revisión»**. Puede usarlo quien gestiona la entrega y
también la persona que subió la versión rechazada, aunque no tenga permiso de gestión.

### Pendiente de aprobar {#cola-de-revision}

La página **Pendiente de aprobar** (enlazada desde las tarjetas del mismo nombre del Inicio)
reúne lo que espera tu decisión, sea una entrega, un documento o un modelo, **por orden de urgencia**: primero las de actividades
cuyo plazo vence en siete días o menos, luego las que llevan esperando siete días o más y después el
resto. Las que ya tienen el plazo pasado llevan la etiqueta **«Plazo vencido»**. Si te toca aprobar, cada una se puede **aprobar en un clic** o **rechazar** eligiendo un motivo predefinido y, si
se quiere, añadiendo un texto libre. Los motivos los define cada centro en
[Motivos de rechazo](05-administrar-el-centro.md#motivos-de-rechazo). Cada persona ve «Lo mío»; responsabilidad de calidad y
administración pueden alternar a «Todo lo del centro».

Si lo que te toca es una **revisión previa**, los botones son **Confirmar revisión** y **Devolver**: al confirmarla pasa al paso siguiente. Ver
[Circuito de aprobación](07-arbol-documental.md#circuito-de-aprobacion) y [Revisado por](07-arbol-documental.md#revisado-por).

### Decidir varias entregas a la vez {#revisar-varias-entregas}

Quien tiene varias entregas esperándole en una actividad ve, además, un recuadro **«N entregas esperan tu decisión»** con
todas las del curso actual que están en un paso que le toca, cada una con quién la subió, la
fecha y su descarga (en una entrega individual, quién la subió es lo primero que se ve; el grupo o
perfil al que corresponde queda al lado, en un tono más discreto). Todas vienen marcadas: basta con
desmarcar las que no se quieran tocar —o pulsar **Marcar/desmarcar todo**—, escribir si se quiere
un comentario común y pulsar **Aprobar seleccionadas** o **Rechazar seleccionadas**. Rechazar pide
confirmación, porque cada docente recibe un aviso para volver a entregarla. El efecto es el mismo
que decidir una por una: cada entrega avanza un paso, o entra en vigor si era el último; se anota en el registro de actividad y se avisa
a quien la subió.

Si queda alguna pendiente de un curso anterior, aparece aparte, con su curso y sin marcar —para no
aprobarla o rechazarla sin querer junto con las del curso actual—, con su propio **Marcar/desmarcar
todo**.

![Recuadro para decidir en bloque, con las entregas pendientes marcadas y los botones de aprobar y rechazar](img/actividades-revision-bloque.png)

### Cada curso, entregas y completados nuevos {#cada-curso}

Como una actividad se repite cada curso, sus entregas y sus completados cuentan **solo para el
curso en que se hicieron**: al empezar el curso siguiente (según el ajuste
[Inicio del curso académico](10-administrar-la-plataforma.md#curso-academico)), la actividad vuelve
a aparecer pendiente, con las filas de «Mis entregas» vacías y listas para la entrega de ese curso.
Las entregas de cursos anteriores no se borran: siguen en la carpeta de «Documentos». Esa
carpeta muestra por defecto **solo las entregas del curso actual**; si hay entregas de otros cursos,
un desplegable **«Curso:»** encima de la lista permite elegir otro de esos cursos o **«Todos los
cursos»**. El desplegable ofrece siempre el curso actual, y de los anteriores solo los que tienen
alguna entrega. Las entregas de un curso anterior llevan además una etiqueta **«Curso 2025-2026»**
(o el que corresponda) para distinguirlas de las del curso actual, que suelen llevar el mismo
nombre. El **ZIP de la carpeta** descarga exactamente lo que esté seleccionado: si incluye más de un
curso, cada curso va en su propia subcarpeta del ZIP («2025-2026/», «2026-2027/»…). El calendario,
al consultar días de un curso anterior, muestra si la actividad se completó en aquel curso.

Si se vincula a una actividad una carpeta que ya tenía documentos, esos documentos pasan a contar
como entregas del curso en vigor en ese momento.

### Nombre del fichero descargado {#nombre-del-fichero-descargado}

Al descargar una entrega, el nombre del fichero empieza siempre por el **curso académico** al que
corresponde la entrega, seguido del título de la actividad —o de su **prefijo de entrega**, si la
actividad tiene uno configurado (ver [Campos de una actividad](#campos-de-una-actividad))— y del
[nombre del documento](07-arbol-documental.md#revision-activa-historial-y-descarga), separados por
« - » — p. ej. **«2026-2027 - Programación didáctica - Tutor/a.pdf»**, o
**«2026-2027 - PD - Tutor/a.pdf»** con el prefijo «PD». Escribir un guion («-») a solas como prefijo
de entrega quita el título (y cualquier otro prefijo), pero no el curso:
**«2026-2027 - Tutor/a.pdf»**. Si la actividad es de ámbito **individual**, añade también el nombre
de quien la subió al final: **«2026-2027 - Programación didáctica - Tutor/a - García, Ana.pdf»** (o
**«2026-2027 - Tutor/a - García, Ana.pdf»**, con el guion) — al ser una entrega personal, y no
compartida por todo el que tenga el perfil, identifica de un vistazo de quién es cada fichero
descargado. Un documento del árbol que no sea la entrega de ninguna actividad sigue llevando solo su
propio nombre, sin cambios. Cuando la actividad pide una entrega por cada elemento de una lista, el nombre del
documento es la ruta completa de la hoja («Ciencias › Física») o solo su nombre («Física»), según la
opción **Nombre del documento de cada entrega** de la actividad.

Cuando [un elemento lo entregan varios perfiles](#varios-perfiles), el nombre añade también **el perfil**
(y su subperfil) para que los ficheros no se llamen igual: **«2026-2027 - Programación didáctica - FP ›
2ªEV - Jefe/a de Departamento Informática.pdf»**. Va antes del nombre del docente en las entregas
individuales, y solo se añade si la carpeta tiene de verdad otra entrega con el mismo nombre de otro
perfil en el mismo curso.

Esta misma regla se aplica también dentro del **[ZIP de la carpeta](07-arbol-documental.md#revision-activa-historial-y-descarga)**:
en una actividad de ámbito individual, cada entrega lleva el nombre de quien la subió, en vez de
distinguirse solo por un «(2)», «(3)»… añadido al repetirse el nombre del perfil. El propio ZIP
también empieza por el curso que contiene —**«2026-2027 - Programaciones.zip»**—, o por el rango de
cursos si se eligió «Todos los cursos» y hay varios: **«2024-2025 a 2026-2027 - Programaciones.zip»**.

### Retirar o sustituir una entrega propia

Mientras la entrega no se haya aprobado —está **pendiente de aprobar**, o ya se
**rechazó**—, el docente que la subió puede eliminarla con el icono de papelera de su fila, sin
necesidad de ningún permiso sobre la carpeta: es su única entrega y nadie ha dicho la última
palabra sobre ella todavía. La entrega eliminada pasa a la
[papelera](07-arbol-documental.md#papelera). En cuanto se elimina, la fila vuelve a mostrar la zona de
arrastrar-y-soltar en su lugar —lista para subir otra— siempre que el plazo de la actividad siga
abierto; si el plazo ya se cerró, la fila queda vacía y de solo lectura, igual que si nunca se
hubiera llegado a entregar nada. En cuanto una entrega queda **aceptada**, este permiso deja de
aplicarse: a partir de ahí, sustituirla requiere ser responsable de la carpeta (ver
[Permisos sobre una carpeta](07-arbol-documental.md#permisos-sobre-una-carpeta)).

Junto al plazo aparece **«Ir a la carpeta»**, que abre esa carpeta directamente en «Documentos» — salvo que la carpeta en concreto no sea visible para el docente (por sus
restricciones propias o las de alguna de las secciones que la contienen), en cuyo caso el enlace
no se muestra, igual que con los [documentos relacionados](#campos-de-una-actividad).

## Completar una actividad manual {#completar-una-actividad-manual}

![Confirmación al marcar como completada una actividad sin carpeta](img/actividades-completar.png)

Una actividad sin carpeta se completa con el botón **Marcar como completada**, que pide
confirmación antes de darla por hecha (para evitar marcarla sin querer). Una vez completada, un
botón **Deshacer** la revierte sin pedir confirmación —deshacer no tiene el mismo riesgo que
completar por error—. Si el ámbito es **por perfil**, hay un botón de completar independiente por
cada perfil/subperfil que tenga el docente. El botón solo aparece a quien le corresponda la
actividad (ver [A quién se le pide](#campos-de-una-actividad)); al resto no se le ofrece. Una
actividad **con carpeta y autocompletado** no muestra estos botones bajo las entregas: se completa
sola al entregar, y el avance se ve en «N de M entregadas». Una con carpeta pero sin autocompletado
sí los muestra, y quien gestiona la carpeta solo ve los de los perfiles que **tiene** de verdad, no los
de todos.

### Estadísticas y completar por otro docente

Responsable de calidad, equipo directivo/admin. del centro y, si se han elegido, quien tenga uno de
los [perfiles responsables](#campos-de-una-actividad) de la actividad pueden abrir
**Estadísticas**, bajo el botón de completar, con una fila por cada docente al que le corresponde
—toda la plantilla si es general, o solo los perfiles elegidos si está restringida— y su estado:
**Pendiente** o **Completada**.

Quien puede ver esa tabla también puede **Marcar**/**Desmarcar** en ella la completada de
cualquiera de esos docentes directamente, sin esperar a que lo haga él mismo y sin las
restricciones de fecha que sí se aplican al propio docente (ver [Campos de una
actividad](#campos-de-una-actividad), «Fecha de inicio / Fecha de fin»). Queda anotado en el
[registro de actividad](10-administrar-la-plataforma.md#registro-de-actividad).

## Actividades en el calendario

![Detalle de un día del calendario, con una actividad cuyo plazo vence ese día](img/calendario-dia.png)

El [calendario](03-calendario.md) muestra las actividades propias del docente, con enlace directo
a cada una:

- **Actividad con un rango real** (la fecha de inicio y la de fin son distintas): aparece como una
  banda que cubre **todos los días** desde su fecha de inicio hasta su fecha de fin, tanto en la
  cuadrícula mensual como en el detalle de cada día de ese periodo.
- **Actividad de fecha única** (inicio y fin coinciden): se mantiene como una sola marca en esa
  fecha.

En la cuadrícula mensual cada actividad se colorea según su **categoría** —con una franja de color
a la izquierda—, de modo que las actividades de la misma categoría se agrupan visualmente. Las
actividades ya completadas se muestran atenuadas y tachadas.

## Avisos

La [campana de notificaciones](10-administrar-la-plataforma.md#ajustes-disponibles), en la
cabecera, avisa solo de lo que el docente puede hacer ahora mismo —actividades pendientes,
rechazadas, fuera de plazo o vencidas—, de sus tareas de Mejora continua, de los documentos que tiene
por leer y de lo que espera su decisión (nunca de «Pendiente de aprobar en
el centro», que solo se muestra en el Inicio). Lo que está por aprobar, lo
que aún no se ha abierto y lo cerrado no aparece. Lo pendiente de aprobar se agrupa por
actividad, igual que en el Inicio, y se separa según lo que sea: **entregas** de
actividades, **modelos** de documento (una revisión nueva de un modelo, que no es una entrega) y
otros **documentos** del árbol. El recordatorio diario por correo sigue el mismo
criterio: incluye las vencidas o fuera de plazo y las pendientes o rechazadas que vencen pronto. La frecuencia de los
avisos por correo —al instante o en un resumen diario— se configura en
**Ajustes → Avisos por correo**, a nivel global, de centro o personal — ver
[Ajustes disponibles](10-administrar-la-plataforma.md#ajustes-disponibles).

## Permisos, de un vistazo {.tabla-larga}

| Puede... | Docente sin el perfil de la actividad | Docente con el perfil de la actividad | Perfil responsable de la carpeta vinculada, o que aprueba en ella | Responsable de calidad / equipo directivo / admin. |
| ------------ | :-: | :-: | :-: | :-: |
| Ver la actividad en «Todas» (visible por defecto a todo el profesorado) | ✅ | ✅ | ✅ | ✅ |
| Verla en «Mis actividades», el Inicio y el calendario | — | ✅ | según corresponda | ✅ |
| Entregar (con carpeta) / marcar como completada (sin carpeta) | — | ✅ | ✅ | ✅ |
| Retirar o sustituir su propia entrega, mientras esté pendiente o rechazada | — | ✅ (la propia) | ✅ | ✅ |
| Deshacer un completado manual | — | ✅ (la propia) | ✅ | ✅ |
| Aprobar o rechazar una entrega pendiente, una a una o varias a la vez | — | — | ✅ (cuando es su paso) | ✅ |
| Recordar a pendientes | — | — | ✅ | ✅ |
| «Recordar» una sola entrega desde la [tabla de entregas](12-modelos-de-documento.md#tablas-de-entregas) de un documento que rellena (por ejemplo, la jefatura desde su informe) | ✅ (si rellena ese documento) | ✅ (si rellena ese documento) | ✅ | ✅ |
| Ver las estadísticas de completado (actividad sin carpeta) | — | — | ✅ (con perfil responsable de la actividad) | ✅ |
| Marcar/desmarcar la completada de otro docente (actividad sin carpeta) | — | — | ✅ (con perfil responsable de la actividad) | ✅ |
| Crear/editar categorías y actividades | — | — | — | ✅ |
| Recuperar de la papelera lo eliminado | — | — | — | ✅ (responsable de calidad y equipo directivo) |

En una actividad sin carpeta, la tercera columna corresponde a quien tenga uno de sus
[perfiles responsables](#campos-de-una-actividad), no a ningún perfil de una carpeta (no la tiene).

Volver a [Permisos de un vistazo](11-permisos-de-un-vistazo.md) para el resto de la aplicación.
