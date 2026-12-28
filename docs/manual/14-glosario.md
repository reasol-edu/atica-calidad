# Anexo: Glosario

**Centro educativo**
: Unidad organizativa principal de la aplicación. Un mismo servidor puede alojar varios, con datos
completamente separados.

**Curso académico**
: Periodo anual de un centro (p. ej. «2026-2027»). Cada centro tiene siempre un curso **activo**,
el que se muestra por defecto al profesorado.

**SGC**
: Sistema de gestión de la calidad: el conjunto de procesos, documentación y responsables que
ÁTICA Calidad ayuda a organizar.

**Responsable de calidad**
: Perfil que coordina el sistema de gestión de la calidad de un centro.

**Auditor/a interno/a**
: Perfil que realiza las auditorías internas del sistema de gestión de la calidad de un centro.

**Responsabilidades**
: Sección del menú lateral, accesible a la persona responsable de calidad, al equipo directivo y a la
administración, donde se gestionan el catálogo del centro, los perfiles específicos y sus asignaciones.

**Catálogo del centro**
: El conjunto de las listas propias del centro (grupos, departamentos, materias…), gestionado desde
**Responsabilidades → Catálogo del centro**. Cuando algo del programa pide «un elemento del catálogo» o «una
lista del catálogo», se refiere a él — ver [Catálogo del centro](06-responsabilidades.md#catalogo-del-centro).

**Lista**
: Jerarquía propia de nombres, con la profundidad que se necesite (p. ej. «Grupo» → «1º ESO» → «1º
ESO-A»), gestionada desde **Responsabilidades → Catálogo del centro**. Sirve de base para construir perfiles
específicos sin repetir trabajo.

**Lista del catálogo como fuente de opciones**
: Un campo de opciones de un [modelo de documento](12-modelos-de-documento.md#opciones-desde-listas) puede
tomar sus opciones de una lista del catálogo del centro: se leen de la lista cada vez que se rellena (un
elemento nuevo aparece solo), y lo ya entregado conserva los nombres con que se entregó.

**Elemento del catálogo**
: Cada nodo de una lista, a cualquier profundidad. Puede estar activo o inactivo, y puede asociarse
a uno o varios elementos de sus listas asociadas (una materia con su departamento y sus
evaluaciones) o a perfiles sin lista; además de las suyas, hereda las de todos los elementos de los
que cuelga.

**Listas asociadas**
: Las listas con cuyos elementos se pueden asociar los de una lista («Materia» con «Departamento» y
«Evaluación»). Se eligen en el panel de la propia lista. Quién entrega cada elemento lo decide la
actividad: el perfil de su carpeta que usa una de esas listas.

**Docente asociado (a un elemento)**
: Docente que imparte un elemento del catálogo (una materia, un grupo…). Se acumula a lo largo de la
rama como las asociaciones con perfiles y solo cuenta si está en el curso activo. En las actividades
con la casilla «Los docentes asociados a cada elemento también lo entregan», rellena y entrega el
documento de su elemento, o el suyo propio si la entrega es individual (ver
[Docentes asociados](06-responsabilidades.md#docentes-asociados)).

**Perfil específico**
: Responsabilidad personalizada que cada centro crea en **Responsabilidades → Quién
hace qué → Crear y organizar perfiles**. Puede asignar docentes directamente, o asociarse a un elemento de una lista para
generar automáticamente un subperfil por cada hoja descendiente. Puede estar activo o inactivo. Es
ante todo un registro documental, sin efecto sobre los permisos de administración general — pero sí
puede usarse para restringir a quién se muestra un evento del calendario, o quién ve o gestiona una
sección o una carpeta de «Documentos» (ver [Documentos](07-arbol-documental.md)).

**Subperfil**
: Perfil «virtual» que aparece automáticamente cuando un perfil específico está asociado a un
elemento del catálogo: hay uno por cada hoja descendiente de ese elemento, y cada uno tiene sus propios
docentes asignados. No existe como entidad aparte; desaparece si cambia la asociación del perfil.

**Quién hace qué** (antes, «Asignar perfiles»)
: Pantalla de **Responsabilidades** (y de **Centro educativo**) con los cargos que dan permisos y,
debajo, los docentes de cada perfil específico, por perfil o por docente, pensada también para detectar de un vistazo docentes
que ya no pertenecen al curso académico activo.

**Documentos** (antes, «Árbol documental»)
: Sección del menú lateral, visible para todo el profesorado, donde vive la documentación del
sistema de gestión de la calidad: secciones, carpetas, documentos y revisiones. Ver
[Documentos](07-arbol-documental.md).

**Sección (de «Documentos»)**
: Nodo de la estructura de «Documentos», con la profundidad que se necesite. Se gestiona desde
la pestaña **Editar secciones**, reservada a responsable de calidad, equipo directivo/admin. del centro
y admin. de la plataforma. Puede restringirse a perfiles/subperfiles de Responsabilidades; la
restricción no se hereda a sus subsecciones.

**Carpeta**
: Contenedor de documentos dentro de una sección de «Documentos». Se crea y configura desde la
pestaña **Todos**, también reservado a responsable de calidad/equipo directivo/admin. Tiene cuatro
listas independientes de perfiles/subperfiles — responsables, de subida, de visibilidad y
de aprobación — que determinan quién puede ver y gestionar su contenido (ver
[Permisos sobre una carpeta](07-arbol-documental.md#permisos-sobre-una-carpeta)). Puede marcarse
como **obsoleta** para ocultarla sin eliminar nada.

**Documento**
: Fichero con nombre propio dentro de una carpeta, con un historial de una o varias **revisiones**.
Se descarga siempre su **revisión activa**.

**Revisión**
: Cada versión numerada de un documento, con su propio fichero. Si hay un **circuito de
aprobación**, queda pendiente hasta que se aprueba (pasa a ser la revisión activa) o se rechaza.

**Circuito de aprobación**
: Los pasos, de revisar o de aprobar, por los que pasa una versión antes de entrar en vigor. Lo tiene la carpeta y, para sus documentos
rellenados, puede tenerlo el modelo — ver [Circuito de aprobación](07-arbol-documental.md#circuito-de-aprobacion).

**Revisión activa**
: La revisión de un documento que se descarga y se muestra por defecto. Se elige automáticamente al
aprobar una revisión pendiente, o manualmente por quien es responsable de la carpeta.

**Equipo directivo**
: Docentes con acceso a la administración de un centro concreto (creación de cursos académicos,
gestión de docentes, ajustes del centro...), sin necesidad de ser administradores globales.

**Administrador/a global**
: Cuenta con acceso a la administración de todos los centros alojados en el servidor.

**Ajuste bloqueado**
: Valor de configuración fijado por un nivel superior (global o de centro) que los niveles
inferiores no pueden sobrescribir.

**Actividad**
: Tarea o plazo periódico del sistema de gestión de la calidad, agrupada en una **categoría de
actividades**, con fecha límite (día y mes, se repite cada curso). Puede llevar una carpeta de
«Documentos» vinculada (entonces se completa entregando un documento) o no (se completa a
mano). Ver [Actividades](08-actividades.md).

**Categoría de actividades**
: Nodo que agrupa actividades, con la profundidad que se necesite — misma idea que las secciones
de «Documentos». Se gestiona en **Actividades → Todas**.

**Entrega**
: El documento que se sube para completar una actividad con carpeta vinculada — es, técnicamente,
un documento más de esa carpeta. Se aprueba con las mismas reglas que
cualquier otro documento del centro.

**Ámbito de entrega**
: Si una actividad es **por perfil** (una entrega compartida por todos los que tienen ese
perfil/subperfil) o **individual** (cada docente entrega la suya).

**Una entrega por cada…**
: Listas del catálogo por las que una actividad con carpeta multiplica sus entregas: con «Evaluación»,
una revisión por materia y evaluación. Una de ellas puede marcar los plazos (cada evaluación con sus
fechas) — ver [Una entrega por…](08-actividades.md#una-entrega-por).

**Completado al entregar**
: Modo de una actividad con carpeta en el que no hay botón de completar: se considera hecha en
cuanto se publican todos los documentos que hay que entregar. Lo contrario es «a mano».

**Acuse de lectura**
: Confirmación de que un docente ha leído la versión en vigor de un documento. Se activa por carpeta
— ver [Acuse de lectura](07-arbol-documental.md#acuse-de-lectura).

**Papelera**
: Donde quedan los documentos y las actividades eliminados antes de borrarse para siempre (30 días
por defecto, configurable). Desde ella, la dirección y la persona responsable de calidad pueden recuperarlos
tal como estaban — ver [Papelera](07-arbol-documental.md#papelera).

**Recordar a pendientes**
: Botón de una actividad que envía un correo a cada docente que aún la tiene por hacer — ver
[Recordar a pendientes](08-actividades.md#recordar-a-pendientes).

**Incidencia**
: Algo que no funciona como debería, comunicado por cualquier docente desde **Mejora continua**. La
persona responsable de calidad la clasifica como no conformidad, observación u oportunidad de mejora, o la
descarta — ver [Mejora continua](09-mejora-continua.md).

**No conformidad (NC)**
: Incumplimiento de un requisito de la norma, de un procedimiento del centro o de un compromiso. Se
analizan sus causas, se definen acciones correctivas y se comprueba que han sido eficaces — ver
[El ciclo de una ficha](09-mejora-continua.md#el-ciclo-de-una-ficha).

**Observación (OB)**
: Situación que todavía no es un incumplimiento pero podría llegar a serlo.

**Oportunidad de mejora (OM)**
: Algo que ya funciona y podría ir mejor.

**Causa raíz**
: La causa de fondo de una no conformidad que, si se elimina, evita que vuelva a pasar. Suele
buscarse con la técnica de los **5 porqués**.

**Acción reparadora, correctiva, preventiva y de mejora**
: La reparadora arregla el efecto inmediato; la correctiva elimina la causa para que no vuelva a
ocurrir; la preventiva evita un problema que aún no ha ocurrido; la de mejora mejora algo que ya
funciona — ver [Acciones](09-mejora-continua.md#acciones).

**Modelo de documento**
: Documento con estructura (secciones, textos, campos y tablas) que se rellena en línea. Es un documento
de «Documentos» con versiones propias; una actividad puede pedir que se entregue rellenándolo —
ver [Modelos de documento](12-modelos-de-documento.md).

**Guion**
: Texto de partida para redactar un documento en la aplicación. Se copia al empezar a escribir; no tiene campos ni reúne datos, a
diferencia de un modelo de documento — ver [Guiones](07-arbol-documental.md#guiones).

**Documento redactado en la aplicación**
: Documento que se escribe en «Documentos» en lugar de subir un fichero. Cada versión publicada es una revisión en PDF — ver
[Redactar un documento](07-arbol-documental.md#redactar-un-documento).

**Ciclo de vida de un documento**
: El camino desde que nace hasta que se retira, distinto según sea un fichero subido, un texto escrito en la aplicación, un modelo o una
entrega — ver [El ciclo de vida de un documento](25-ciclo-de-vida.md).

**Tabla de entregas**
: Tabla de un modelo con una fila por cada entrega de otra actividad, que trae datos de esas entregas
(el cumplimiento de cada materia en el informe del departamento) junto a columnas propias. Se lee al
rellenar, se vuelve a leer al entregar y queda fija en el documento entregado — ver
[Tablas con una fila por entrega de otra actividad](12-modelos-de-documento.md#tablas-de-entregas).

**Indicador**
: Medida de cómo va un proceso del centro (por ejemplo, el alumnado que promociona), con su meta y su
umbral de alerta en cada curso. Sus valores se registran en cada periodo de su calendario de medición
— ver [Indicadores](09-mejora-continua.md#indicadores).

**Calendario de medición**
: Lista de periodos con nombre y fechas («1.ª evaluación», «Final 1», «Final 2»...) que dice cuándo
se miden los indicadores que lo usan en un curso — ver
[Calendarios de medición](09-mejora-continua.md#calendarios-de-medicion).

**Meta y umbral de alerta**
: La meta es el valor que un indicador quiere alcanzar (o no superar, si menos es mejor); entre la
meta y el umbral, el valor está en *Alerta*, y más allá, *Fuera de meta*.

**Auditoría interna**
: Comprobación planificada, con una lista de puntos, de que un proceso funciona como se ha
establecido. Lo que se encuentra se convierte en fichas de Mejora continua — ver
[Auditoría interna](09-mejora-continua.md#auditoria-interna).

**Programa de auditorías**
: Las auditorías internas de un curso —qué se audita, en qué mes y quién—, que prepara la
persona responsable de calidad y aprueba el equipo directivo.

**Lista de comprobación**
: Los puntos que se revisan en una auditoría, con el apartado de la norma y cómo comprobar cada uno.
El centro tiene una biblioteca, que se puede cargar con las de la ISO 9001.

**Personas auditadas**
: Quienes son responsables de las carpetas de los procesos que audita una auditoría. Reciben su
informe y ven sus fichas.

**Revisión por la dirección**
: Reunión en la que el equipo directivo repasa, para un periodo, cómo va el sistema de calidad y
decide qué cambiar. Se cierra con sus datos fijados y un acta en PDF, y sus decisiones son acciones
del plan de mejora — ver [Revisión por la dirección](09-mejora-continua.md#revision-por-la-direccion).

**Plan de mejora**
: Las acciones preventivas y de mejora que el centro se propone en un curso, sin que haya una
incidencia detrás, cada una con su código (`PM-AAAA-NNN`), responsable, plazo y evidencias — ver
[Plan de mejora](09-mejora-continua.md#plan-de-mejora).

**Verificación de eficacia**
: Comprobación, pasado un tiempo desde que se terminan las acciones de una no conformidad, de que el
problema se ha resuelto de verdad. Si no, la no conformidad vuelve al análisis de causas.

**Resumen diario**
: Modo de aviso por correo que agrupa lo pendiente de un día en un único correo, en vez de un aviso
individual por cada evento — ver [Ajustes disponibles](10-administrar-la-plataforma.md#ajustes-disponibles).

**Registro de actividad**
: Registro de auditoría de seguridad con lo que hace cada usuario (accesos, altas, cambios,
descargas, subidas) y desde qué dirección IP. Lo consultan solo los administradores de la
plataforma, en **Administración → Registro de actividad** — ver
[Registro de actividad](10-administrar-la-plataforma.md#registro-de-actividad).

**Proxy de confianza**
: Dirección IP de un proxy inverso, balanceador o túnel del que la aplicación acepta la cabecera
`X-Forwarded-For` para conocer la IP real del usuario. Se declara con `SYMFONY_TRUSTED_PROXIES` —
ver [IP del usuario y proxies de confianza](10-administrar-la-plataforma.md#registro-de-actividad).
