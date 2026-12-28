---
name: nueva-migracion
description: Crea una migración de base de datos en sus tres variantes (MySQL, PostgreSQL y SQLite) y la prueba en todos los motores. Úsalo siempre que cambie el esquema o el mapeo de una entidad de Doctrine.
argument-hint: "[qué cambia en el esquema]"
---

# Nueva migración

Cambio pedido: `$ARGUMENTS`

Lee entera la sección de migraciones de `skills/database.md` antes de empezar: explica el porqué de cada regla y el procedimiento
detallado por motor. Esto es la lista de control.

## Escribirla

1. Mira las dos últimas migraciones de cada carpeta como modelo.
2. Crea el mismo `VersionAAAAMMDDNNNNNN.php` en `migrations/mysql/`, `migrations/postgresql/` y `migrations/sqlite/`, posterior a la
   última que haya.
3. En las tres: guarda de plataforma con `abortIf`, `getDescription()` en español con qué cambia y por qué, y un `down()` que deshaga
   exactamente el `up()`.
4. No dependas del mapeo actual de las entidades (SQL o tipos de DBAL). En SQLite, un UUID sembrado es un literal binario (`X'…'`).
5. Si transforma datos, tiene que tolerar los de una copia de seguridad antigua.
6. Nunca edites ni borres una migración ya publicada: haz otra nueva. Un hook bloquea su edición.

## Probarla

Solo con bases de datos desechables. Exporta siempre `DATABASE_URL` y `MIGRATIONS_PATH` en la misma orden: sin ellas se usaría la base
real de `.env.local`. No toques contenedores de otros proyectos.

Para PostgreSQL, MySQL, MariaDB (contenedores de Docker propios, con puerto aleatorio) y SQLite (un fichero temporal):

1. Migra hasta la versión anterior y siembra filas que ejerciten el cambio.
2. Migra a la última y comprueba los datos, no solo que termine.
3. `php bin/console doctrine:schema:validate` tiene que dar el esquema por sincronizado.
4. Baja a la versión anterior y vuelve a subir.
5. Elimina los contenedores que hayas creado.

Al final, `php bin/phpunit`.

## Contarlo

Di motor por motor qué se ha probado y con qué resultado. Si Docker no está disponible, prueba en SQLite y nombra los motores que
quedan sin probar: no des la migración por terminada. Si los datos perdidos en el `down()` importan, dilo en la descripción.
