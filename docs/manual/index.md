# Introducción

**ÁTICA Calidad** es una aplicación web de gestión documental pensada para servir de apoyo al
sistema de gestión de la calidad (SGC) de un centro educativo: un lugar centralizado donde
organizar la documentación, los plazos y los responsables del sistema de calidad, con acceso
diferenciado por docente y por centro.

Este manual describe la aplicación en su estado actual y crecerá a la vez que ella.

## Quién es quién

- **Docente** — consulta los documentos y el calendario del centro, entrega lo que se le pide y comunica
  incidencias. Lo que tiene pendiente está en el **Inicio**.
- **Responsable de calidad** — coordina el sistema de gestión de la calidad del centro.
- **Auditor/a interno/a** — realiza las auditorías internas del sistema de gestión de la calidad.
- **Administración del centro** — configura el centro educativo y tiene acceso completo a sus
  datos. Este papel corresponde, normalmente, al **equipo directivo**.
- **Administración de la plataforma** — mantiene el servidor y puede gestionar todos los centros
  alojados en él.

El detalle completo de lo que puede hacer cada perfil está en
[Permisos de un vistazo](11-permisos-de-un-vistazo.md).

## Acceso a la aplicación

Solo el profesorado registrado puede acceder, con usuario y contraseña propios o mediante
autenticación externa (iSéneca). Un mismo servidor puede alojar **varios centros educativos** con
datos completamente separados; quien pertenece a más de un centro elige con cuál trabajar al
entrar y puede cambiar de centro en cualquier momento desde el menú lateral.

![Pantalla de acceso: campos de usuario y contraseña y botón para entrar](img/acceso-login.png)

La pantalla de acceso pide el **usuario** (el de Séneca, IdEA) y la **contraseña**. Tras cinco
intentos fallidos seguidos, el acceso se bloquea durante unos minutos para dificultar que alguien
adivine una contraseña. Quien pertenece a más de un centro ve a continuación la pantalla de
selección, descrita en [Varios centros en un mismo servidor](05-administrar-el-centro.md#varios-centros-en-un-mismo-servidor).

### Los filtros se guardan en la dirección {#filtros-en-la-direccion}

Al buscar o filtrar en **Mis actividades**, el **calendario** o los listados de administración
(docentes, centros, registro de actividad, avisos por correo) y de **Mejora continua**, la búsqueda,
los filtros y el orden se añaden a la dirección de la página. Así:

- al **recargar** la página o **volver atrás** desde otra, el listado sigue filtrado como lo dejaste;
- puedes **guardar el enlace** en favoritos o **enviarlo** a un compañero, que lo abrirá con los mismos
  filtros (si tiene permiso para verlo).

La dirección solo lleva los filtros que estás usando; al quitarlos, desaparecen de ella.

## Ayuda en cada pantalla {#ayuda}

El botón **Ayuda** (en el móvil, el signo de interrogación), arriba a la derecha, abre en otra pestaña el
capítulo de este manual que explica la pantalla en la que estás. Necesita conexión a Internet, salvo que tu
centro tenga su [propia copia del manual](01-instalacion-y-puesta-en-marcha.md).

## Cómo usar este manual

Empieza por la **guía rápida** de tu perfil. Es una página con lo que harás habitualmente y enlaces al
detalle:

- [Docente](21-guia-docente.md)
- [Responsable de calidad](22-guia-calidad.md)
- [Equipo directivo](23-guia-direccion.md)
- [Auditoría interna](24-guia-auditoria.md)

El resto no hace falta leerlo de principio a fin; ve directamente a lo que necesites:

- **¿Quieres cambiar tu contraseña, tu correo o los avisos que recibes?** Consulta
  [Mi perfil](20-mi-perfil.md).
- **¿Vas a configurar el centro o a empezar un curso?** Consulta
  [Preparar el curso académico](02-preparar-el-curso-academico.md) y
  [Administrar el centro educativo](05-administrar-el-centro.md).
- **¿Eres responsable de calidad, o vas a repartir tutorías, jefaturas u otras responsabilidades
  del centro?** Consulta [Responsabilidades](06-responsabilidades.md).
- **¿Vas a organizar la documentación del sistema de calidad, o buscas cómo subir o consultar un
  documento?** Consulta [Documentos](07-arbol-documental.md).
- **¿Buscas tus plazos pendientes, o cómo entregar o revisar una actividad?** Consulta
  [Actividades](08-actividades.md).
- **¿Vas a crear un formulario que el profesorado rellene en línea, o te toca rellenar uno?** Consulta
  [Modelos de documento](12-modelos-de-documento.md); si quieres aprender a diseñarlos desde cero, con
  un ejemplo real, sigue el [tutorial](19-tutorial-modelos.md).
- **¿Algo no funciona como debería, o te han asignado un análisis o una acción?** Consulta
  [Mejora continua](09-mejora-continua.md).
- **¿Vas a instalar la aplicación o mantener el servidor?** Todo lo técnico está en los
  últimos anexos. Empieza por [Instalación y puesta en marcha](01-instalacion-y-puesta-en-marcha.md);
  los siguientes detallan casos concretos: [Ubuntu Server paso a paso](16-ubuntu-instalacion-manual.md),
  [despliegue continuo](17-despliegue-continuo.md), [Cloudflare Tunnel](18-cloudflare-tunnel.md) y
  [Plesk](15-despliegue-en-plesk.md). Con la aplicación ya en marcha, sigue por
  [Administrar la plataforma](10-administrar-la-plataforma.md). Si no instalas ni administras el
  servidor, puedes saltártelos por completo.
- **¿No conoces un término?** Está en el [Glosario](14-glosario.md), al final del manual.

## Sobre el proyecto

ÁTICA Calidad es software libre, publicado bajo licencia
[AGPL-3.0](http://www.gnu.org/licenses/agpl.html) y desarrollado con [Symfony](https://symfony.com).
