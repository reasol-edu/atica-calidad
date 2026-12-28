# Documentos

**Documentos** es el corazón del sistema de gestión de la calidad: el lugar donde vive la
documentación del centro, organizada en **secciones** (la estructura, como el índice de una
carpeta física) que contienen **carpetas**, y estas a su vez **documentos** con su historial de
**revisiones**. Aparece en el menú lateral para todo el profesorado — lo que cada docente ve dentro
depende de los permisos que se describen en este capítulo.

No todos los documentos siguen el mismo camino: [El ciclo de vida de un documento](25-ciclo-de-vida.md) ayuda a elegir el tipo y los
compara.

La sección tiene dos pestañas:

- **Todos** — navegar por el árbol, y también donde se crean y configuran las carpetas y se gestionan
  los documentos. Pensada para el uso diario: responsable de calidad, equipo directivo y cualquier
  docente con algún permiso sobre una carpeta concreta.
- **Editar secciones** — la estructura de secciones en sí (crear, renombrar, mover, eliminar,
  restringir por perfil). Solo la ve quien tiene el mismo permiso que da acceso a
  [Responsabilidades](06-responsabilidades.md#acceso): responsable de calidad, equipo directivo /
  administración del centro, o administración de la plataforma.

!!! info "Quién crea qué"
    Crear y configurar una **sección** requiere ese mismo permiso (pestaña **Editar secciones**).
    Crear y configurar una **carpeta** requiere también ese permiso, pero se hace desde la pestaña
    **Todos**, no desde Editar secciones — al fin y al cabo, una carpeta es contenido de una sección, no
    parte de su estructura. Una vez creada, quien sea **responsable** de esa carpeta concreta (ver
    [Permisos sobre una carpeta](#permisos-sobre-una-carpeta) más abajo) puede gestionar su
    contenido, pero no sus ajustes ni su existencia — eso sigue siendo cosa de responsable de
    calidad/administración.

## Secciones (pestaña «Editar secciones») {#secciones-pestana-editar-arbol}

Una sección es un nodo del árbol, con la profundidad que se necesite — igual que las
[listas de Responsabilidades](06-responsabilidades.md#catalogo-del-centro), pero pensada para organizar
documentación en vez de nombres. Por ejemplo:

```
Calidad
├── Documentación general
│   ├── Política de calidad
│   └── Archivo histórico
└── Procesos
    ├── Gestión documental
    └── Auditorías internas
```

![La pestaña «Editar secciones», con la estructura de secciones del centro](img/arbol-editar.png)

Desde **Documentos → Editar secciones** se añaden secciones principales o subsecciones, se renombran, se
reordenan (arrastrando, lo que también permite mover una sección a otro padre) y se eliminan
(bloqueado si tiene subsecciones: hay que vaciarlas primero). Cada sección puede además
**restringirse a uno o varios perfiles/subperfiles** de Responsabilidades, con el mismo selector de
migas de pan que en el resto de la aplicación: si no se restringe a ninguno, la ven todos; si se
restringe, solo la ven quienes tengan asignado alguno de esos perfiles o subperfiles.

!!! warning "Las restricciones no se heredan"
    Una restricción de sección **no** pasa a sus subsecciones. Si «Calidad» está restringida a un perfil, sus subsecciones
    «Documentación general» y «Procesos» siguen siendo visibles para todo el mundo salvo que se
    restrinjan también, cada una por su cuenta. Lo mismo se aplica a las carpetas: la restricción de
    visibilidad de una carpeta no depende de si su sección está restringida, y viceversa.

### Exportar e importar

**Editar secciones → Exportar** descarga la estructura completa de secciones del centro en un fichero
JSON (nombres, jerarquía y restricciones de perfil, por nombre). **Importar** hace el camino
inverso: **sustituye por completo** el árbol de secciones actual por el del fichero — no se puede
deshacer. Las asociaciones a perfiles/subperfiles se reconstruyen buscándolos por nombre; si alguno
ya no existe en el centro, esa asociación concreta se omite y se avisa al terminar. Útil para
replicar la misma estructura documental entre centros, o como copia de seguridad de la estructura
antes de una reorganización grande.

!!! danger "Importar no toca las carpetas"
    Importar sustituye las **secciones**, no las carpetas ni los documentos que cuelgan de ellas.
    Si el fichero importado no incluye (por nombre y posición) una sección que ya tenía carpetas,
    esas carpetas se eliminan junto con la sección — con todos sus documentos y revisiones. Revisa
    bien el resumen de la importación antes de confirmar en un centro que ya tiene documentación
    subida.

## Carpetas (pestaña «Todos») {#carpetas-pestana-ver}

Dentro de cada sección, quien tiene permiso de administración ve un botón **Añadir carpeta**. Cada
carpeta tiene un nombre y varios interruptores/listas independientes que controlan quién puede
hacer qué con ella y qué se puede subir — el desglose de los permisos está en
[Permisos sobre una carpeta](#permisos-sobre-una-carpeta) más abajo. Se abren desde el icono de
ajustes de la carpeta (**⚙ Ajustes de la carpeta**):

- **Organizar por perfil de subida** — si se activa, los documentos de la carpeta se agrupan
  visualmente por el perfil con el que se subieron (ver [Subir un documento](#subir-un-documento)),
  en vez de mostrarse todos juntos.
- **Requiere acuse de lectura** — quien puede ver la carpeta tiene que confirmar que ha leído cada
  documento (ver [Acuse de lectura](#acuse-de-lectura)). No aparece en las carpetas de actividades.
- **Descripción** — texto con formato (negrita, listas, enlaces...) que se muestra sobre el
  contenido de la carpeta a todo el que la vea. Útil para dejar instrucciones o contexto sin tener
  que subirlos como un documento más.
- **Carpeta obsoleta** — oculta la carpeta y todo su contenido para el resto del profesorado, sin
  borrar nada. Solo responsable de calidad/administración pueden volver a verla, activando
  **Mostrar obsoletas** en la cabecera de la sección, y solo ellos pueden revertir el estado. Útil
  para retirar documentación superada sin perder su histórico.
- **Perfiles responsables / de subida / de visibilidad, y quién aprueba** — las cuatro listas que
  determinan los permisos sobre el contenido de la carpeta (ver la siguiente sección).
- **Formatos de fichero aceptados** — restringe lo que se puede subir a la carpeta a uno o varios
  de un conjunto fijo: documento editable (Word, ODT, RTF...), documento no editable (PDF),
  presentación, hoja de cálculo, imágenes o ficheros de texto. Sin ninguno marcado, se acepta
  cualquier formato. Se comprueba por la extensión del fichero o por su tipo, así que basta con
  que uno de los dos encaje.

![Ajustes de una carpeta: interruptores y las cuatro listas de perfiles](img/arbol-carpeta-ajustes.png)

Dentro de una sección, las carpetas se reordenan con las flechas de subir/bajar (o desde el menú
**⋯** en pantallas estrechas) y se renombran o eliminan desde ese mismo menú — eliminar una carpeta
está bloqueado mientras tenga documentos.

### Permisos sobre una carpeta

Cada carpeta tiene cuatro listas independientes de perfiles/subperfiles de
[Responsabilidades](06-responsabilidades.md), cada una con su propio efecto. Una lista vacía se
interpreta de forma distinta según cuál sea:

| Lista | Si está vacía | Si tiene perfiles asignados |
| --- | --- | --- |
| **Responsables** | Nadie (aparte de responsable de calidad/admin) puede gestionar el contenido | Solo quien tenga uno de esos perfiles puede gestionar el contenido |
| **De subida** | Nadie puede subir salvo los responsables | Además de los responsables, quien tenga uno de esos perfiles puede subir documentos nuevos, etiquetados con su propio perfil |
| **De visibilidad** | La carpeta es visible para todo el profesorado | Solo la ven quienes tengan uno de esos perfiles (más responsable de calidad/admin/auditor/a) |
| **Quién aprueba** | Lo que llega a la carpeta entra en vigor al momento | Cada versión nueva espera a que la apruebe alguien con uno de estos perfiles. Se le puede [añadir una revisión previa](#circuito-de-aprobacion) |

Si un perfil está asociado a una lista, en cada una de las cuatro listas puedes elegir el perfil
entero, un elemento intermedio de la lista (que incluye todas las hojas que cuelgan de él) o una
hoja concreta; ver [Elegir un perfil con subperfiles en un permiso](06-responsabilidades.md#elegir-subperfiles-en-un-permiso).

Ser **responsable** de una carpeta da acceso completo a su contenido: subir con cualquier perfil,
renombrar y mover documentos, elegir la revisión activa, editar o eliminar revisiones sueltas, y
aprobar/rechazar. Responsable de calidad y administración del centro son responsables de **todas**
las carpetas, siempre, aunque no aparezcan en ninguna de las listas.

!!! info "Las excepciones: quien sube la última revisión, y su perfil"
    Sin ser responsable de la carpeta, el **docente que subió la revisión activa** de un documento
    conserva dos permisos sobre ese documento concreto: subir una **nueva** revisión, o **eliminar
    el documento entero** (con todo su historial). No puede, en cambio, elegir qué revisión está
    activa, editar o eliminar una revisión suelta, ni ver el historial completo de versiones —
    salvo que además apruebe en esa carpeta o sea responsable.

    Estos dos permisos se extienden además a **cualquier docente que tenga el mismo perfil de
    subida con el que se etiquetó el documento** — no hace falta ser quien lo subió en persona,
    basta con compartir el perfil. Por ejemplo, si «Programación didáctica de Matemáticas» se
    subió con el perfil «Jefatura de Departamento de Matemáticas», cualquier docente con ese
    perfil puede sustituirla o eliminarla, no solo quien la subió la primera vez — útil para que
    un cambio de jefatura de departamento no deje huérfanos los documentos del anterior. Se aplica
    igual dentro de una [actividad](08-actividades.md) de ámbito **por perfil**, ya que su entrega
    es igualmente compartida por todo el perfil.

    La única excepción a esta ampliación es una actividad de ámbito **individual**: ahí varios
    docentes pueden compartir perfil (p. ej. varios tutores con el perfil «Tutor/a») sin compartir
    entrega — cada uno tiene la suya — así que compartir perfil deja de bastar; solo cuenta quien
    subió la entrega en persona (ver
    [Entregas y revisión](08-actividades.md#entregas-y-revision)).

    Ninguno de los dos casos depende de las listas de la carpeta ni requiere ser su responsable.

## Documentos y revisiones

![Contenido de una carpeta: documentos con su estado, incluida una versión pendiente de aprobar](img/arbol-carpeta-contenido.png)

### Subir un documento

Con permiso de subida en una carpeta (responsable o perfil de subida), aparece una zona para
arrastrar ficheros o hacer clic para seleccionarlos (tamaño máximo: 20 MB por fichero y 100 MB por envío, configurable por un administrador; el tipo es
libre salvo que la carpeta tenga configurados **formatos de fichero aceptados**, en cuyo caso se
rechaza cualquier fichero que no encaje en ninguno). Si la carpeta tiene esa restricción, un aviso
**«Formatos aceptados: ...»** aparece encima del listado de documentos, antes de intentar subir
nada. Tras soltarlos, se confirma un nombre y,
si la carpeta tiene **perfiles de subida** configurados, con qué perfil se etiqueta cada uno: quien
es responsable de la carpeta puede elegir libremente entre todos ellos; quien solo tiene permiso de
subida solo puede etiquetar con su propio perfil o subperfil.

En la carpeta de una [actividad](08-actividades.md) no hay zona de subida: en su lugar, un aviso
enlaza con la actividad, porque cada documento de esa carpeta es la entrega de alguien y se sube
desde allí, donde queda registrado para quién es. Una guía, una plantilla o cualquier otro documento
de apoyo se guarda en otra carpeta y se enlaza desde la actividad como
[documento relacionado](08-actividades.md).

Cada documento subido nace con su primera revisión, **versión 1** (o **versión 0**, si el centro numera
así la edición inicial: ver [Número mínimo de revisión](#numero-minimo-de-revision)). Si alguien tiene que
aprobar lo que llega a la carpeta, esa primera versión queda **pendiente de aprobar** hasta que se apruebe
o se rechace (ver [Circuito de aprobación](#circuito-de-aprobacion)); si no, se
activa directamente.

### Redactar un documento en la aplicación {#redactar-un-documento}

Un documento que no necesita un fichero —la definición de un proceso, unas normas de codificación— se puede escribir directamente
aquí. En las carpetas donde puedes subir documentos aparece el botón **Redactar documento**, encima de la zona de subida. No aparece en
la carpeta de una actividad ni en las que no aceptan ficheros PDF.

![Carpeta «Definiciones de proceso»: un documento en vigor con el botón «Editar», otro con la etiqueta «Por revisar», un borrador con «Seguir escribiendo» y, debajo, el botón «Redactar documento»](img/redactar-carpeta.png)

1. Escribe el **nombre** y, si tu centro codifica los documentos, el **código**.
2. En **Empezar con**, elige *En blanco* o uno de los [guiones](#guiones) del centro.
3. Pulsa **Empezar a escribir**.

![Ventana «Redactar un documento»: nombre, código y «Empezar con», con «En blanco» y los guiones «Definición de proceso», elegido, e «Instrucción de trabajo»](img/redactar-nuevo.png)

La barra del editor da títulos de dos niveles, listas, citas, enlaces, alineación, **tablas** e **imágenes** (PNG o JPEG). Los títulos se
numeran solos (1., 1.1…): no escribas tú el número. Dentro de una tabla aparecen los botones para añadir o quitar filas y columnas y para
combinar celdas. Al pulsar una imagen se puede cambiar su ancho y escribir una descripción para quien no puede verla. También se puede
pegar texto desde Word o LibreOffice: se conservan los títulos, las listas y las tablas.

![Editor con el guion «Definición de proceso»: los apartados numerados con su frase de orientación y, con el cursor en la tabla de «Desarrollo», los botones para añadir o quitar filas y columnas](img/redactar-editor.png)

Lo que escribes **se guarda solo**. Si otra persona guarda a la vez, un aviso te lo dice en lugar de pisar sus cambios. **Vista previa en
PDF** enseña cómo quedará, con la marca «BORRADOR».

Mientras no se publica, el documento lleva la etiqueta **«Borrador»** y solo lo ve quien puede editarlo: quien lo empezó y quien gestiona
la carpeta. No sale en las búsquedas ni en los informes. **Descartar** lo envía a la [papelera](#papelera).

Al terminar, en **Cuando esté terminado**:

- **Qué cambia en esta versión** (opcional) queda como descripción de la revisión.
- **Quién lo revisa antes** (opcional) pide a alguien de un perfil que lo mire: ver [Revisado por](#revisado-por).
- **Enviar para aprobar**, o **Publicar** si nadie tiene que aprobar en la carpeta, lo guarda como una revisión más, en PDF y con el
  [encabezado y el pie](12-modelos-de-documento.md#encabezado-y-pie) del centro. Cuando se aprueba, el PDF se genera de nuevo
  con la fecha y el nombre de quien lo aprueba, si el encabezado o el pie los incluyen.

![Recuadro «Cuando esté terminado»: qué cambia en esta versión, quién lo revisa antes, con «Tutor/a (todos)» elegido, y los botones «Descartar» y «Enviar para aprobar»](img/redactar-terminar.png)

![El PDF de un documento aprobado: el encabezado del centro con el código y la revisión, los apartados numerados, la tabla del desarrollo y un pie con quién lo preparó, lo revisó y lo aprobó](img/redactar-pdf.png)

#### Preparar la versión siguiente {#preparar-la-version-siguiente}

Un documento redactado aquí tiene el botón **Editar**, que parte del texto de la versión en vigor. Mientras se escribe, los demás siguen
viendo esa versión y en la fila aparece **«Cambios sin publicar»**. Descartar los cambios deja todo como estaba.

Si la última versión se rechazó, o la devolvió quien la revisaba, **Editar** parte del texto de **esa** versión, para corregirla sin perder
el trabajo. La pantalla dice de qué versión partes, quién la devolvió y el motivo. Si prefieres dejarla de lado, pulsa **Empezar desde la
versión…, en vigor**: sustituye lo que haya en el borrador. La versión en vigor sigue publicada mientras tanto.

![Edición tras una devolución: el aviso «Partes de la versión 2, que devolvió Ana Ruiz Molina», el motivo y el botón «Empezar desde la versión 1, en vigor»](img/redactar-devuelta.png)

- Si hay una versión pendiente de aprobar, hay que esperar a que se resuelva para volver a editar.
- Mientras alguien escribe, o mientras una versión espera a que alguien la [revise antes](#revisado-por), no se puede subir un fichero
  como nueva revisión.
- Si se subió un fichero como última versión, el documento ya no se edita aquí: la siguiente también se sube.

#### Revisado por: que alguien lo mire antes {#revisado-por}

Además del [circuito de la carpeta](#circuito-de-aprobacion), puedes pedir que alguien mire un documento concreto antes de que siga adelante. Vale
para lo que se redacta aquí, para los ficheros que subes y para los modelos; en las entregas de una actividad no se ofrece. En **Quién lo
revisa antes (opcional)** eliges el perfil. Se elige igual que en los
[permisos de una carpeta](#permisos-sobre-una-carpeta): un perfil entero («Tutor/a (todos)»), un elemento intermedio de su lista, que vale por
todo lo que cuelga de él, o un subperfil concreto. Solo salen los que tienen a alguien del curso activo, aparte de ti, que ve la carpeta.

Todas las personas de ese perfil reciben un aviso y encuentran el documento en [Pendiente de aprobar](08-actividades.md#cola-de-revision).
**Basta con que responda una**: pulsa **Confirmar revisión** o **Devolver**, con un motivo, y desaparece de la lista de las demás. Quien la envió no
puede revisarla, aunque tenga el perfil.

![«Pendiente de aprobar» de una de las personas que pueden revisarlo antes: el documento con los botones «Abrir», «Confirmar revisión» y «Devolver», y el recuadro para escribir el motivo de la devolución](img/redactar-revisado-por.png)

- Hasta que alguien responde, el documento lleva la etiqueta **«Por revisar»** y **nadie puede aprobarlo ni rechazarlo**.
- Si se confirma, empieza el circuito de la carpeta; si no lo tiene, entra en vigor.
- Si se devuelve, la versión queda rechazada y su autor o autora recibe el motivo. Si está redactada aquí, con **Editar** puede
  [corregirla](#preparar-la-version-siguiente); si es un fichero, sube otra versión.
- Quien la envió, y quien gestiona el documento, puede **cambiar o quitar** el perfil mientras nadie haya respondido, con el icono de
  persona de la fila.
- Cuenta quien tiene el perfil en cada momento. Si se queda sin nadie, la etiqueta dice **«Sin quien lo revise»**: elige otro perfil o quítalo.
- Al enviar la versión siguiente de un documento redactado aquí se propone el mismo perfil.

El historial de versiones guarda qué persona lo revisó y cuándo. Los campos `{revisado_por}` y `{fecha_revisado}` ponen su nombre y la
fecha en el encabezado o el pie.

### Guiones {#guiones}

Un **guion** es un texto de partida: los apartados que se repiten en un tipo de documento, con una frase que orienta en cada uno. Se
**copia** al empezar a escribir y ahí termina su papel: cambiar o eliminar un guion no afecta a lo que ya está escrito.

Responsable de calidad, equipo directivo y administración los preparan en **Documentos → Gestionar guiones**: crear, editar, duplicar,
ordenar, desactivar (deja de ofrecerse) y eliminar. **Cargar los de ejemplo** añade «Definición de proceso», que sirve para procesos y
subprocesos. Los guiones no llevan imágenes.

![Pantalla «Guiones»: la lista con «Definición de proceso» e «Instrucción de trabajo», los iconos para ordenar, duplicar, desactivar y eliminar, y «Cargar los de ejemplo»](img/redactar-guiones.png)

!!! info "¿Guion o modelo de documento?"
    Un **guion** solo ayuda a empezar a escribir un documento, que después es libre. Un
    [**modelo de documento**](12-modelos-de-documento.md) es un formulario: tiene campos que otras personas rellenan en la entrega de una
    actividad, y sus datos se pueden reunir y comparar. Para la definición de un proceso, un guion; para la memoria que
    entrega cada departamento, un modelo.

### Subir una nueva revisión

Desde el documento, quien puede gestionarlo (responsable de la carpeta, o el docente que subió la
revisión activa) arrastra un nuevo fichero al recuadro **«Para subir una nueva versión, arrastra el
fichero aquí o haz clic para seleccionarlo»**, dentro del panel de versiones (icono de reloj). El
número de versión se incrementa automáticamente; no puede coincidir con el de otra revisión ya
existente del mismo documento — la aplicación lo impide con un aviso claro.

### Número mínimo de revisión {#numero-minimo-de-revision}

Muchos sistemas de calidad numeran la edición inicial de un documento como **revisión 0** y la
primera modificación como **revisión 1**; otros empiezan en 1. Cada centro lo decide con el ajuste
**«Número mínimo de revisión de un documento»** (categoría **Documentos**), que admite **0** o **1**
(por defecto, 1) y puede fijarse para todos los centros en **Administración → Ajustes globales** o
para uno solo en **Centro educativo → Ajustes del centro** (un valor global bloqueado se impone).
El número mínimo hace tres cosas:

- es la **versión que se propone** al subir un documento nuevo (y la que reciben las entregas de
  actividades), de modo que con 0 la primera revisión es la «v0»;
- es el **mínimo que admiten los campos de versión**: al elegir a mano el número de una nueva
  revisión o al corregirlo en un panel de versiones, un número menor se rechaza con un aviso, y un
  campo en blanco nunca se toma por 0;
- no toca lo que ya existe: los documentos y revisiones con otro número siguen como están, y una
  revisión «v0» sigue siendo editable aunque el centro suba después el mínimo a 1. La siguiente
  revisión sigue siendo «la más alta más uno».

![Panel de versiones de un documento: historial de revisiones aprobadas y zona para subir una nueva](img/arbol-revisiones.png)

### Circuito de aprobación {#circuito-de-aprobacion}

El **circuito** es la lista de pasos por los que pasa una versión antes de entrar en vigor. Es el mismo para todo lo que llega a la carpeta:
ficheros subidos, documentos redactados aquí, modelos y entregas.

Por defecto no hay ninguno: lo que se sube entra en vigor. En los ajustes de la carpeta (icono de rueda dentada), elige en **Quién aprueba**
uno o varios perfiles: a partir de entonces, cada versión espera a que una de esas personas la apruebe.

Si antes tiene que mirarla otra persona, pulsa **Añadir revisión previa** y elige su perfil. Puedes añadir varias; se deciden en orden.

![Ajustes de una carpeta: «Revisión previa» con el perfil «Orientador/a», «Quién aprueba» con «Jefe/a de Estudios» y el botón «Añadir revisión previa»](img/arbol-circuito.png)

- En cada paso **decide una sola persona** de las que tienen el perfil.
- **Revisar** confirma que el contenido es correcto; **aprobar** lo da por bueno. El último paso siempre aprueba.
- Quien prepara una versión **no puede revisarla**, aunque tenga el perfil, pero **sí aprobarla**. Se cambia, paso a paso, en
  **Opciones de este paso**. Subirla no la aprueba: hay que hacerlo después.
- **Solo quien tenga el perfil asociado al elemento del documento** limita un paso: por ejemplo, a la jefatura del departamento de cada
  materia. Si el documento no tiene elemento, decide cualquiera con el perfil.
- Cambiar el circuito afecta a lo que se envíe después. Lo que ya espera sigue con los pasos que tenía.

Quien tiene que decidir recibe un aviso y lo encuentra en [Pendiente de aprobar](08-actividades.md#cola-de-revision).

#### Decidir una versión pendiente {#revisar-una-version-pendiente}

En el panel de versiones, o en «Pendiente de aprobar», cada persona ve los botones cuando le llega el turno: **Confirmar revisión** o
**Devolver** si le toca revisar; **Aprobar** o **Rechazar** si le toca aprobar. El panel enseña todos los pasos, quién decidió cada uno y cuándo.

- Aprobar el último paso convierte la versión en la **[revisión activa](#revision-activa-historial-y-descarga)** del documento.
- Devolverla o rechazarla **en cualquier paso** termina el circuito: la versión queda rechazada, con su motivo, en el historial. La siguiente
  empieza desde el primer paso.
- Lo que ya se ha decidido no se cambia. Para retirar una versión en vigor, elige otra como activa.
- Si nadie tiene ya el perfil de un paso, o el perfil se eliminó, lo decide **quien gestiona la carpeta**. También puede hacerlo si urge, salvo
  que haya preparado la versión y el paso no lo permita.

### Revisión activa, historial y descarga

El icono de descarga de cada documento baja siempre su **revisión activa**; si todavía no tiene
ninguna (primera versión aún pendiente), el documento se muestra como «Pendiente» en su lugar. El
fichero descargado usa el **nombre del documento**, no el del fichero original que se subió —
conservando su extensión. Si el documento es la entrega de una actividad, el nombre lleva delante
el título de la actividad — ver [Nombre del fichero descargado](08-actividades.md#nombre-del-fichero-descargado).

Si la revisión es un **PDF o una imagen** (PNG, JPG, GIF o WebP), al lado del icono de descarga aparece un
**ojo («Ver en el navegador»)**: abre el fichero en una pestaña nueva, sin descargarlo, para echarle un
vistazo antes de decidir si lo necesitas. Lo mismo vale para cada versión del historial. Con cualquier otro
formato (Word, Excel…) solo está la descarga. Ver un documento queda anotado en el registro de actividad
como «Revisión consultada en el navegador».

El enlace **«Descargar la carpeta (ZIP)»**, encima de la lista de documentos, empaqueta de una vez
la revisión activa de todos los documentos de la carpeta (los que aún no tienen revisión activa
quedan fuera). Cada fichero dentro del ZIP lleva el mismo nombre que tendría al descargarse suelto
—incluida la regla de las entregas de una actividad, ver arriba— así que, en una actividad de
ámbito individual, el ZIP distingue igual de bien la entrega de cada docente. Si la carpeta está
**organizada por perfil de subida**, dentro del ZIP cada perfil es una subcarpeta con su nombre
—los caracteres que no valen en un nombre de fichero se sustituyen por `_`—, y los documentos sin
perfil van en la raíz del archivo. En la carpeta de una actividad, el ZIP contiene solo el curso
académico seleccionado encima de la lista (el actual, por defecto) y, si se eligen varios cursos,
cada uno va en su propia subcarpeta, con las de perfil dentro — ver
[Cada curso, entregas y completados nuevos](08-actividades.md#cada-curso).

Quien es responsable de la carpeta (o decide en su circuito, para poder hacerlo con
conocimiento del histórico) puede abrir el **historial completo de revisiones**: fecha, quién la
subió, su estado (activa / pendiente / aprobada / rechazada) y acciones para elegir cuál es la
activa, editar los metadatos de una revisión o eliminarla individualmente. El resto —incluido quien
solo tiene el permiso de excepción por haber subido la última versión— ve un aviso indicándole que
solo el responsable puede consultar el historial.

### Renombrar, mover y eliminar documentos

Renombrar un documento, moverlo a otra carpeta de la misma sección (con un selector, no
arrastrando) y reordenar manualmente el contenido de una carpeta requiere ser responsable de esa
carpeta. Al editar el nombre, fuera de las carpetas de actividades, se puede fijar también la
**fecha de próxima revisión** del documento: cuándo toca comprobar que sigue vigente. El documento
la muestra junto a su nombre —en ámbar durante los 30 días anteriores y en rojo cuando ya ha
pasado—, aparece en los [informes](04-informes.md) de listado maestro y de revisiones y, una vez
por semana, quien es responsable de la carpeta recibe un correo con los documentos que tiene
pendientes de revisar (ver
[Ajustes disponibles](10-administrar-la-plataforma.md#ajustes-disponibles)). Si la carpeta no tiene
responsables, el correo lo reciben las personas responsables de calidad del centro.

**Eliminar el documento completo**, con todo su historial de revisiones, sí está permitido también a
quien subió su revisión activa, aunque no sea responsable (ver
[la excepción de arriba](#permisos-sobre-una-carpeta)). El documento no se borra en el acto: pasa a
la [papelera](#papelera), desde donde se puede recuperar tal como estaba. Eliminar una revisión
suelta, en cambio, la borra directamente.

## Acuse de lectura {#acuse-de-lectura}

Algunos documentos no basta con publicarlos: hay que asegurarse de que el profesorado los ha leído
(la política de calidad, un protocolo, unas normas de convivencia…). Para eso, activa **Requiere
acuse de lectura** en los ajustes de su carpeta.

- **Quién debe leerlos:** los docentes del curso activo que pueden ver la carpeta, salvo quien subió
  la versión en vigor. Si la carpeta o alguna de sus secciones está restringida a unos perfiles,
  solo deben leerlos quienes los tengan.
- **Qué se confirma:** la versión en vigor. Cuando haya una nueva, habrá que volver a confirmar la
  lectura.
- **Cómo se confirma:** cada documento pendiente muestra **Por leer** y un botón **Confirmar
  lectura**; al pulsarlo pasa a **Leído el …**. Mientras quede alguno, sale como una tarea más
  («Leer: …») en **Tus próximos pasos** del Inicio, en **Mis actividades** y en la campana, con
  enlace al documento. No hace falta crear además una actividad para pedir la lectura.

![Un documento con acuse de lectura, pendiente de leer: «Por leer» y el botón «Confirmar lectura»](img/lectura-confirmar.png)

![«Tus próximos pasos» del Inicio, con el documento por leer bajo «Sin fecha límite»](img/lectura-panel.png)

Quien gestiona la carpeta ve junto a cada documento **Leído X/Y**; al pulsarlo aparece quién lo ha
leído (con la fecha) y quién no. El informe [Acuses de lectura](04-informes.md#acuses-de-lectura)
reúne lo mismo para todos los documentos del centro, en PDF o Excel.

![Quién ha leído un documento y quién no](img/lectura-estado.png)

En la captura, junto al nombre del documento aparece también la etiqueta ámbar **«Revisar antes del
13/11/2026»**: es su [fecha de próxima revisión](#renombrar-mover-y-eliminar-documentos), a menos de 30
días.

## Papelera

Los documentos (con todas sus versiones) y las actividades (con sus completados) que se eliminan
pasan a **Papelera**, en el menú lateral. Allí se ve qué se eliminó, dónde estaba, quién lo eliminó
y cuándo, y la fecha en que se borrará para siempre. Cada elemento tiene dos botones:
**Recuperar**, que lo devuelve a su sitio tal como estaba, y **Eliminar definitivamente**, que pide
confirmación.

![La papelera, con un documento y una actividad eliminados](img/papelera.png)

- **Quién la ve:** la dirección y la persona responsable de calidad del centro (quien puede gestionar
  [Responsabilidades](06-responsabilidades.md)). Un docente que elimina algo por error debe pedirles
  que lo recuperen.
- **Cuánto tiempo:** 30 días por defecto. Se configura con el ajuste «Días en la papelera», a nivel
  global y de cada centro (ver
  [Ajustes disponibles](10-administrar-la-plataforma.md#papelera)). Con 0, la papelera no se vacía
  sola: lo eliminado se queda hasta que alguien lo recupere o lo elimine definitivamente.
- **Carpetas y categorías:** si se elimina la carpeta o la categoría que contenía algo que está en
  la papelera, eso se borra también.
- **Modelos de documento en uso:** no se pueden eliminar, ni solos ni con su carpeta o su sección (ver
  [Eliminar o retirar un modelo](12-modelos-de-documento.md#eliminar-o-retirar-un-modelo)).
- **Actividades recuperadas:** vuelven enlazadas a su carpeta de entregas si sigue libre. Si otra
  actividad la ha ocupado mientras tanto, vuelven sin carpeta, y se avisa para asignarle una desde
  «Editar».

## Navegar por «Documentos»

![El índice lateral y varias carpetas abiertas a la vez](img/arbol-carpeta-contenido.png)

En pantallas anchas, un **índice** fijo a la izquierda muestra toda la estructura de secciones del
centro de un vistazo (solo las que cada docente puede ver), con la sección actual resaltada; tocar
cualquiera lleva directamente a ella, sin tener que volver antes a «Todas las secciones». Se ensancha o se
estrecha arrastrando el borde entre el índice y el contenido, y el botón redondo sobre ese mismo
borde lo oculta del todo (o lo vuelve a mostrar) sin perder el ancho elegido — la aplicación
recuerda ambas cosas para la próxima vez, en este navegador. En pantallas estrechas no aparece: ahí
se navega con las migas de pan de siempre.

Dentro de una sección, se pueden tener **varias carpetas abiertas a la vez** — abrir una no cierra
las demás — para comparar el contenido de dos carpetas sin ir abriendo y cerrando.

La aplicación recuerda, por centro, **la última sección que se visitó**: entrar en «Documentos» desde el menú lateral lleva directamente ahí en vez de a «Todas las secciones». Basta con volver
ahí para que deje de recordarla.

### Accesos rápidos en «Todas las secciones»

![«Todas las secciones» de «Documentos», con «Pendientes de leer» y «Actualizados recientemente» encima de las secciones](img/arbol-raiz-accesos.png)

En **Todas las secciones**, encima de las secciones, aparecen dos listas cortas (solo si tienen algo):

- **Pendientes de leer** — los documentos con acuse de lectura que aún no has confirmado, los mismos
  que muestra el inicio. Con el número de pendientes junto al título.
- **Actualizados recientemente** — los cinco documentos con la versión aprobada más nueva del centro
  que puedes abrir. No incluyen las entregas de actividades (se siguen en Actividades) ni las
  carpetas obsoletas.

Tocar un documento te lleva a su carpeta y lo resalta, igual que un resultado de búsqueda. Al entrar
en una sección desaparecen.

## Buscar en «Documentos»

![Resultados de la búsqueda global, agrupados en Secciones, Carpetas y Documentos, con las coincidencias resaltadas](img/arbol-busqueda-global.png)

Hay tres formas de buscar, cada una para un caso distinto (cada buscador lleva su nombre, que un
lector de pantalla anuncia, y el de la sección explica su alcance al pasar el ratón):

- **Búsqueda global** (encima del árbol, en la pestaña Todos) — busca en **todo** el árbol del
  centro: secciones, carpetas y documentos por nombre, y además el perfil de subida y el nombre de
  quien subió la revisión activa de cada documento. A partir de dos letras, los resultados
  sustituyen a la miga de pan, agrupados en **Secciones**, **Carpetas** y **Documentos**; tocar uno
  te lleva directamente a esa sección/carpeta. Al tocar un documento no se abre su panel de
  versiones: el documento se resalta con un parpadeo suave para que lo localices de un vistazo entre
  el resto del contenido de la carpeta.
- **Búsqueda local de la sección** (junto a los botones de mostrar obsoletas y añadir carpeta) —
  filtra el contenido ya cargado de la sección actual, con las mismas coincidencias que la global
  (nombre de carpeta, de documento, perfil y docente), además del **subperfil** exacto con el que se
  subió. Al escribir, todas las carpetas de la sección se despliegan automáticamente para que no se
  pierda ningún resultado, y el texto que coincide se resalta en amarillo. Si la coincidencia es el
  nombre de la propia carpeta, se muestran todos sus documentos, no solo los que coinciden por su
  propio nombre.
- **Paleta de comandos** (**⌘K** / **Ctrl+K**, desde cualquier pantalla) — la misma búsqueda global,
  accesible sin estar ya en «Documentos». Muestra primero lo que te afecta a diario: las
  **actividades** (las que tienes pendientes de hacer, antes que las demás), sus categorías y los
  documentos; después lo que hay dentro de los documentos (ver abajo), las **fichas, acciones,
  indicadores y auditorías** de [Mejora continua](09-mejora-continua.md) que puedes abrir, las
  carpetas, las secciones y los docentes. Ver
  [Buscar con la paleta de comandos](https://github.com/reasol-edu/atica-calidad/blob/main/docs/cheatsheets/busqueda-rapida.md).

### Buscar dentro de los documentos {#buscar-dentro-de-los-documentos}

![La paleta de comandos con «tutoría acogida»: el grupo «En el contenido» muestra el Acta ETCP nº1 y el plan de acción tutorial de 1º ESO A, cada uno con el fragmento donde aparecen las dos palabras resaltadas y, debajo, la casilla «Incluir cursos anteriores»](img/arbol-busqueda-contenido.png)

Además de por el nombre, la paleta encuentra un documento por **lo que está escrito en él**. Los
resultados salen en el grupo **«En el contenido»**, con el nombre, el lugar donde está y un
fragmento del texto con las palabras buscadas resaltadas. Hay que escribir al menos una palabra de
**3 letras** y el documento tiene que contenerlas **todas** (sin importar mayúsculas ni tildes: «educacion»
encuentra «Educación»).

- **Qué se lee.** PDF que llevan su texto (los exportados desde un procesador de textos o un
  formulario), documentos de Word, hojas de cálculo y presentaciones (`.docx`, `.xlsx`, `.pptx`),
  sus equivalentes de LibreOffice (`.odt`, `.ods`, `.odp`) y ficheros de texto (`.txt`, `.md`,
  `.csv`). **No** se leen los formatos antiguos de Office (`.doc`, `.xls`, `.ppt`) ni, por defecto,
  las imágenes ni un **PDF escaneado**: es una fotografía de una página, sin texto dentro. Esos
  documentos se encuentran solo por su nombre. Si no aparece lo que esperas, comprueba antes que no
  sea un escaneo. La administración de la plataforma puede activar, de forma **opcional**, el
  [OCR](10-administrar-la-plataforma.md#ocr-documentos-escaneados), que lee también los PDF
  escaneados y las imágenes (PNG, JPEG, TIFF); un escaneo largo tarda un tiempo en estar completo,
  pero lo ya leído se puede buscar.
- **Qué versión.** Solo la **revisión en vigor** de cada documento: una versión pendiente de aprobar
  bueno o una anterior no se buscan.
- **Quién lo ve.** Lo mismo que al navegar: nunca sale un documento (ni un trozo de su texto) de una
  carpeta que no puedes abrir, ni la entrega de una actividad oculta. También se buscan los ficheros
  adjuntos a las fichas, acciones y auditorías de Mejora continua que puedes abrir.
- **Cursos anteriores.** Por defecto solo se buscan los documentos del árbol y las entregas del curso
  actual de cada actividad. La casilla **«Incluir cursos anteriores»** de la paleta añade las
  entregas de cursos pasados (el resultado indica su curso y se abre en la carpeta, ya en ese curso)
  y, para quien gestiona los documentos del centro, las carpetas retiradas.
- **Documentos recién subidos.** El texto lo lee el proceso de segundo plano (el mismo que envía los
  correos), así que un documento nuevo tarda unos segundos en poder encontrarse y, justo después de
  actualizar la aplicación por primera vez, los ya existentes se leen poco a poco durante unos
  minutos. El administrador puede ver el avance en
  [Estado del sistema](10-administrar-la-plataforma.md#estado-del-sistema).

## Permisos, de un vistazo {.tabla-larga}

| Puede... | Docente sin perfil sobre la carpeta | Docente con perfil de subida | Docente que subió la última revisión, o comparte su perfil de subida² | Perfil responsable de la carpeta / perfil que aprueba | Responsable de calidad / equipo directivo / admin. |
| ------------ | :-: | :-: | :-: | :-: | :-: |
| Ver la sección/carpeta (si no está restringida) | ✅ | ✅ | ✅ | ✅ | ✅ |
| Ver la sección/carpeta (si está restringida a otros perfiles) | — | — | — | según corresponda | ✅ |
| Descargar la revisión activa | ✅¹ | ✅¹ | ✅¹ | ✅ | ✅ |
| Descargar la carpeta entera en ZIP | ✅¹ | ✅¹ | ✅¹ | ✅ | ✅ |
| Subir un documento nuevo | — | ✅ (con su propio perfil) | — | ✅ (con cualquier perfil) | ✅ |
| [Redactar un documento](#redactar-un-documento) nuevo | — | ✅ (con su propio perfil) | — | ✅ (responsable) | ✅ |
| Editar un documento redactado en la aplicación | — | — | ✅ | ✅ (responsable) | ✅ |
| Confirmar o devolver una versión que tu perfil tiene que [revisar antes](#revisado-por) | ✅ (con ese perfil) | ✅ (con ese perfil) | ✅ (con ese perfil) | ✅ (con ese perfil) | ✅ (con ese perfil) |
| Gestionar los [guiones](#guiones) | — | — | — | — | ✅ |
| Subir una nueva revisión de un documento existente | — | — | ✅ | ✅ | ✅ |
| Eliminar el documento completo | — | — | ✅ | ✅ | ✅ |
| Ver el historial completo de revisiones | — | — | — | ✅ | ✅ |
| Elegir la revisión activa / editar o eliminar una revisión suelta | — | — | — | ✅ (responsable) | ✅ |
| Decidir un paso del [circuito de aprobación](#circuito-de-aprobacion) | — | — | — | ✅ (si el paso es de su perfil, o es responsable) | ✅ |
| Renombrar, mover o reordenar documentos | — | — | — | ✅ (responsable) | ✅ |
| Crear/configurar carpetas, restringir secciones | — | — | — | — | ✅ |

¹ Siempre que la sección/carpeta le sea visible.

² La ampliación a «quien comparte el perfil» no aplica en una actividad de ámbito individual — ver
[Permisos sobre una carpeta](#permisos-sobre-una-carpeta) más arriba.

Volver a [Permisos de un vistazo](11-permisos-de-un-vistazo.md) para el resto de la aplicación.
