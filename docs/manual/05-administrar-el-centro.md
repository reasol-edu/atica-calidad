# Administrar el centro educativo

Todas las secciones de administración de un centro concreto se agrupan bajo **Centro educativo**,
visible en el menú lateral para el equipo directivo y la administración del centro. Su
configuración inicial se describe en
[Preparar el curso académico](02-preparar-el-curso-academico.md); este capítulo explica el
registro de avisos por correo, los motivos de rechazo, la integridad de los documentos y cómo
conviven varios centros en un mismo servidor.

![Portada de Centro educativo: una tarjeta por cada herramienta (cursos, docentes, días no lectivos, quién hace qué, registro de avisos, motivos de rechazo y ajustes), con un resumen de cada una](img/centro-inicio.png)

Cada tarjeta lleva a una herramienta y resume su estado: aquí, 2 cursos académicos, 34 docentes en el
curso activo y 16 días no lectivos registrados.

## Registro de avisos por correo

Desde **Centro educativo → Registro de avisos por correo** se consulta el historial de correos
automáticos enviados por la aplicación (destinatario, evento, asunto y resultado del envío),
filtrable por fecha, evento y resultado. El registro solo se guarda si el ajuste **«Registrar los
avisos por correo»** está activado (ver [Ajustes disponibles](10-administrar-la-plataforma.md#ajustes-disponibles)),
y sus entradas se eliminan automáticamente pasado el número de días configurado en
**«Retención de los registros»**.

![Registro de avisos por correo: ocho avisos de distintos tipos, con su destinatario, evento, asunto y resultado; el de «Mejora continua: incidencia resuelta» figura como fallido](img/centro-registro-avisos.png)

En la captura hay ocho avisos de seis tipos distintos —recordatorios de actividades pendientes,
documentos aceptados o rechazados, documentos por aprobar, acciones de mejora asignadas y el resumen
diario de documentos por aprobar—. El del 21/10 a la responsable de calidad aparece **fallido** (la columna
*Resultado* lo marca en rojo y guarda el mensaje de error del servidor de correo): es la pista para
saber que el correo del centro no está llegando y revisar la
[configuración del correo](10-administrar-la-plataforma.md#correo-electronico-del-servidor).

De forma análoga, el equipo directivo puede activar o desactivar para su centro el
[registro de actividad](10-administrar-la-plataforma.md#registro-de-actividad) (auditoría de
seguridad) con el ajuste **«Registrar la actividad de los usuarios»** en **Centro educativo →
Ajustes del centro**. El registro en sí solo lo consultan los administradores de la plataforma.

## Motivos de rechazo {#motivos-de-rechazo}

Al rechazar una entrega desde [Pendiente de aprobar](08-actividades.md#cola-de-revision) se
puede elegir con un clic uno de los motivos predefinidos y completarlo con su propio texto. Desde
**Centro educativo → Motivos de rechazo** cada centro decide cuáles ofrecer: una **lista de texto,
un motivo por línea**. Se ignoran las líneas vacías y repetidas, y cada motivo admite hasta 255
caracteres.

![Pantalla de motivos de rechazo del centro](img/centro-motivos-rechazo.png)

Mientras el centro no guarde una lista propia se usan los **motivos estándar** (formato no válido,
documento incompleto, versión incorrecta, falta la firma, fichero ilegible, no corresponde a la
actividad). Dejar el cuadro vacío o pulsar **Restablecer los estándar** vuelve a ellos. El cambio solo
afecta a los motivos que se ofrecen: los rechazos ya hechos conservan el texto con el que se hicieron.

Los documentos [redactados en la aplicación](07-arbol-documental.md#redactar-un-documento) tienen otros motivos estándar, pensados para un
texto: falta un apartado, datos sin actualizar, necesita más detalle, errores de redacción, código o nombre incorrectos, no coincide con lo
que se hace en el centro. Si el centro guarda su propia lista, esa se ofrece en todos los casos.

## Integridad de los documentos {#integridad-de-los-documentos}

> **Es opcional.** Sirve para demostrar ante una auditoría externa que lo aprobado no se ha tocado
> después. Sin activarla, la aplicación funciona exactamente igual.

Se activa con el ajuste **Sellar las revisiones en vigor (cadena de integridad)**, en los ajustes del
centro o, para todos, en los globales. A partir de entonces, **cada revisión que entra en vigor** queda
sellada. Una revisión entra en vigor al aprobarse, al subirse a una carpeta sin circuito de aprobación, al
entregarse un formulario o al elegirse a mano como la activa.

El sello guarda:

- el resumen SHA-256 del fichero, una «huella» que cambia si cambia un solo byte;
- la versión;
- quién la subió y quién la aprobó, y cuándo;
- el momento en que entró en vigor.

Cada sello se **encadena** con el anterior, porque incluye su resumen. Si después se modifica algo
de lo sellado, la cadena se rompe desde ese punto. Da igual que se modifique desde la aplicación o
directamente en la base de datos.

Las revisiones que ya estaban en vigor al activarla se sellan esa misma noche, o al momento con
**Sellar lo pendiente**.

En **Centro educativo → Integridad de los documentos** se ve cuántos eslabones tiene la cadena y
cuándo se selló el último. Desde ahí se puede:

- **Comprobar la cadena.** Recalcula cada eslabón y comprueba que cada revisión sellada sigue teniendo
  su versión y su fichero. No vuelve a leer el contenido de cada fichero, porque con muchos documentos
  tardaría demasiado para una página; eso lo hace la comprobación completa desde la consola, más
  abajo. Señala por separado:
  - los eslabones que faltan o se han modificado;
  - las revisiones cuyo fichero ya no es el sellado;
  - las revisiones **eliminadas** después de sellarse, por ejemplo al vaciarse la papelera. Una
    revisión eliminada no cuenta como alteración, pero queda constancia de que existió.
- **Descargar la cadena (JSON).** Permite que un auditor la recalcule por su cuenta con cualquier
  herramienta SHA-256. Cada eslabón es el SHA-256 del resumen del anterior, un salto de línea y su
  contenido.

La **comprobación completa** se lanza desde la consola, por ejemplo en una tarea programada. Además de
lo anterior, vuelve a calcular el resumen del contenido de cada fichero sellado y termina con error si
algo no está íntegro:

```bash
php bin/console app:integrity:verify            # todos los centros con la cadena activada
php bin/console app:integrity:verify --centre=29700456 --seal   # sella antes lo pendiente
```

**Sello de tiempo de una autoridad externa (opcional).** La cadena demuestra que nada ha cambiado
desde que se selló, pero no demuestra la fecha ante terceros. Para eso, un administrador de la
plataforma puede indicar en el ajuste global **Autoridad de sellado de tiempo (RFC 3161)** la
dirección de una autoridad, por ejemplo `https://freetsa.org/tsr`.

Cada noche en que la cadena haya crecido, se envía a esa autoridad **solo el resumen** del último
eslabón, nunca nada de los documentos. La autoridad devuelve su firma con la fecha, que certifica ese
eslabón y, con él, todos los anteriores. Las firmas se descargan desde la misma pantalla (ficheros
`.tsr`) y se comprueban con cualquier herramienta RFC 3161:

```bash
openssl ts -verify -digest <resumen del eslabón> -in sello.tsr -CAfile <certificado de la autoridad>
```

Mientras el ajuste esté vacío, la aplicación no contacta con ningún servicio externo.

## Varios centros en un mismo servidor

Un mismo servidor puede alojar varios centros educativos con datos completamente separados. Quien
tiene acceso a más de uno elige con cuál trabajar al entrar, y puede cambiar de centro en cualquier
momento desde el icono junto al nombre del centro, en el menú lateral.

![Pantalla de selección de centro: dos centros, el CEIP Miguel Hernández (Granada) y el IES Ada Lovelace (Málaga), con su localidad y código](img/acceso-seleccion-centro.png)

La pantalla de selección solo aparece a quien pertenece a más de un centro (en los datos de
demostración, el usuario `multicentro`). Cada centro se muestra con su localidad y su código. Ya
dentro, el icono de las dos flechas junto al nombre del centro y del curso, en la cabecera del menú
lateral, vuelve a esta pantalla; quien solo tiene un centro no lo ve.

![Cabecera del menú lateral: nombre del centro, curso académico y, a la derecha, el icono de cambiar de centro](img/acceso-cambiar-centro.png)
