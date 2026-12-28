---
name: publicar-version
description: Prepara y publica una versión de ÁTICA Calidad (número, fecha, CHANGELOG, README, comprobaciones, etiqueta y subida), con confirmación antes de subir nada.
argument-hint: "[X.Y.Z]"
disable-model-invocation: true
---

# Publicar una versión

Versión pedida: `$ARGUMENTS` (si está vacío, propón una). Lee antes `skills/release.md`; si algo de aquí lo contradice, manda aquel.

Hasta el paso 6 todo es local y se puede deshacer. Subir la etiqueta publica los ejecutables, la imagen de Docker y la *release*:
no la subas sin el visto bueno expreso del usuario en el paso 6, aunque haya invocado este skill.

## 1. Punto de partida

- La rama es `main` y no hay cambios sin confirmar (`git status --short`). Si los hay, para y pregunta: no los incluyas ni los descartes.
- `git fetch origin --tags`. Si `origin/main` tiene commits que faltan en local, para y dilo.
- Última versión: `git describe --tags --abbrev=0`. Enseña los commits que entrarían: `git log --oneline <etiqueta>..HEAD`.

## 2. Número de versión

Versionado semántico según esos commits: `fix` sube el parche, `feat` sube la menor, y un cambio rupturista (`!`) sube la mayor.
Si el usuario ha dado un número que no encaja o cuya etiqueta ya existe, dilo antes de seguir.

## 3. CHANGELOG

- Cada cambio visible para el usuario tiene entrada en `[Unreleased]`: cabeceras en inglés, texto en español y sin tecnicismos.
  Compara con los commits y propón las que falten. Los cambios internos no llevan entrada.
- Si hay migraciones nuevas (`git diff --name-only <etiqueta>..HEAD -- migrations`), que se diga bajo el título de la versión.
- Pasa el contenido a `## [X.Y.Z] - AAAA-MM-DD` y deja `## [Unreleased]` vacío encima.

## 4. Versión y README

- `config/services.yaml`: `app.version` y `app.pub_date` (la fecha de hoy).
- `make bump-readme`.
- Si han cambiado pantallas, comprueba que el manual y `docs/slides/atica-calidad.md` lo recogen.

## 5. Comprobaciones

Todas tienen que pasar. Si algo falla, para y enseña el error; no publiques con fallos «conocidos».

```bash
composer audit
php scripts/audit-importmap.php
php vendor/bin/phpstan analyse --memory-limit=1G
php bin/phpunit
php bin/console lint:twig templates
php bin/console lint:yaml config translations
php bin/console lint:container
for f in dist/*.sh docker/*.sh; do bash -n "$f"; done
```

Los dos primeros buscan avisos de seguridad en las dependencias de PHP y de JavaScript. No poder comprobarlo (sin red, por ejemplo)
cuenta como fallo, no como que no haya avisos. Repítelos justo antes de subir la etiqueta si ha pasado tiempo: se publican avisos a diario.

Si hay migraciones nuevas, tienen que estar probadas en todos los motores (skill `nueva-migracion`).

Después haz el commit local, solo con los ficheros de la versión: `docs(release): publicar vX.Y.Z`. El autor es el que tenga configurado
git; sin líneas de coautoría ni de atribución.

## 6. Confirmación

Enseña al usuario el número, los commits que incluye, la entrada del CHANGELOG y el resultado de las comprobaciones. Pregunta si
publicas y espera su respuesta.

## 7. Publicar

```bash
git push origin main
git tag vX.Y.Z
git push origin vX.Y.Z
```

Nunca fuerces la subida ni muevas una etiqueta publicada. Sigue los flujos `Tests`, `Build ejecutables standalone` y `Publicar imagen
Docker` hasta que terminen, y di cómo ha acabado cada uno, con el enlace a la *release*.
