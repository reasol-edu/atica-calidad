# Anexo: Despliegue continuo en Ubuntu Server

Con despliegue continuo, el servidor se actualiza solo cada vez que se publica una nueva versión
de ÁTICA Calidad, sin intervención manual. Este anexo asume una instalación en Ubuntu Server como la
descrita en
[Instalación y puesta en marcha](01-instalacion-y-puesta-en-marcha.md#despliegue-en-ubuntu-server-2604)
(automatizada con `install-ubuntu.sh` o [paso a paso](16-ubuntu-instalacion-manual.md)).

Lo hace un **temporizador** del propio servidor, que comprueba cada 15 minutos si hay versión nueva y,
si la hay, lanza el script de actualización. No hay que abrir puertos ni configurar nada en GitHub.

## Activar la actualización automática {#activar-la-actualizacion-automatica}

El script `dist/setup-update-timer.sh` del repositorio lo deja todo preparado: descarga
`atica-calidad-update.sh`, crea el servicio y el timer de systemd, y activa el timer. Es idempotente
(puede volver a ejecutarse sin duplicar nada, p. ej. para refrescar `atica-calidad-update.sh` a su
última versión):

```bash
curl -fsSL https://raw.githubusercontent.com/reasol-edu/atica-calidad/main/dist/setup-update-timer.sh \
  | sudo bash
```

Verifica que el timer está activo:

```bash
systemctl list-timers atica-calidad-update.timer
```

Para forzar una comprobación inmediata sin esperar al siguiente disparo:

```bash
sudo systemctl start atica-calidad-update.service
journalctl -u atica-calidad-update.service -n 20
```

## El script de actualización

El script `dist/update-ubuntu.sh` del repositorio es el que ejecuta el temporizador: compara la versión
instalada (fichero `.version`) con la última publicada en GitHub Releases y, si difieren, para los
servicios, descarga y extrae el paquete nuevo, y los vuelve a arrancar. Si ya está en la última
versión no hace nada y termina en `0`, así que es seguro invocarlo repetidamente.

Para una **actualización puntual**, sin automatizar nada, se puede ejecutar directamente desde
GitHub:

```bash
curl -fsSL https://github.com/reasol-edu/atica-calidad/releases/latest/download/update-ubuntu.sh | sudo bash
```

Admite `--force` para reinstalar aunque la versión publicada parezca igual a la instalada (por
ejemplo, tras una re-release que mueve la misma etiqueta a otro commit):

```bash
curl -fsSL https://github.com/reasol-edu/atica-calidad/releases/latest/download/update-ubuntu.sh | sudo bash -s -- --force
```

Si prefieres dejar el script guardado en la instalación (lo que hace también la activación
automática de arriba):

```bash
sudo curl -fsSL https://github.com/reasol-edu/atica-calidad/releases/latest/download/update-ubuntu.sh \
  -o /opt/atica-calidad/atica-calidad-update.sh
sudo chmod +x /opt/atica-calidad/atica-calidad-update.sh
sudo bash /opt/atica-calidad/atica-calidad-update.sh          # o: … --force
```

Esa copia guardada **se renueva sola**: en cada ejecución, antes de hacer nada, el script descarga
el script publicado con la última release (no el de la rama `main`), comprueba su suma contra el
`SHA256SUMS` de esa release y, si es distinto, se sustituye y se vuelve a lanzar con los mismos
argumentos. Así una copia antigua nunca se queda sin las correcciones posteriores (por ejemplo, el
borrado de los ficheros que una versión elimina del código, sin el cual el arranque falla). Si la
descarga falla, sigue con la copia actual. Al ejecutarlo con `curl … | sudo bash` no hay copia que
renovar. Si tu copia es anterior a esta función, vuelve a descargarla una vez con los comandos de
arriba; a partir de ahí se mantiene sola.

### Qué se comprueba, y qué no

Cada release publica, junto a los paquetes y a `update-ubuntu.sh`, un fichero `SHA256SUMS`. El
script de actualización y el instalador **no instalan nada sin comprobar su suma** contra ese
fichero, y abortan antes de parar los servicios si el paquete no coincide, no figura o no se puede
descargar `SHA256SUMS`. Eso detecta una descarga corrupta o alterada por el camino y que lo
descargado no es lo publicado en esa release.

No protege frente a quien pueda **publicar una release**, porque las sumas viajan con ella:
eso requeriría una firma independiente de GitHub. La seguridad del despliegue depende, entonces, de
quién tiene permiso de escritura en el repositorio. Las versiones publicadas antes de la 1.19 no
llevan `SHA256SUMS` y no pueden reinstalarse con `--force` desde el script nuevo.
