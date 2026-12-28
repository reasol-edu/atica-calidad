# Tutorial: diseñar modelos de documento desde cero

Este anexo enseña a **definir modelos de documento** paso a paso, empezando por lo más sencillo y
añadiendo una característica cada vez. Es un tutorial, no una referencia: para ver todas las opciones de
cada bloque, el capítulo [Modelos de documento](12-modelos-de-documento.md) es el sitio. Aquí se
construye algo real: la **programación didáctica** de un módulo de Formación Profesional, la **revisión**
que se hace de ella al acabar cada evaluación y el **informe del departamento** que resume todas las
revisiones.

Los tres documentos existen en papel en el centro (los códigos `MD850201`, `MD850206` e `IN850403`) y se
entregan hoy como ficheros de texto. Al final del anexo funcionan **enlazados**: lo que la programación
dice de sus unidades lo lee la revisión, y lo que dice la revisión lo lee el informe, sin copiar nada a
mano.

> Los ejemplos usan los datos de demostración del centro «IES Ada Lovelace». Si los tienes cargados
> (`php bin/console app:load-demo-tutorial`), los tres modelos ya están hechos y puedes abrirlos para
> comparar con lo que explica cada paso.

## La idea, en cinco minutos

Antes de pulsar nada conviene tener clara la filosofía, porque explica todo lo demás.

**Un modelo es una receta, no un documento.** Define *qué* hay que contar (secciones, campos, tablas)
pero no contiene ningún dato. Cada vez que alguien lo rellena nace un **documento** nuevo con sus datos.

**Los datos no son texto: son datos.** Cuando alguien escribe «160» en la duración de un módulo, la
aplicación sabe que es un número. Por eso puede sumar una columna, calcular un porcentaje, avisar si falta
algo obligatorio o, más adelante, dárselo a otro modelo. Un documento de texto no puede hacer nada de eso.

**Un modelo tiene versiones.** Mientras lo editas trabajas sobre un **borrador**; cuando lo envías, se
convierte en una **revisión** numerada que queda en vigor (tras aprobarla, si el modelo lo pide). Lo que
ya se entregó con una revisión **no cambia nunca**: corregir el modelo no reescribe el pasado.

**Una actividad usa un modelo.** El modelo dice cómo es el documento; la
[actividad](08-actividades.md) dice quién lo entrega, cuándo y una vez por qué (por materia, por
evaluación…). Los dos se configuran por separado, y por eso el mismo modelo sirve a varias actividades.

**La entrega se congela.** Al entregar, los datos se guardan tal como estaban, con la revisión del modelo
con la que se rellenaron. De ahí salen el PDF, el historial y todo lo que otros documentos lean después.

Con estas cinco ideas, el resto del tutorial es aplicar una y otra vez lo mismo: **elegir qué dato es
cada cosa**.

## Paso 1. Un modelo mínimo

Entra en **Gestión → Modelos de documento** y pulsa **Nuevo modelo**.

![Ventana «Nuevo modelo», con el nombre, el código del documento y la carpeta en la que se guardará](img/tutorial-modelos-nuevo.png)

Tres datos:

- **Nombre**: el que verá quien rellene («Programación didáctica (FP)»).
- **Código**: el que saldrá en la cabecera del PDF (`MD850201`). Es el código del documento en vuestro
  sistema de calidad.
- **Carpeta**: dónde se guardan los modelos (y quien aprueba en ella decide las revisiones del modelo).

Pulsa **Crear y editar**. El editor se abre con un modelo vacío y el borrador se guarda solo mientras
escribes.

El esqueleto de cualquier modelo es siempre el mismo:

![Editor del modelo «Programación didáctica (FP)»: arriba el título, el código MD850201, los botones Vista previa y Vista previa en PDF y la barra con «Guardar como nueva revisión»; debajo las pestañas Contenido, Reglas de coherencia, Circuito de aprobación, Indicadores y Ajustes, el índice de secciones a la izquierda y la primera sección, «Datos del módulo», con su primer campo](img/tutorial-editor-estructura.png)

Un modelo se compone de **secciones**, y cada sección de **bloques**: textos, campos y tablas. Empieza
por lo que tiene todo documento: una sección y un par de campos.

1. En **Añadir sección** escribe el título: **Datos del módulo**.
2. Dentro, pulsa **+ Campo**. En **Etiqueta** escribe «Módulo». En **Tipo** deja «Texto corto».
   Marca **Obligatorio**.
3. Añade otro campo: «Ciclo formativo», también texto corto.

Pulsa **Vista previa**: es el documento en blanco, tal como lo verá quien lo rellene. Ya tienes un modelo
funcional; falta publicarlo, pero antes vamos a darle más forma.

**Qué aprendiste:** secciones → bloques → campos; cada campo tiene una etiqueta, un tipo y, si quieres,
es obligatorio.

## Paso 2. Tipos de campo y el nombre interno

El **tipo** del campo decide qué se puede escribir y qué se puede hacer con el dato. Los más usados:

| Tipo | Para qué sirve | Qué permite |
|---|---|---|
| Texto corto | un nombre, un código | filtrar y buscar |
| Texto largo | descripciones, análisis (con negrita, listas…) | texto con formato |
| Número | horas, alumnos, notas | sumar, promediar, mínimos y máximos, decimales |
| Una opción / Varias opciones | un curso, un nivel | elegir entre opciones que escribes tú o que salen de una lista del centro |
| Sí / No, Fecha, Hora | lo que dicen | condiciones y validaciones |
| Calculado | un valor que sale de los demás | lo explicamos en el paso 5 |

Añade a «Datos del módulo» los campos que pide la plantilla de la programación:

![Campo «Curso» del editor: tipo «Una opción» con las opciones «1º» y «2º», la casilla Obligatorio y, al final, el «Nombre interno (opcional)» curso](img/tutorial-editor-campo.png)

- **Curso**: tipo **Una opción**, con las opciones «1º» y «2º». Las opciones se escriben en el propio
  campo; también pueden salir de una [lista del catálogo](12-modelos-de-documento.md#opciones-desde-listas)
  del centro, para que no haya que mantenerlas en cada modelo.
- **Duración del módulo (horas)**: tipo **Número**. Los números dicen cuántos **decimales** admiten
  («Ninguno (entero)» para horas o alumnos), un mínimo, un máximo y una unidad.

![Campo «Duración del módulo (horas)»: tipo Número, Obligatorio, decimales «Ninguno (entero)», mínimo, máximo, unidad «h» y el nombre interno horas_totales](img/tutorial-editor-numero.png)

### El nombre interno: la llave que usarán otros modelos

Fíjate en el último recuadro de cada campo: **Nombre interno (opcional)**. No se ve al rellenar ni en el
PDF. Es un **nombre corto sin espacios ni acentos** (`horas_totales`, `modulo`) con el que *otros* modelos
y las fórmulas encuentran ese dato.

No hace falta ponérselo a todos: **solo a los datos que otro documento tenga que leer**. Pero en cuanto
dudes entre ponerlo o no, ponlo: es gratis y no se puede añadir después a lo que ya se entregó. Las
reglas son sencillas: minúsculas, números y guion bajo, y no repetirlo dentro del mismo modelo (el editor
avisa si lo repites).

**Qué aprendiste:** el tipo decide qué se puede hacer con el dato; el nombre interno es lo que permite
que otro documento lo lea.

## Paso 3. Varias secciones y texto explicativo

La plantilla real de la programación tiene muchos apartados («Introducción», «Metodología»,
«Evaluación»…). En un modelo se organizan en **secciones numeradas y anidables**:

- **+ Añadir sección** crea otra al mismo nivel; **+ Añadir subsección** una dentro de la actual. Con
  **Numerar** marcado, el editor las numera solas (1, 1.1, 1.2…) en pantalla y en el PDF.
- Los textos largos de la plantilla («Resultados de aprendizaje y criterios de evaluación», «Estrategias
  metodológicas»…) son campos **Texto largo**. Si hay un texto que no se toca (una cita de la normativa)
  se pone como bloque **Texto** en modo *fijo*.
- Cada campo admite una **Ayuda para quien rellena**: se ve al rellenar, no se imprime. Sirve para decir
  qué se espera («los del currículo oficial del módulo»).

Con eso ya podrías publicar una programación completa como un formulario largo. Pero la plantilla real
tiene lo que más tiempo hace perder cuando se rellena a mano: **la temporalización**.

## Paso 4. Una tabla: la temporalización

La temporalización es una lista de unidades didácticas con su trimestre, su número y sus horas. Eso es una
**tabla**: una lista de filas con las mismas columnas.

Añade, dentro de la sección «Organización, secuenciación y temporalización», un bloque **+ Tabla**:

![Bloque de tabla «Relación de unidades didácticas»: Filas «Libres (quien rellena añade filas)», nombre interno temporalizacion, cuatro columnas (Trim., Nº, Unidad didáctica y Horas) cada una con su tipo, y en «Horas» el total al pie «Suma» con el nombre del campo horas_previstas](img/tutorial-editor-tabla.png)

- **Filas: libres** significa que quien rellena añade las unidades que necesite (la programación de cada
  módulo tiene un número distinto). Las otras opciones son filas **fijas** (las escribes tú o salen de una
  lista del centro), **tantas como diga un número** o de **doble entrada**.
- Cada **columna** es como un campo: tiene etiqueta, tipo y nombre interno. Aquí: «Trim.» y «Nº»
  (números enteros), «Unidad didáctica» (texto corto) y «Horas» (número entero).
- En «Horas» elige **Total al pie: Suma** y ponle el nombre `horas_previstas`. Con nombre, ese total es
  además **un campo del documento**, que se puede usar en fórmulas y que otros documentos pueden leer.
- Dale a la tabla su propio **nombre interno** (`temporalizacion`). Lo vas a necesitar en el paso 8.
- El **mínimo de filas** (aquí 1) impide entregar una programación sin ninguna unidad.

Quien rellena ve una tabla normal, con **Añadir fila** y el total calculado al pie:

![Tabla «Relación de unidades didácticas» al rellenar: una fila por unidad didáctica con su trimestre, número, nombre y horas, y el total de horas al pie](img/tutorial-rellenar-tabla.png)

**Qué aprendiste:** una tabla es una lista de filas; sus columnas son campos; un total al pie con nombre
es un dato del documento.

## Paso 5. Calcular: una fórmula que revisa por ti

Los documentos reales llevan comprobaciones que hoy se hacen con la calculadora. Por ejemplo: ¿cuadran las
horas de las unidades con las del módulo?

Añade, debajo de la tabla, un campo de tipo **Calculado (con una fórmula)** llamado «Horas del módulo sin
asignar a ninguna unidad». La fórmula es una resta: el campo «Duración del módulo» menos el total de la
tabla.

![Campo calculado «Horas del módulo sin asignar a ninguna unidad»: la fórmula se escribe con etiquetas de colores, que son los datos (la duración del módulo y el total de horas previstas), y cero decimales](img/tutorial-editor-calculado.png)

No se escribe a mano: con **[ ] Insertar un dato** eliges «Duración del módulo» y el total de las horas de la lista,
y se colocan como **etiquetas de colores**. Con **ƒ Insertar una función** tienes la suma, la media, el
mínimo, el máximo y el recuento. Cada etiqueta recuerda a qué campo apunta aunque después le cambies el
nombre. Si escribes algo que no se entiende, el editor lo señala y propone cómo arreglarlo (más en el
[editor de fórmulas](12-modelos-de-documento.md#editor-de-formulas)).

Dos sitios más donde calcular, sin escribir fórmulas:

- en una **columna calculada** de una tabla, el recuadro **Resumen de la fila** suma, promedia o saca un
  porcentaje de otras columnas **de la misma fila**;
- las **Reglas de coherencia** (pestaña propia) impiden entregar si algo no se cumple, con el mensaje que
  escribas: «Las horas de las unidades no pueden pasar de la duración del módulo».

**Qué aprendiste:** los datos de un documento se pueden calcular a partir de otros, y las comprobaciones
se escriben una vez en el modelo en vez de revisarse a ojo en cada entrega.

## Paso 6. Detallar cada unidad: secciones que se repiten

La plantilla de la programación dedica un apartado entero (el 10) a **desarrollar cada unidad
didáctica**: resultados de aprendizaje, contenidos, actividades, instrumentos de evaluación. Son los mismos
cuatro apartados para cada unidad, y las unidades son las filas de la tabla de temporalización.

En vez de copiar la sección a mano, se le dice que **se repita una vez por fila de la tabla**:

![Sección «Unidad ‹Nº›. ‹Unidad›»: su título combina dos etiquetas con el número y el nombre de la unidad, y el desplegable «Repetición y condición de la sección» muestra «Se repite una vez por fila de una tabla» con la tabla «Relación de unidades didácticas»](img/tutorial-editor-repetir.png)

1. Añade una **sección** nueva con los cuatro campos de texto largo de la unidad.
2. En su desplegable **Repetición y condición de la sección** elige *Se repite una vez por fila de una
   tabla* y la tabla «Relación de unidades didácticas».
3. En el **título**, pulsa **{ } Insertar referencia** y elige el número y el nombre de la unidad: cada
   copia se titulará «Unidad 3. Funciones y módulos».

Al rellenar, la persona añade las unidades en la tabla y **aparece sola una sección por cada una**; si
añade, quita o renombra una unidad, las secciones la siguen. Cada copia se pliega con la flecha de su
título.

![Una de las secciones repetidas al rellenar, «Unidad 1. Introducción a la programación», con sus cuatro cuadros de texto con formato: resultados de aprendizaje, contenidos, actividades e instrumentos de evaluación](img/tutorial-rellenar-unidad.png)

La repetición puede ser también por un número, por las filas de una tabla de entregas (lo verás en el
paso 10) o una vez por elemento de una lista del centro.

**Qué aprendiste:** una tabla puede *dirigir* secciones enteras: lo que se escribe en la tabla decide
cuántas secciones hay.

## Paso 7. Encabezado, aprobación y publicación

Tres ajustes más antes de publicar:

- **Encabezado y pie** (pestaña *Ajustes*): lo que se repite en lo alto y al pie de cada página del PDF.
  Por defecto es el del centro (logotipos, nombre, título, código, revisión y página); solo hace falta
  personalizarlo si este modelo es distinto.

  ![Pestaña Ajustes del modelo: el encabezado predeterminado del centro con los logotipos, el nombre del centro, el título, el código, la revisión y la página](img/tutorial-editor-encabezado.png)
- **Circuito de aprobación**: quién tiene que revisar y aprobar cada documento entregado, y en qué orden.
  La programación la revisa primero la jefatura de su departamento y después la aprueba Jefatura de Estudios.

  ![Pestaña Circuito de aprobación: «Jefatura del departamento» (jefe/a de departamento, del elemento del documento) y «Jefatura de estudios» (cualquiera con ese perfil)](img/tutorial-editor-aprobacion.png)
- **Guardar como nueva revisión**: envía el borrador. Si el modelo necesita aprobación, la persona que
  aprueba en la carpeta recibe un aviso; cuando la aprueba, es la revisión en vigor. Desde ese momento se
  puede conectar a una **actividad** y rellenar.

Ya tienes el modelo de la programación completo. Crea una actividad «Programación didáctica (FP)» que lo
use, entregada por **módulo y grupo**. En el catálogo de Responsabilidades eso es una lista con la forma
que crea la importación de Séneca: los **grupos** (1º DAM, 1º DAW…) y, debajo de cada uno, los **módulos**
que cursa. Cada hoja de la lista (1º DAM › Programación) es una entrega, y quien imparte ese módulo en ese
grupo la rellena:

![Formulario de la programación didáctica de 1º DAW › Programación, borrador de Noelia Bravo: los datos del módulo, el índice de secciones a la izquierda con una sección por cada unidad y el avance de los datos obligatorios](img/tutorial-rellenar-datos.png)

## Paso 8. Leer los datos de otro documento: la revisión

Al acabar cada evaluación, cada docente **revisa** su programación: cuántas horas ha impartido de las
previstas en cada unidad. La plantilla real (`MD850206`) tiene una tabla con una fila por unidad, y la
persona que revisa **vuelve a escribir las unidades y las horas programadas** que ya escribió en la
programación. Es el mismo dato, copiado a mano.

Aquí aparece la herramienta más potente del sistema: una **tabla que lee las filas de otra tabla**. En el
modelo de la revisión añade una tabla y en **Filas** elige **Una por entrega de otra actividad**:

![Bloque de tabla de la revisión: Modelo de las entregas «Programación didáctica (FP)», Filas «Organización, secuenciación y temporalización · Relación de unidades didácticas», Columnas de la entrega marcadas «Unidad didáctica» y «Horas», Qué entregas «La del mismo elemento», y debajo las columnas que llegan de la entrega](img/tutorial-revision-editor.png)

Más abajo, en el mismo bloque, están las columnas propias:

![Las columnas propias de la misma tabla: «Horas impartidas», un número con su suma al pie, y «Temporalización», con las opciones Excesiva, Suficiente e Insuficiente](img/tutorial-revision-editor-columnas.png)

- **Modelo de las entregas**: el que rellenan los documentos de los que se leen datos (la programación).
  Tiene que estar en vigor.
- **Filas**: dos formas. *Una fila por entrega* trae un dato suelto de cada documento; *una fila por cada
  fila de una tabla del modelo* trae **las filas de esa tabla**: aquí, cada unidad de la temporalización.
  Se elige entre las tablas que tienen **nombre interno** (por eso se lo pusiste en el paso 4).
- **Columnas de la entrega**: se marcan las columnas de esa tabla que se quieren ver. «Unidad didáctica» y
  «Horas» llegan como columnas de solo lectura; en la primera columna, la **procedencia**: de qué
  documento sale cada fila.
- **Qué entregas**: *la del mismo elemento* lee la programación del **mismo módulo y grupo** que esta
  revisión; *las de los elementos asociados a quien entrega* trae las de todos los módulos de un
  departamento (para el informe); *todas* trae todas.
- Añade además las **columnas propias** que la persona rellena sobre cada fila: **Horas impartidas**
  (número entero, con total al pie «Suma» y nombre `horas_impartidas`) y **Temporalización** (una opción:
  excesiva, suficiente, insuficiente).

Y debajo, los **cálculos** del documento real, sin copiar nada: el número de unidades impartidas, el porcentaje
de desarrollo de la programación y el de horas impartidas, que son campos calculados con el recuento de la
columna de horas impartidas y los totales. Al rellenar:

![Formulario de la revisión de la 2ª evaluación de 1º DAM › Programación: la tabla trae las seis unidades de la programación con sus horas, y la persona escribe las horas impartidas y elige si la temporalización fue excesiva, suficiente o insuficiente; el aviso de arriba dice que se ha rellenado con lo entregado en la 1ª](img/tutorial-revision-rellenar.png)

La tabla se **lee del documento entregado**: mientras la revisión es un borrador se actualiza con el botón
**Actualizar** (y siempre al abrirla); al entregarla, los datos se **congelan**. Si después la programación
cambia, la revisión ya entregada conserva lo que leyó, y la página avisa de que hay datos más recientes
con un botón para crear una revisión nueva.

![La revisión entregada de la 1ª evaluación de 1º DAM › Programación, aprobada, versión 1: el profesorado y la tabla con las seis unidades de la programación, sus horas programadas (total 160), las impartidas (total 72) y cómo fue la temporalización de las tres ya impartidas](img/tutorial-revision-entregada.png)

**Qué aprendiste:** una tabla puede *leer* las filas de otro documento por su nombre interno, se rellena
sola, se puede completar con columnas propias y se congela al entregar. Esto es lo que elimina la copia a
mano entre documentos.

## Paso 9. Un modelo por grupo: el alcance de cada tabla

Una consecuencia del paso anterior: la programación se entrega **por módulo y grupo** (una hoja de la lista,
1º DAM › Programación), y la revisión también, así que cada revisión lee **la programación de su mismo
elemento**: la de ese módulo en ese grupo, no la de otro.

La regla general para elegir **Qué entregas** lee una tabla:

| Quieres que la tabla… | Elige |
|---|---|
| lea el documento del **mismo** módulo y grupo | La del mismo elemento |
| lea los de **todos los módulos de un departamento** (para el informe) | Las de los elementos asociados a quien entrega |
| lea los de **todos** | Todas las entregas de la actividad |

Para que «las de los elementos asociados a quien entrega» sepa qué módulos son de cada departamento, cada
**hoja** de la lista se asocia a su departamento en
[Responsabilidades](06-responsabilidades.md): un grupo mezcla módulos de varios departamentos (en 1º DAM,
Programación es de Informática y Lengua de otro), así que la asociación va en el módulo, no en el grupo. Se
hace **una vez** en el catálogo y sirve para todo: entregas, tablas, informes. Los docentes de cada módulo
se asocian igual, o llegan con la importación de Séneca.

## Paso 10. Resumir muchos documentos en uno: el informe del departamento

Cada trimestre la jefatura de departamento entrega un **informe** (`IN850403`) con una tabla resumen de
todos sus módulos y, debajo, sus conclusiones. Los números del resumen son los de las revisiones: ya están
en el sistema. El informe los **lee**, esta vez con la otra forma de tabla («una fila por entrega»):

![Bloque de tabla del informe: modelo de las entregas «Revisión de la programación didáctica (FP)», Filas una por entrega, columnas de la entrega Desarrollo programación, Horas impartidas, Alumnado evaluado, Alumnado aprobado y Aprobados, y la primera de ellas con su total al pie, la media](img/tutorial-informe-editor.png)

Las demás columnas se configuran igual, salvo la última, que lleva un total personalizado:

![Última columna de la tabla, «Aprobados (%)»: el total al pie es «Personalizado (fórmula)», la suma de aprobados entre la suma de evaluados por cien](img/tutorial-informe-editor-total.png)

- Cada columna lee un **campo con nombre interno** de la revisión (`pct_desarrollo`, `pct_horas`,
  `alumnado_evaluado`…), con sus decimales y su **total al pie**: la media de los porcentajes y la suma de
  alumnos.
- El porcentaje de aprobados del departamento **no es la media** de los porcentajes de cada módulo: pesa
  más el módulo con más alumnado. Para eso, el total de esa columna es **Personalizado**, con una fórmula:
  la suma de aprobados entre la suma de evaluados por cien.
- **Qué entregas**: las asociadas a quien entrega; la jefatura de Informática ve **los módulos de su
  departamento**, no los de otro. Y como la revisión y el informe se entregan «una por evaluación», la
  tabla lee solo las revisiones **de la misma evaluación** que el informe que se está rellenando.

Al rellenar, cada fila dice si su revisión está entregada, y puedes **Recordar** a quien aún no la ha
entregado:

![Informe de la 1ª evaluación: «Módulos del departamento», con una fila por módulo y grupo (Programación 1º DAM entregada y aprobada, las otras sin empezar con el botón Recordar), las columnas leídas de cada revisión y el contador «Entregadas 1 de 5»](img/tutorial-informe-rellenar.png)

### Una sección por cada módulo

La plantilla real tiene la tabla «Dificultades encontradas» con grupo, problemas y soluciones. Con lo que
sabes del paso 6, es más cómodo **una sección por módulo**: se repite por las filas de la tabla de
entregas, y la jefatura escribe los problemas y las soluciones de cada módulo en su sección.

![Una de las secciones del informe, «Dificultades encontradas: 1º DAM › Programación», con los cuadros «Problemas» y «Soluciones propuestas»; el índice de la izquierda tiene una sección por cada módulo](img/tutorial-informe-secciones.png)

Si la tabla de arriba solo importa como fuente de las secciones, se puede ocultar y mostrar **solo las
secciones**.

**Qué aprendiste:** los documentos se pueden encadenar (programación → revisión → informe); cada
eslabón lee solo lo que necesita de los anteriores; los totales se calculan y se congelan.

## Resumen: cómo se piensa un modelo

Cuando tengas que modelar un documento nuevo del centro, el orden es siempre este:

1. **¿Qué datos hay?** Cada dato es un campo con su tipo. Lo que se repite en lista, una tabla.
2. **¿Qué sale de otros datos?** Fórmulas, totales, reglas de coherencia.
3. **¿Qué se repite?** Secciones que siguen a una tabla o a un número.
4. **¿Qué debe leer otro documento?** Nombre interno en esos datos, y una tabla de entregas en el otro
   modelo.
5. **¿Quién lo rellena, quién lo aprueba y cuándo?** Es la actividad y el circuito de aprobación, no el
   modelo.

Y la regla para no perderse: **mide una vez, copia nunca**. Si un dato ya está en un documento entregado,
el siguiente documento debe leerlo, no volver a escribirlo.

## Dónde seguir

- [Modelos de documento](12-modelos-de-documento.md): todas las opciones de cada bloque, la aprobación,
  los indicadores calculados desde los documentos y el explorador de datos.
- [Actividades](08-actividades.md): cómo se configura una actividad que se entrega rellenando un modelo
  (una entrega por materia y evaluación, plazos, quién entrega).
- [Responsabilidades](06-responsabilidades.md): el catálogo de listas (módulos y grupos, evaluaciones)
  sobre el que se reparten las entregas.
