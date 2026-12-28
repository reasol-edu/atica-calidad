# Administrar la plataforma

Este capítulo es para quien tiene el rol de **administrador global** (`ROLE_ADMIN`): acceso a la
sección **Administración**, con gestión de todos los centros alojados en el servidor.

## El panel de administración

**Administración**, al final del menú lateral, es la portada de este capítulo: una tarjeta por cada
área (docentes, centros, registro de actividad, copias de seguridad, estado del sistema y, siempre la
última, los ajustes) con un resumen de lo que gestiona y, en cada una, una línea de estado: las cifras de docentes y centros,
cuántos ajustes globales tienen un valor propio («1 ajuste con valor propio», o «Todos los ajustes tienen
su valor por defecto»), cuándo se escribió el último registro de actividad, el aviso de la última copia
de seguridad y la señal del proceso de segundo plano.

![Panel de administración con las tarjetas Docentes (35 registrados, 35 activos, 1 administrador), Centros educativos (2), Registro de actividad, Copias de seguridad, Estado del sistema y, la última, Ajustes globales](img/plataforma-panel.png)

### Centros educativos

**Administración → Centros educativos** lista todos los centros del servidor. Desde aquí se crean
centros nuevos, se edita su código/nombre/localidad y se asigna su equipo directivo (docentes con
acceso a la administración de ese centro concreto, sin necesidad de ser administradores globales).

![Listado de centros educativos: código, nombre, localidad y curso activo de cada uno, con los botones Editar y Eliminar](img/plataforma-centros.png)

Al pulsar **Editar** se abre la ficha del centro: el **código de centro** (el código oficial, que
lo identifica), el nombre, la localidad y el **equipo directivo**, un selector donde se
buscan docentes por nombre (hacen falta al menos dos caracteres). Quien figure ahí gestiona ese
centro —docentes, cursos, responsabilidades— sin ser administrador global.

![Ficha del IES Ada Lovelace: código, nombre, localidad y equipo directivo (Javier Morales Peña), con la zona de peligro para eliminar el centro](img/plataforma-centro-editar.png)

La **zona de peligro** del final elimina el centro con **todos** sus datos: documentos, actividades,
listas y perfiles. No se puede deshacer, así que conviene hacer antes una
[copia de seguridad](#copias-de-seguridad).

Al crear un centro (desde aquí o con `app:create-educational-centre`/`app:load-demo-data` por
consola) se le crean automáticamente tres raíces vacías en [Responsabilidades →
Catálogo del centro](06-responsabilidades.md#catalogo-del-centro): **Departamento**, **Grupo** y **Materia**, listas para
rellenar. Sus nombres salen de una única traducción (`responsibilities.lists.default_roots`, en
`translations/admin.es.yaml`) separada por punto y coma, así que se pueden añadir, quitar o
renombrar sin tocar código.

### Docentes

**Administración → Docentes** gestiona el listado global de docentes del servidor: alta, edición,
baja, modo de acceso (contraseña o autenticación externa) y forzado de cambio de contraseña.

![Listado global de docentes del servidor: nombre, usuario, correo y, en cada fila, los botones Editar, Acceder como y Eliminar](img/plataforma-docentes.png)

La ficha de un docente (**Editar**) reúne todo lo que se puede decidir sobre su cuenta: nombre y
apellidos, **nombre de usuario**, correo, **modo de acceso** (contraseña propia o usuario IdEA de
Séneca), la contraseña (en blanco para no cambiarla), si se le **fuerza el cambio de contraseña**, si
es **administrador global** y si la cuenta está **activa**. Una cuenta inactiva no puede iniciar
sesión, se le cierra la que tuviera abierta y deja de recibir avisos por correo; es lo que conviene usar en lugar de eliminar la cuenta cuando un docente se marcha.

![Ficha de la docente «Barrios Gil, Mónica»: modo de acceso, contraseña, forzar cambio, administrador global, cuenta activa y zona de peligro](img/plataforma-docente-editar.png)

#### Acceder como otro docente {#acceder-como}

El botón **Acceder como** de cada fila abre la aplicación **tal y como la ve ese docente**: su
inicio, sus actividades pendientes, sus permisos. Sirve para reproducir lo que cuenta alguien («no
me sale la carpeta», «no me deja subir») sin pedirle su contraseña. Mientras dure, el menú lateral
muestra un aviso con **«Suplantando a»** y su usuario, y el botón **Volver al usuario original**
termina la suplantación.

![Inicio visto como la docente «e.cabrera»: en la parte inferior del menú lateral, el aviso «Suplantando a e.cabrera» y el botón «Volver al usuario original»](img/plataforma-suplantacion.png)

!!! warning "Lo que se haga como ese docente cuenta como suyo"
    Las acciones —marcar una actividad como hecha, subir un documento...— quedan a nombre del
    docente suplantado. El [registro de actividad](#registro-de-actividad) sí distingue el origen:
    guarda el inicio y el fin de cada suplantación y marca cada entrada con «suplantado por» y el
    usuario real. Úsalo solo para diagnosticar y avisa al docente si has tenido que cambiar algo.

#### Forzar cambio de contraseña

Al editar un docente, activa **«Forzar cambio de contraseña»** para que deba establecer una nueva
contraseña en su próximo acceso — útil tras crear una cuenta o si se sospecha que la contraseña
actual se ha visto comprometida. No aplica a cuentas con autenticación externa.

## Correo electrónico del servidor {#correo-electronico-del-servidor}

### Activar el correo

Por defecto, la aplicación descarta los correos automáticos (`MAILER_DSN=null://null`). Para
activarlos, configura un transportador real en `.env.local`:

```bash
MAILER_DSN=smtp://usuario:clave@servidor:587
MAILER_FROM=no-responder@tudominio.es
```

En producción, configura también `DEFAULT_URI` para que los enlaces de los correos apunten a la URL
pública de la aplicación.

### Envío asíncrono

Los correos se encolan y los procesa el worker (Messenger) en segundo plano — ver
[Correos en cola (Messenger)](#correos-en-cola-messenger). Si el worker no está en marcha, los
correos quedan pendientes de entrega hasta que se arranque.

## Sistema de ajustes

Los ajustes de la aplicación tienen hasta tres niveles: **global** (todo el servidor, en
**Administración → Ajustes globales**), **de centro** (**Centro educativo → Ajustes del centro**) y, si
aplica, **personal** (**Mi perfil → Ajustes**, accesible a cualquier docente desde el menú
lateral). Un valor de un nivel más específico sobrescribe al de un nivel más general, salvo que
este último esté **bloqueado**.

Cuando hay varias categorías (en los ajustes globales hay muchas), encima de la lista aparece un **índice**
con un botón por categoría que lleva directo a ella, sin recorrer toda la página.

### Bloqueo de ajustes {#bloqueo-de-ajustes}

Un administrador global puede bloquear un ajuste en **Administración → Ajustes globales**: el valor
bloqueado se aplica entonces a todos los centros (y docentes) sin que puedan sobrescribirlo. Un
equipo directivo puede, del mismo modo, bloquear un ajuste de su centro para que no lo sobrescriba
el profesorado, si el ajuste lo permite a nivel de centro.

## Ajustes disponibles {#ajustes-disponibles}

Las capturas de esta sección son de **Administración → Ajustes globales**, el nivel más general: cada
ajuste muestra su descripción, el control para cambiarlo y, a la derecha, un **candado** que lo
bloquea para los niveles inferiores (ver [Bloqueo de ajustes](#bloqueo-de-ajustes)). Los controles
que muestran «Por defecto (…)» o un valor en gris están sin tocar: usan el valor que trae la
aplicación, que se indica entre paréntesis.

### Modo mantenimiento {#modo-mantenimiento}

![Sección «Mantenimiento» de los ajustes globales: los ajustes «Modo mantenimiento» y «Avisar de versiones nuevas», ambos con «Por defecto (Desactivado)»](img/plataforma-ajustes-mantenimiento.png)

**Modo mantenimiento** (en **Administración → Ajustes globales**, categoría **Mantenimiento**) cierra
la aplicación a todo el mundo salvo a los **administradores globales**. Sirve para trabajar sin que
nadie se encuentre datos a medias: antes de [actualizar](#actualizacion), de restaurar una
[copia de seguridad](#copias-de-seguridad) o de cualquier otra intervención delicada. Es un ajuste
**solo global**: no existe a nivel de centro ni personal, porque afecta a todos los centros del
servidor. Viene **desactivado** y se activa y desactiva eligiendo **Activado** o **Desactivado** en el
desplegable; el cambio se guarda al instante y rige desde la petición siguiente.

Mientras está activado:

- **Los administradores globales** siguen trabajando con normalidad. En la parte superior de cada
  pantalla ven un aviso ámbar —**«Modo mantenimiento activado»**— con un enlace a los ajustes para
  desactivarlo, de modo que no se quede puesto por descuido.

  ![Pantalla de Administración vista por un administrador global con el modo mantenimiento activado: una franja ámbar «Modo mantenimiento activado. El resto del profesorado no puede acceder a la aplicación mientras esté así. Desactivarlo en Ajustes globales»](img/plataforma-mantenimiento-aviso.png)

  Un administrador que usa [Acceder como](#acceder-como) para ver la aplicación como otro docente
  conserva el acceso: cuenta quien suplanta, no el docente suplantado.
- **El resto del profesorado**, tenga o no la sesión iniciada, recibe la página
  **«Aplicación en mantenimiento»** (respuesta HTTP 503) en cualquier dirección de la aplicación. Si
  tenía la sesión abierta, la página ofrece **Cerrar sesión**.

  ![Página «Aplicación en mantenimiento» que ve un docente: sobre un fondo oscuro con círculos y rombos, dos engranajes entrelazados (uno ámbar y otro verde), la etiqueta «Mantenimiento», el título, el texto «solo pueden entrar los administradores de la plataforma», tres puntos de progreso y el botón Cerrar sesión](img/plataforma-mantenimiento-pagina.png)

  Es una página animada, con el mismo estilo que las de error: los dos engranajes giran en sentidos
  contrarios, unos anillos laten a su alrededor, los círculos del fondo se desplazan suavemente con
  el ratón y los tres puntos parpadean en cadena. Quien tenga activada en su sistema la opción de
  «reducir movimiento» la ve sin animaciones.
- **Quien aún no ha iniciado sesión** llega a la pantalla de acceso, que lo explica en un aviso
  encima del formulario: la aplicación está en mantenimiento y solo pueden entrar los administradores.
  El acceso (y la salida) sigue abierto precisamente para que ellos puedan entrar. Un docente que no
  sea administrador puede iniciar sesión, pero se encuentra a continuación la página de
  mantenimiento.

  ![Pantalla de acceso con un aviso ámbar sobre el formulario: «La aplicación está en mantenimiento: solo pueden entrar los administradores de la plataforma»](img/plataforma-mantenimiento-login.png)

Se bloquea **todo** lo demás, también lo que no es una página: las actualizaciones de los
componentes interactivos de la pantalla y el **calendario de suscripción** (las aplicaciones de
calendario que lo tengan configurado reciben el 503 y lo reintentan más tarde, sin perder la
suscripción). Se mantienen abiertos únicamente el acceso y la salida, y los ficheros que cargan las
propias páginas (estilos, scripts, imágenes).

!!! note "Lo que el modo mantenimiento no detiene"
    Solo restringe el acceso por web. Las tareas automáticas siguen su curso: los **avisos por
    correo** y recordatorios que se envían desde la cola (ver
    [Correos en cola](#correos-en-cola-messenger)), la limpieza de la papelera y de los registros, y
    los comandos de consola (`app:backup`, `app:restore`, las migraciones). Si la intervención no
    debe enviar correos, desactiva antes los avisos por correo electrónico en los ajustes.

!!! tip "Si te quedas sin acceso"
    Hace falta al menos una cuenta de administrador global para entrar. Si no recuerdas la
    contraseña de ninguna, crea otra por consola con
    [`app:create-admin`](01-instalacion-y-puesta-en-marcha.md#app-create-admin) y desactiva el
    modo mantenimiento desde ella.

### Curso académico {#curso-academico}

![Ajuste «Inicio del curso académico»: dos selectores, día y mes, con «Por defecto (15 de septiembre)»](img/plataforma-ajustes-curso.png)

- **Inicio del curso académico** (global y de centro) — día y mes en que empieza cada curso;
  15 de septiembre por defecto. Las [actividades](08-actividades.md) solo guardan día y mes y se
  repiten cada curso: este ajuste decide a qué curso pertenece cada fecha. Así, una actividad de
  enero a febrero, consultada en octubre, se refiere a la del próximo enero —aún sin abrir—, no a
  la del enero ya pasado. Hasta el día indicado, todo sigue refiriéndose al curso que termina, y
  también pertenece a ese curso una actividad cuyas fechas caen antes de ese día aunque sea el
  mismo mes: con el valor por defecto, una actividad del 1 al 14 de septiembre es del curso que
  acaba. Solo admite fechas que existen todos los años (no el 29 de febrero).

### Documentos {#documentos}

![Sección «Documentos» de los ajustes globales: «Número mínimo de revisión de un documento» (0 o 1), «Leer el texto de los documentos escaneados (OCR)» y «Sellar las revisiones en vigor (cadena de integridad)», ambos desactivados por defecto, y «Autoridad de sellado de tiempo (RFC 3161)», vacío](img/plataforma-ajustes-documentos.png)

- **Número mínimo de revisión de un documento** (global y de centro) — **0** o **1**, por defecto 1.
  Es el número más bajo que puede tener la revisión de un documento: con 1, la primera revisión es
  la «v1»; con 0, es la «v0» y la siguiente la «v1», como numeran la edición inicial muchos sistemas
  de calidad. Es la versión que se propone al subir un documento nuevo y el mínimo que admiten los
  campos de versión; los documentos que ya existen no cambian. Ver
  [Número mínimo de revisión](07-arbol-documental.md#numero-minimo-de-revision).
- **Leer el texto de los documentos escaneados (OCR)** (solo global) — **Desactivado** o **Activado**,
  por defecto desactivado. Es **completamente opcional**: sin activarlo, la aplicación funciona igual
  que siempre y los escaneos se encuentran solo por su nombre. Ver
  [Lectura de documentos escaneados](#ocr-documentos-escaneados).
- **Sellar las revisiones en vigor (cadena de integridad)** (global y de centro) — por defecto
  desactivado. Es **opcional**. Ver
  [Integridad de los documentos](05-administrar-el-centro.md#integridad-de-los-documentos).
- **Autoridad de sellado de tiempo (RFC 3161)** (solo global) — vacío por defecto. Es **opcional** y
  solo tiene efecto con la cadena de integridad activada. Es la dirección de una autoridad de sellado
  de tiempo (por ejemplo, `https://freetsa.org/tsr`). Mientras esté vacío, la aplicación no contacta
  con ningún servicio externo. Si se rellena, cada noche en que la cadena haya crecido se envía a esa
  dirección **solo el resumen** de su último eslabón, nunca nada de los documentos.

### Lectura de documentos escaneados (OCR, opcional) {#ocr-documentos-escaneados}

> **Es completamente opcional.** Nada de esto hace falta para usar la aplicación ni la búsqueda dentro
> de los documentos: sin OCR, un PDF escaneado o una foto se encuentra por su nombre, como el resto de
> ficheros sin texto. Actívalo solo si en el centro se suben muchos documentos escaneados (actas
> firmadas, partes, justificantes) y quieres poder buscar dentro de ellos.

Un PDF escaneado es una fotografía de cada página: no tiene texto que leer. El **OCR**
(reconocimiento óptico de caracteres) «lee» esas imágenes y obtiene el texto, que pasa a la búsqueda
como el de cualquier otro documento. Se aplica a los **PDF** sin texto (o con muy poco para su número
de páginas, como un escaneo con solo un sello de firma) y a las imágenes **PNG, JPEG y TIFF**.

**Qué necesita.** Dos programas externos instalados en el servidor, gratuitos y de código abierto:

- **Tesseract**, que reconoce el texto, con los datos de los idiomas **español** (obligatorio) e
  **inglés** (se usa si está).
- **poppler-utils** (los comandos `pdfinfo` y `pdftoppm`), que convierten cada página del PDF en imagen.

**Instalación según cómo ejecutes la aplicación:**

| Instalación | Qué hacer |
| --- | --- |
| **Docker** (imagen oficial) | Nada: la imagen ya incluye Tesseract, el español, el inglés y poppler-utils (unos 90 MB). Solo falta activar el ajuste. |
| **Ubuntu / Debian** (con o sin binario nativo) | `sudo apt install tesseract-ocr tesseract-ocr-spa tesseract-ocr-eng poppler-utils` |
| **macOS** | `brew install tesseract tesseract-lang poppler` |
| **Windows** | Instala [Tesseract para Windows](https://github.com/UB-Mannheim/tesseract/wiki) (marca el idioma *Spanish* en el instalador) y descarga [poppler para Windows](https://github.com/oschwartz10612/poppler-windows/releases), descomprimiéndolo en una carpeta fija. Si sus carpetas no están en el `PATH`, indica la ruta de cada programa con las variables `APP_OCR_TESSERACT`, `APP_OCR_PDFTOPPM` y `APP_OCR_PDFINFO` (por ejemplo `C:\Program Files\Tesseract-OCR\tesseract.exe`) antes de arrancar la aplicación. |

Con el **ejecutable nativo** no hay nada que reinstalar: los programas son del sistema, no van
dentro del ejecutable. Instálalos como arriba y reinicia la aplicación para que los encuentre. En
Linux y macOS se buscan en el `PATH`; las variables `APP_OCR_*` sirven si están en otro sitio
(ver [Variables de entorno](01-instalacion-y-puesta-en-marcha.md#variables-de-entorno-opcionales)).

**Activarlo.** En **Ajustes globales → Documentos**, pon **«Leer el texto de los documentos
escaneados (OCR)»** en **Activado**. En **Administración → Estado del sistema**, la sección «Lectura de
escaneos (OCR)» comprueba que las herramientas están instaladas y avisa en rojo, con el motivo, si
faltan (por ejemplo, que no esté el idioma español). Mientras falten, no ocurre nada y todo sigue
como antes.

**Cómo trabaja.** Un escaneo puede tener cientos de páginas y cada una tarda unos segundos, y el
mismo proceso en segundo plano envía los correos y hace las copias. Por eso el OCR trabaja **por
turnos**: cada dos minutos lee durante un minuto como máximo, guarda por qué página va y vuelve a la
cola. Un documento de 200 páginas tarda, por tanto, varias horas en estar completo, pero **lo que ya
se ha leído se puede buscar** desde el primer turno y no se pierde nada si el servidor se reinicia.

- **Qué se lee.** Hasta **500 páginas** por documento y ficheros de hasta **200 MB**.
- **Los que ya estaban subidos.** Al activarlo, los escaneos que antes quedaron «sin texto» se leen
  solos en segundo plano, sin hacer nada. También se leen los PDF demasiado grandes para el lector
  normal.
- **Calidad.** Funciona bien con escaneos nítidos y texto impreso. Con manuscritos, fotos torcidas o
  de poca calidad el resultado es aproximado y puede que una palabra no se encuentre.
- **Si un escaneo no se pudo leer** (dañado, con contraseña), aparece en «Dañados o protegidos» del
  estado del sistema.
- **Desde la consola.** `php bin/console app:index-documents` también procesa el OCR hasta terminar
  (con `--skip-ocr` se omite, y con `--retry-ocr` se olvida lo que leyó y se vuelve a empezar).

### Avisos por correo

![Sección «Avisos por correo» de los ajustes globales: registro de avisos, retención, interruptor general, recordatorios, avisos de documentos con «Resumen diario» por defecto, prefijo del asunto y recordatorio de revisión de documentos](img/plataforma-ajustes-avisos.png)

Cada uno de los tres avisos que se envían por correo (documento pendiente de revisar, documento
aceptado, documento rechazado) puede configurarse de forma independiente en **Desactivado**,
**Individual** (un correo al instante por cada aviso) o **Resumen diario** (un único correo, una
vez al día, con todo lo pendiente desde el último) — este último es el valor por defecto de los
tres, para no saturar el correo. Si a un docente le corresponden varios de estos avisos en modo
resumen el mismo día, recibe un solo correo con una sección por cada uno, no varios correos
seguidos.

| Ajuste | Alcance | Descripción |
| --- | :-: | --- |
| Registrar los avisos por correo | Global, centro | Activa el [registro de avisos por correo](05-administrar-el-centro.md#registro-de-avisos-por-correo) del centro. |
| Retención de los registros | Global | Días que se conservan las entradas de ese registro antes de eliminarse automáticamente (0 desactiva la eliminación). |
| Avisos por correo electrónico | Global, centro, personal | Interruptor general: sin activar, no se envía ningún aviso al docente, sea cual sea el resto de ajustes. |
| Recordatorio de actividad pendiente de completar | Global, centro, personal | Envía un aviso cuando una [actividad](08-actividades.md) esté pendiente de completar o vencida. |
| Días de preaviso del recordatorio | Global, centro, personal | Antelación, en días sobre la fecha límite, a partir de la cual se avisa de una actividad pendiente (además de las ya vencidas). |
| Aviso de documento pendiente de revisar | Global, centro, personal | Desactivado / Individual / Resumen diario — avisa a quien deba revisar una carpeta cuando se suba una versión nueva. |
| Aviso de documento aceptado | Global, centro, personal | Desactivado / Individual / Resumen diario — avisa a quien subió una revisión cuando se acepta. |
| Aviso de documento rechazado | Global, centro, personal | Desactivado / Individual / Resumen diario — avisa a quien subió una revisión cuando se rechaza. |
| Recordatorio de revisión de documentos | Global, centro, personal | Una vez por semana (el primer día lectivo), la lista de documentos de las carpetas a cargo del docente con la [fecha de próxima revisión](07-arbol-documental.md#renombrar-mover-y-eliminar-documentos) vencida o cerca. Si una carpeta no tiene responsables, lo reciben las personas responsables de calidad del centro. |
| Días de preaviso de la revisión de documentos | Global, centro, personal | Con cuántos días de antelación (30 por defecto) empieza a incluirse un documento en ese recordatorio, además de los ya vencidos. |
| Prefijo del asunto | Global, centro | Texto que se antepone al asunto de cada aviso por correo, seguido automáticamente de un espacio (p. ej. «[ÁTICA]» da como resultado «[ÁTICA] Asunto original»). Vacío por defecto: no se añade ningún prefijo. |
| Registrar la actividad de los usuarios | Global, centro | Activa el [registro de actividad](#registro-de-actividad) del centro. Los eventos sin centro (inicios y cierres de sesión) se rigen por el valor global. |
| Retención del registro de actividad | Global | Días que se conservan las entradas del registro de actividad antes de eliminarse automáticamente (0 desactiva la eliminación). |

### Visualización

- **Resultados por página** — número de elementos que se muestran en los listados paginados de la
  aplicación (entre 5 y 100; 20 por defecto). Ajustable solo a nivel personal, desde
  **Mi perfil → Ajustes**.
- **Tema de la aplicación** — la combinación de colores de la aplicación:
  **Según el dispositivo** (por defecto: usa la preferencia clara u oscura que tengas en el sistema
  operativo o el navegador y la sigue si la cambias), **Claro** u **Oscuro**. Cada docente elige el suyo
  en **Mi perfil → Ajustes → Visualización**. El valor **global** (en **Administración → Ajustes globales**) es el
  que ven quienes no han elegido uno y las pantallas de acceso, que se muestran antes de saber quién
  eres; si se **bloquea**, se aplica a todo el mundo. El tema solo cambia los colores: las capturas del
  manual están en el claro, y los PDF, los correos y las pantallas de error y mantenimiento (que ya
  son oscuras) no cambian.

  ![El dashboard de una docente en el tema oscuro: la barra lateral verde, las tarjetas sobre un fondo marrón casi negro y los avisos con tintes translúcidos](img/tema-oscuro.png)

  Los colores de ambos temas cumplen el nivel **AA** de las pautas de accesibilidad (WCAG 2.1): el
  texto llega a una relación de contraste de 4,5:1 sobre su fondo (3:1 el texto grande y el borde de
  los campos), también el atenuado de las ayudas y los marcadores de posición.

### Plantillas de informes

![Sección «Plantillas de informes»: dos zonas para arrastrar un PDF (general vertical y general apaisada)](img/plataforma-ajustes-plantillas.png)

- **Plantilla PDF general (vertical / apaisada)** — un PDF de una sola página que se usa como fondo
  (membrete) de los informes que se generen en cada orientación, cuando existan. Ajustable a nivel
  de centro, desde **Centro educativo → Ajustes del centro**.

### Seguridad {#seguridad}

![Sección «Seguridad»: «Cierre de sesión por inactividad», con su valor por defecto de 120 minutos, y «Verificación en dos pasos», desactivada por defecto](img/plataforma-ajustes-seguridad.png)

- **Cierre de sesión por inactividad** (global) — minutos sin actividad tras los que se cierra la
  sesión de un docente, para que un equipo compartido que se deja abierto no quede utilizable por
  otra persona; 120 por defecto, 0 lo desactiva.
- **Verificación en dos pasos** (global) — **Desactivada** (por defecto), **Opcional** u
  **Obligatoria para administradores**. Es **opcional**. Ver
  [Verificación en dos pasos](#verificacion-en-dos-pasos).

### Verificación en dos pasos (opcional) {#verificacion-en-dos-pasos}

> **Es opcional y viene desactivada.** Mientras el ajuste esté en «Desactivada», nadie ve nada
> distinto y se entra solo con la contraseña.

Con la verificación activada, al iniciar sesión se pide, además de la contraseña (propia o de
Séneca), un **código de seis cifras** que genera una aplicación del móvil y cambia cada 30 segundos:
Google Authenticator, Microsoft Authenticator, FreeOTP, Aegis… Quien averigüe una contraseña no puede
entrar sin el móvil de su dueño.

- **Opcional.** Cada docente la activa si quiere en **Mi perfil → Verificación en dos pasos**:
  1. escanea el código QR con la aplicación, o escribe la clave que aparece debajo;
  2. confirma con el primer código que muestra y con su contraseña. La contraseña evita que, en un
     ordenador con la sesión abierta, otra persona vincule la cuenta a su propio móvil.

  En ese momento recibe **diez códigos de recuperación**. Cada uno sirve una sola vez para entrar sin
  el móvil, y solo se muestran entonces, así que hay que guardarlos. Desde la misma página se generan
  otros nuevos o se desactiva la verificación; las dos cosas piden un código actual.
- **Obligatoria para administradores.** Igual que «Opcional», pero los administradores de la
  plataforma y de los centros deben tenerla activa. Si alguno no la tiene, al entrar se le lleva a
  configurarla antes de poder hacer nada más. No se le bloquea: ya ha entrado con su contraseña. Una
  vez activada, no puede desactivarla.

Desactivar el ajuste no borra lo que cada uno configuró: simplemente deja de pedirse el código, y si
se vuelve a activar, cada uno sigue con su aplicación.

Tras cinco códigos incorrectos hay que esperar quince minutos, y un código ya usado no vale otra vez.
Se anotan en el [registro de actividad](#registro-de-actividad):

- activarla y desactivarla;
- usar un código de recuperación;
- generar códigos nuevos;
- restablecerla.

**Si alguien pierde el móvil y los códigos de recuperación**, un administrador de la plataforma abre
su ficha en **Administración → Docentes** y pulsa **Restablecer** en «Verificación en dos pasos». A
partir de ahí esa persona entra solo con su contraseña y puede volver a configurarla.

Si quien la ha perdido es el único administrador de la plataforma, se restablece desde la consola
del servidor:

```bash
php bin/console app:two-factor:reset <usuario>
```

### Ajustes del registro de actividad

![Sección «Registro de actividad»: registrar la actividad de los usuarios y retención del registro](img/plataforma-ajustes-registro.png)

- **Registrar la actividad de los usuarios** — activa o desactiva el [registro de
  actividad](#registro-de-actividad) para un centro. Ajustable a nivel global y de centro: cada
  equipo directivo puede activarlo o desactivarlo para su propio centro desde **Centro educativo →
  Ajustes del centro**, salvo que un administrador global haya bloqueado el ajuste. Con `APP_LOG`
  a `false` en la configuración del servidor el registro queda desactivado en todos los centros,
  independientemente de este ajuste.
- **Retención del registro de actividad** — días que se conservan las entradas antes de eliminarse
  automáticamente en la limpieza semanal (0 desactiva esa eliminación). Solo a nivel global.

### Papelera {#papelera}

![Ajuste «Días en la papelera», con 30 días por defecto](img/plataforma-ajustes-papelera.png)

- **Días en la papelera** — días que se conservan en la [papelera](07-arbol-documental.md#papelera)
  los documentos y las actividades eliminados antes de borrarse para siempre, en el vaciado
  automático de cada madrugada; 30 por defecto, de 0 a 3650. Con 0 no se vacía sola: lo eliminado se
  queda hasta que alguien lo recupere o lo elimine definitivamente. Ajustable a nivel global y de
  centro, desde **Centro educativo → Ajustes del centro**, salvo que un administrador global haya
  bloqueado el ajuste. Cambiarlo afecta también a lo que ya está en la papelera.

### Subida de ficheros {#subida-de-ficheros}

![Ajustes «Tamaño máximo por fichero» (20 MB) y «Tamaño máximo total por envío» (100 MB), con el rango permitido junto a cada valor](img/plataforma-ajustes-subida.png)

- **Tamaño máximo por fichero (MB)** — de 1 a 1024; 20 por defecto.
- **Tamaño máximo total por envío (MB)** — suma de los ficheros que se suben de una vez; de 1 a 2048;
  100 por defecto.

Solo a nivel global. Valen para los documentos del centro, las entregas de actividades,
los adjuntos de Mejora continua, las plantillas PDF y las importaciones. Si se supera cualquiera de
los dos límites, la aplicación lo avisa antes de enviar el formulario y, si aun así llegara al
servidor, vuelve a la página con un mensaje que indica el fichero afectado y el máximo permitido,
sin perder la sesión.

Estos ajustes no pueden superar los límites de PHP del servidor (`upload_max_filesize`,
`post_max_size` y `max_file_uploads`): si éstos son menores, prevalecen y los avisos muestran el
máximo real. Las instalaciones los traen configurados (32 MB por fichero, 128 MB por envío y 50
ficheros): en el ejecutable para Linux y macOS, en la directiva `php_ini` del `Caddyfile`; en
Docker y en Windows, en el `php.ini`. Si se suben los ajustes por encima de esos valores, hay que
subir también los del servidor. Un envío muy superior a `post_max_size` puede cortarse en el
navegador sin mensaje, por eso conviene respetar el aviso previo.

## Copias de seguridad

Haz copia de seguridad con regularidad de:

- La base de datos (volcado de PostgreSQL/MySQL, o el fichero SQLite si usas ese motor). Todo lo
  que guarda la aplicación —incluidos los ficheros subidos, como las plantillas PDF de los
  ajustes— vive en la base de datos, así que su volcado es la copia completa de los datos.
- El secreto de la aplicación (`APP_SECRET` en `.env.local`, o `data/.secret` en el binario nativo).
  No lo genera la copia del comando `app:backup`; guárdalo aparte.

### Desde el panel de administración {#copias-desde-el-panel}

**Administración → Copias de seguridad** (solo administradores globales) permite descargar una
copia, guardarla en el servidor y restaurar una de las guardadas, sin tocar la línea de órdenes.

![Pantalla «Copias de seguridad»: la tarjeta «Descargar una copia» con los campos opcionales de contraseña, el aviso verde «La última restauración terminó bien» y la lista de copias guardadas en el servidor: una de una versión más nueva (9.9.0, no se puede restaurar), una cifrada (solo se restaura por consola) y cuatro restaurables —una de ellas de la versión 2.1.1—, cada una con Restaurar, Descargar y Eliminar](img/plataforma-copias.png)

- **Descargar una copia.** El botón genera al momento un `.zip` con todos los datos, igual que
  `app:backup`, y lo descarga. Si escribes una contraseña (dos veces, para evitar errores de
  tecleo) la copia se cifra con AES-256 y solo se abre con ella: es lo recomendable si vas a
  sacarla del servidor. Cada descarga queda anotada en el
  [registro de actividad](#registro-de-actividad).
- **Guardar en el servidor.** Deja una copia, **sin cifrar**, en la carpeta de copias del
  servidor: `var/backups/` por defecto, o la que indique `APP_BACKUP_DIR` (en el ejecutable
  nativo es `data/backups/`, para que sobreviva a las actualizaciones). Es la misma carpeta donde
  `app:backup` deja sus copias, así que una tarea programada con ese comando aparece también en la
  lista. Las copias **no se suben desde el navegador**: solo se restauran las que ya están en esa
  carpeta.
- **Copias automáticas.** En **Ajustes globales → Copias de seguridad** hay dos ajustes (solo a nivel
  global, porque la copia es de toda la plataforma y no de un centro). El primero, **Copias
  automáticas**, es una política de conservación con cuatro opciones:

  | Política | Qué conserva |
  |---|---|
  | Desactivadas (por defecto) | Nada: no se hacen copias automáticas |
  | Básica | Las últimas 7 diarias |
  | Recomendada | 7 diarias, 4 semanales y 3 mensuales (unos 3 meses atrás) |
  | Ampliada | 14 diarias, 8 semanales y 12 mensuales (hasta un año atrás) |

  Con cualquiera activada, la aplicación guarda **una copia cada noche** a las 02:30 en la carpeta de
  copias (con nombre `atica-calidad-auto-…`). Con el tiempo se van borrando las antiguas, pero se deja
  la última de cada semana y de cada mes, para poder volver atrás si un problema —un documento
  borrado, un error al importar— se descubre semanas después. El segundo ajuste, **Espacio máximo de
  las copias automáticas (MB)**, es un tope de seguridad: si entre todas lo superan, se borran las más
  antiguas hasta que quepan (la más reciente se conserva siempre, aunque ella sola lo supere); `0`
  significa sin límite. Se borran **solo** las automáticas, **nunca** las que guardas a mano ni las
  de `app:backup`. Por defecto están desactivadas porque cada copia ocupa lo que la base de datos
  —ficheros incluidos— y se guarda sin cifrar en el mismo disco.
  Para que funcionen tiene que estar en marcha el proceso en segundo plano (en Docker, el servicio
  `worker`; en el ejecutable nativo, lo lanza `start`). Si una copia automática falla, no se
  reintenta: el motivo queda anotado en esta pantalla.
- **Aviso de «última copia».** Esta pantalla y la tarjeta de Administración muestran cuándo se guardó
  la última copia (manual o automática) y avisan en ámbar si hace más de 7 días o si no hay ninguna.
  Una copia automática en el mismo disco no sustituye a una copia fuera del servidor: descarga
  copias de vez en cuando y guárdalas en otro sitio.
- **La lista de copias** muestra el tamaño, la fecha, la versión de la aplicación y el motor de
  cada una, y si no se puede restaurar desde el panel, por qué: está **cifrada** con contraseña
  (solo con `app:restore --password`) o se hizo con una **versión más nueva** que la instalada
  (actualiza la aplicación a la versión de la copia o a una posterior). Una copia de una versión
  **anterior** sí se puede restaurar: ver
  [Copias de versiones anteriores](#copias-de-versiones-anteriores). Cada copia se puede
  **descargar** (para llevarla a otra máquina; sale tal cual está guardada) y **eliminar**.

#### Restaurar una copia desde el panel

**Restaurar** en una copia abre una pantalla de revisión que explica qué va a pasar, y que **no
cambia nada** hasta que la confirmas.

![Pantalla «Restaurar una copia de seguridad»: la copia (nombre, versión 2.1.1, fecha, base de datos SQLite y 546 filas), un cuadro rojo «Esto sustituye todos los datos» con cinco avisos —entre ellos, en negrita, que la copia es de una versión anterior y se reconstruye la base de datos— y el formulario con los campos «Tu contraseña actual» y «Escribe RESTAURAR para confirmar»](img/plataforma-copias-restaurar.png)

Para confirmar hay que escribir **tu contraseña actual** y la palabra `RESTAURAR`. Quien accede por
un sistema externo y no tiene contraseña propia no puede confirmar desde la web: tiene que usar
`app:restore`. Si tu usuario no figura en la copia, la pantalla te lo advierte: al terminar no
podrás entrar con él.

Al confirmar:

1. La restauración se lanza como **un proceso aparte** (sobrevive a que cierres el navegador) y
   la aplicación responde a **todo el mundo**, administradores incluidos, con una página de
   «Restaurando una copia de seguridad» que se actualiza sola. Es independiente del
   [modo mantenimiento](#modo-mantenimiento): se controla con un fichero, no con la base de
   datos, que es justo lo que se está sustituyendo.

   ![Página «Restaurando una copia de seguridad»: sobre fondo verde oscuro, un indicador giratorio ámbar, la etiqueta «Restauración», el título, el texto «vuelve en unos minutos. Esta página se actualiza sola» y el nombre de la aplicación](img/plataforma-copias-restaurando.png)

2. Antes de tocar nada se guarda una copia de los datos actuales en la misma carpeta
   (`atica-calidad-before-restore-…`), por si hay que volver atrás.
3. La carga es **transaccional**: si algo falla, no se cambia ningún dato, y el resultado queda
   anotado en la pantalla de copias («La última restauración … terminó bien / falló»). (Si la copia
   es de una versión anterior el proceso es otro: ver
   [Copias de versiones anteriores](#copias-de-versiones-anteriores).)
4. Al terminar bien se **cierran todas las sesiones**: hay que volver a entrar, con las cuentas y
   contraseñas que tenga la copia.

Si el servidor no permite lanzar procesos desde la web (algunos alojamientos compartidos lo
desactivan), la pantalla lo avisa y la restauración solo se puede hacer por consola. Si la
aplicación se queda en «Restaurando…» sin que haya nada en marcha (un fallo grave del proceso),
`php bin/console app:restore --unlock` quita el bloqueo; también caduca solo a las pocas horas, o
en cuanto el proceso deja de existir.

### El comando `app:backup`

```bash
php bin/console app:backup [carpeta-o-fichero.zip] [--password[=CONTRASEÑA]]
```

Vuelca toda la base de datos a un único fichero ZIP. Sin argumento lo deja en `var/backups/` (o en
`APP_BACKUP_DIR`) con un nombre con la fecha y la hora; también acepta una carpeta de destino o la ruta completa de un
`.zip`. El volcado es lógico e independiente del motor (una tabla por fichero NDJSON, con los
valores binarios en base64 y un `manifest.json` con la versión de la aplicación, el motor y el
número de filas de cada tabla), de modo que una copia hecha con SQLite se puede leer con
PostgreSQL y al revés. La cola de correos y tareas (`messenger_messages`) se excluye a propósito, y
también el texto leído de los documentos para la búsqueda (`document_file_text`): se puede volver a
calcular y su ausencia solo hace que, tras una restauración, el worker tenga que leer de nuevo los
ficheros (unos minutos) antes de que la búsqueda dentro de los documentos vuelva a encontrarlos.

**Cifrado (opcional).** Con `--password=CONTRASEÑA` el ZIP se cifra entero con AES-256; con
`--password` sin valor la contraseña se pide por consola y se confirma. El archivo cifrado se abre
con cualquier herramienta compatible con AES de WinZip (7-Zip, keka, WinRAR) o con `app:restore`.
**Si pierdes la contraseña, la copia es irrecuperable**: guárdala en un gestor de contraseñas.

> Sin `--password` la copia **no está cifrada**: contiene los documentos de todos los centros y
> los hashes de contraseña de los docentes. En ningún caso incluye el `APP_SECRET`.

### El comando `app:restore`

```bash
php bin/console app:restore <copia.zip> [--password[=CONTRASEÑA]] [--force]
```

Reemplaza **todos** los datos actuales por los de la copia indicada —también los ajustes, así que
el [modo mantenimiento](#modo-mantenimiento) queda como estuviera cuando se hizo la copia: si lo
habías activado para restaurar, tendrás que volver a activarlo, o desactivarlo, después—. Antes de tocar nada muestra
la fecha, la versión de la aplicación y el contenido de la copia, y pide confirmación; `--force`
la omite (obligatorio en modo no interactivo). Si la copia se hizo con una migración **anterior**
que esta versión conoce, se actualiza sola (ver
[Copias de versiones anteriores](#copias-de-versiones-anteriores)), con o sin `--force`. Si se hizo
con una migración que esta versión **no conoce** (una versión más nueva), se niega salvo que se
añada `--force`, que carga los datos en la estructura actual aunque puedan no encajar.

Con una copia de la misma versión la carga es **transaccional**: si algo falla, la base de datos queda como estaba. Mientras dura,
se suspenden las comprobaciones de clave ajena; en **PostgreSQL** esto requiere conectarse con un
rol con privilegios (el propietario de la base de datos o un superusuario), igual que
`pg_restore --disable-triggers`. En SQLite y MySQL no hace falta nada especial.

Mientras dura, la aplicación responde con la página «Restaurando…» a todo el mundo, igual que
cuando se restaura desde el panel, y al terminar bien se cierran todas las sesiones. Otras opciones:

- `--previous-backup`: guarda antes una copia de los datos actuales en la carpeta de copias.
- `--unlock`: quita el bloqueo de una restauración atascada y termina (no necesita copia).
- `--by=NOMBRE`: quién la pide, para el registro del servidor (el panel lo rellena solo).

Tras restaurar, **reinicia los procesos de la aplicación** (incluido el worker de Messenger) para
descartar cualquier dato en caché.

#### Copias de versiones anteriores {#copias-de-versiones-anteriores}

Una copia hecha con una versión anterior de la aplicación se puede restaurar en la versión actual:
no hace falta instalar la versión antigua. Como la estructura de las tablas ha cambiado desde
entonces, el proceso es distinto del de una copia de la misma versión:

1. Se guarda **siempre una copia previa** de los datos actuales (`atica-calidad-before-restore-…`).
   Aquí no es opcional, aunque en la consola no pases `--previous-backup`.
2. Se **borran todas las tablas** y se vuelven a crear ejecutando las migraciones desde cero hasta
   la versión de la copia (sin deshacer ninguna migración).
3. Se cargan los datos de la copia.
4. Se ejecutan las **migraciones que faltan** hasta la última, que transforman los datos de la
   copia a la estructura actual y añaden los ajustes y tablas nuevos.

La pantalla de restauración avisa cuando la copia es de este tipo. Tiene una diferencia importante
con la restauración normal: **no es transaccional** (en MySQL cada cambio de estructura se
confirma solo), así que si algo falla a medias, la base de datos no se queda como estaba. Por eso
la aplicación intenta **volver sola a los datos de antes** con la copia previa; si tampoco eso
funciona, el resultado de la última restauración dice qué copia previa hay que restaurar a mano
(`php bin/console app:restore <copia>`). Una copia de una versión **posterior** a la instalada no
se puede restaurar: actualiza antes la aplicación.

Mientras dura, el proceso en segundo plano no toca la base de datos: las tareas programadas
(índice de búsqueda, OCR, recordatorios) se saltan ese turno y los correos en cola esperan a que
termine. Como la cola de mensajes también se reconstruye, **reinicia el worker** al acabar (el
mismo reinicio que ya se pide tras cualquier restauración); si el worker se detuvo mientras tanto
porque no encontraba la cola, vuelve a arrancarlo.

## Correos en cola (Messenger) {#correos-en-cola-messenger}

Los correos automáticos y las tareas programadas se procesan de forma asíncrona con
[Symfony Messenger](https://symfony.com/doc/current/messenger.html). El worker debe estar en
marcha permanentemente:

```bash
php bin/console messenger:consume async scheduler_default --time-limit=3540 --memory-limit=128M
```

En un despliegue con Docker, el worker ya se levanta como un servicio aparte (`compose.yaml`). En
un despliegue con binario nativo, se gestiona como un servicio systemd independiente — ver el anexo
[Instalación manual en Ubuntu Server](16-ubuntu-instalacion-manual.md#7-instalar-los-servicios-systemd)
(en Plesk, [una tarea programada](15-despliegue-en-plesk.md#7-correos-y-tareas-programadas-worker-via-cron)).

### Estado del sistema {#estado-del-sistema}

**Administración → Estado del sistema** muestra, en una sola pantalla, si las tareas en segundo plano
funcionan sin tener que abrir una consola:

- **Tareas en segundo plano.** El planificador deja una señal cada 5 minutos. Si la última tiene más de
  15 minutos, la pantalla avisa en rojo de que el worker no responde: mientras no se reinicie no se
  envían correos ni recordatorios ni se hacen las copias automáticas. Si aún no hay ninguna señal (la
  aplicación acaba de arrancar o el worker nunca se ha lanzado) lo indica sin alarma.
- **Mensajes fallidos.** Los correos o tareas que fallaron y agotaron sus reintentos. Cada uno se puede
  **reintentar** (vuelve a la cola y el worker lo procesa; no se ejecuta durante la petición web) o
  **descartar**. Ambas acciones quedan en el registro de actividad. La tarjeta de Administración avisa
  cuando hay alguno.
- **Correo de prueba.** Envía un mensaje a **tu propia dirección** (la de tu perfil), directamente y no
  por la cola, para que un fallo de configuración del correo aparezca al instante con el motivo que
  devuelve el servidor. Se limita a 3 envíos cada 15 minutos.
- **Espacio.** Tamaño de la base de datos (ficheros incluidos), de las copias de seguridad guardadas y
  espacio libre en el disco donde se guardan. Cada copia ocupa tanto como la base de datos.
- **Búsqueda dentro de los documentos.** Cuántos ficheros tienen ya su texto leído para
  [buscar dentro de los documentos](07-arbol-documental.md#buscar-dentro-de-los-documentos), cuántos no
  tienen texto que leer (PDF escaneados, fotos), cuántos son de un formato que no se lee, cuántos son
  demasiado grandes o están dañados o protegidos con contraseña, y cuántos esperan turno. Debajo,
  la lectura de escaneos con [OCR](#ocr-documentos-escaneados) (opcional): si está desactivada, si
  las herramientas funcionan y cuántos ficheros esperan. Tras una
  actualización, los ya subidos se leen en segundo plano, unos pocos cada dos minutos, sin que haya
  que hacer nada; si la cifra de pendientes no baja, el worker no está en marcha. El botón
  **«Reintentar los ficheros que fallaron»** los vuelve a poner en cola (útil después de una
  actualización que lea mejor un formato). También se puede leer todo de una vez desde la consola:
  `php bin/console app:index-documents` (con `--retry-failed` para los que fallaron o `--reindex` para empezar de cero).
- **Copias de seguridad.** El resultado de la última copia automática y el aviso de «última copia».

## Actualización {#actualizacion}

Cada nueva versión se anuncia con sus cambios en el
[registro de cambios](https://github.com/reasol-edu/atica-calidad/blob/main/CHANGELOG.md) del
repositorio. Antes de actualizar, revisa si incluye cambios que requieran una intervención manual
(poco frecuentes, siempre indicados explícitamente) y haz una copia de seguridad. Si el servidor
tiene usuarios conectados, activa antes el [modo mantenimiento](#modo-mantenimiento): así nadie
trabaja mientras se aplican las migraciones. Desactívalo al terminar, cuando hayas comprobado que
la aplicación arranca.

### Aviso de versión nueva (opcional) {#aviso-de-version-nueva}

La aplicación puede avisar a los administradores globales cuando hay publicada una versión más
reciente que la instalada: una franja en **Administración** y, con más detalle y el enlace a sus
novedades en GitHub, el apartado **Versión** de **Estado del sistema**.

Viene **desactivado**, porque para saberlo el servidor tiene que consultar un servicio externo: la
última *release* del repositorio del proyecto en GitHub. Para activarlo, marca **Avisar de versiones
nuevas** en **Ajustes globales**, categoría **Mantenimiento**. La consulta se hace como mucho una vez al
día, con un tiempo máximo de pocos segundos (y se repite una hora después si falló, por ejemplo en un
servidor sin salida a internet). Solo se recibe el número de versión: **no se envía ningún dato** del
centro ni de las personas, y la aplicación no muestra el texto de la *release*. Desactivado, no se hace
ninguna petición.

Los pasos concretos dependen de cómo esté desplegada la aplicación (Docker, Plesk o binario nativo
en Ubuntu Server) y están descritos en
[Actualizar a la última versión publicada](01-instalacion-y-puesta-en-marcha.md#actualizar). En
todos los casos se aplican las migraciones de base de datos pendientes:

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

!!! danger "Actualizaciones de seguridad de PHP"
    El **binario nativo** (y el paquete de Ubuntu Server) lleva su propio PHP dentro, y la **imagen Docker**
    el de su imagen base: ninguno se actualiza con el PHP del sistema. Cuando PHP publica un parche de
    seguridad, se incorpora en una versión nueva de ÁTICA Calidad, y hay que instalarla (en Docker, con
    `docker compose pull`). Un caso reciente es **PHP2Shell** (CVE-2026-109618 y CVE-2026-109619, de
    octubre de 2026), que permite ejecutar código sin autenticarse: cambiar el `php.ini` no lo evita. En
    Plesk o en cualquier instalación con el PHP del sistema, actualiza PHP a 8.4.29 o posterior
    (8.5.14 o posterior en 8.5), que incluye también los parches de diciembre de 2026.

    Si en Linux el servicio se detiene con `status=4/ILL` («instrucción ilegal») en cuanto recibe una petición,
    tienes el binario de la 1.20.1 en una CPU sin las instrucciones SHA-NI (habitual en máquinas virtuales):
    actualiza a la 1.20.2 o posterior, que usa un FrankenPHP sin ese defecto y con el mismo PHP corregido.

!!! warning "Mac con procesador Intel"
    A partir de la versión que incorpora FrankenPHP 1.13.3, los binarios nativos para macOS solo se publican
    para Apple Silicon: FrankenPHP (el servidor que va dentro del archivo) dejó de publicarlos para Intel. Las
    versiones anteriores con descarga para Intel son las 1.20.2 a 1.22.1. En un Mac con Intel, usa Docker o
    quédate en esa versión sabiendo que ya no recibirá más parches de PHP.

!!! warning "Versiones con la vulnerabilidad PHP2Shell"
    Los archivos de las versiones **anteriores a la 1.20.1** llevan una versión de PHP con la vulnerabilidad
    PHP2Shell, así que no los uses. Descarga siempre la última versión.

## Registro de actividad {#registro-de-actividad}

ÁTICA Calidad puede guardar un **registro de auditoría** de lo que hace cada usuario, para poder
investigar un incidente de seguridad a posteriori. Se consulta en **Administración → Registro de
actividad** y solo pueden verlo los administradores globales.

Cada entrada guarda la fecha y hora, la **dirección IP**, el usuario que realizó la acción (y el
usuario real, si estaba [suplantando](#docentes) a otro), el centro al que corresponde la acción,
el tipo de acción y algunos datos de contexto. Se registran, entre otras cosas:

- **Sesión**: inicios y cierres de sesión, intentos fallidos, inicio y fin de una suplantación.
- **Lectura**: abrir una sección del árbol, abrir una carpeta o un documento, descargar una
  revisión, descargar una carpeta en ZIP, exportar el árbol o generar un informe.
- **Escritura**: crear, renombrar, mover o eliminar carpetas, secciones, listas, categorías,
  actividades o perfiles; enviar a la papelera, recuperar o eliminar definitivamente; subir un
  documento o una revisión; aceptar o rechazar una revisión; marcar una actividad como completada
  manualmente; subir entregas; enviar un «Recordar a pendientes»; copiar los docentes de un curso a
  otro; cambiar ajustes; altas, bajas y modificaciones de docentes y centros.

![Registro de actividad, con el filtro «Últimas 24 h» aplicado y los botones para exportar](img/registro-actividad.png)

El listado se puede filtrar por fechas (con atajos como «Última hora» o «Últimas 24 h»), por
usuario, por centro y por tipo de acción. **Exportar CSV** y **Exportar PDF** descargan exactamente
las entradas que cumplen los filtros aplicados, en el mismo orden:

- **CSV**: todo el registro filtrado, sin límite de tamaño. Se abre directamente en Excel o
  LibreOffice (separado por «;» y en UTF-8). Las celdas que empiezan como una fórmula se guardan
  como texto, para que la hoja de cálculo no las ejecute.
- **PDF**: pensado para leer o adjuntar a un informe. Incluye como máximo las 2000 primeras
  entradas y avisa si hay más; en ese caso, usa el CSV. La cabecera resume los filtros aplicados.

La escritura del registro se hace **después de enviar la respuesta al navegador**, así que no
añade retardo a ninguna acción. El registro se puede activar o desactivar por centro y su
retención se configura desde [Ajustes](#ajustes-disponibles) (ver «Registro de actividad» más
arriba). Con `APP_LOG=false` en la configuración del servidor el registro queda completamente
inactivo.

### IP del usuario y proxies de confianza

Para que la IP registrada sea la del usuario y no la de un intermediario, hay que configurar los
**proxies de confianza** cuando la aplicación se ejecuta detrás de un proxy inverso, un
balanceador de carga o un túnel (nginx, Caddy, Traefik, Cloudflare Tunnel, el balanceador de un
proveedor de nube…). En ese caso todas las peticiones llegan a la aplicación desde la IP del
proxy, y la IP real del cliente viaja en la cabecera `X-Forwarded-For`, que solo debe creerse si
la petición viene de un proxy conocido.

Se configura con la variable de entorno **`SYMFONY_TRUSTED_PROXIES`**, con una o varias IPs o
rangos CIDR separados por comas:

| Despliegue | Dónde se define |
| --- | --- |
| Binario nativo / Plesk | `SYMFONY_TRUSTED_PROXIES` en `.env.local` |
| Docker | variable de entorno del servicio `app` en `compose.yaml` (o en un `compose.override.yaml`) |
| Docker + Cloudflare Tunnel | ya la fija `compose.cloudflare.yaml` con el rango de la red interna; no hay que tocar nada — ver [Exposición con Cloudflare Tunnel](18-cloudflare-tunnel.md) |

Ejemplos de valor: `127.0.0.1` (proxy en la misma máquina), `10.0.0.0/8` (rango de una red
interna), `127.0.0.1,10.0.0.1` (varios). Sin proxy inverso, deja la variable sin definir.

Para comprobar que está bien configurado, revisa la columna **IP** del registro de actividad: debe
mostrar la IP real del cliente, no `127.0.0.1` ni la IP del proxy.

La aplicación también lo comprueba sola. Si las peticiones llegan con cabeceras `X-Forwarded-*`
desde una dirección de la propia máquina o de la red interna que no es de confianza, el **panel de
administración** y el **registro de actividad** muestran un aviso con el valor exacto que hay que
poner en `SYMFONY_TRUSTED_PROXIES`. También avisan si la variable confía en cualquier dirección
(`0.0.0.0/0`), porque entonces cualquier visitante puede inventarse su IP. Un proxy con IP pública
no se detecta así (las cabeceras podría haberlas escrito el propio visitante): en ese caso,
compruébalo con la columna **IP**.

Por defecto se leen `X-Forwarded-For`, `X-Forwarded-Port` y `X-Forwarded-Proto` de los proxies de
confianza. Si tu proxy cambia además el nombre del servidor, añade
`SYMFONY_TRUSTED_HEADERS="x-forwarded-for,x-forwarded-port,x-forwarded-proto,x-forwarded-host"`.

## Protección de datos (RGPD)

ÁTICA Calidad almacena datos personales del profesorado (nombre, usuario, correo electrónico) con
la finalidad de dar acceso a la aplicación y a la documentación del sistema de gestión de la
calidad del centro. El centro educativo es responsable del tratamiento de estos datos; la
aplicación no los comparte con terceros ni los usa con fines distintos a su propio funcionamiento.
El registro de actividad conserva la dirección IP y la actividad de cada usuario durante el
periodo de retención configurado, con la única finalidad de permitir auditorías de seguridad.
