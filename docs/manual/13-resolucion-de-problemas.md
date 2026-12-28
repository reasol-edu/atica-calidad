# Anexo: Resolución de problemas

## No puedo iniciar sesión

- Comprueba que el usuario y la contraseña son correctos. Tras varios intentos fallidos, la
  aplicación bloquea temporalmente los siguientes intentos (protección contra fuerza bruta):
  espera unos minutos y vuelve a intentarlo.
- Si tu cuenta usa autenticación externa (iSéneca) y no puedes acceder, comprueba con la
  administración de la plataforma que `APP_EXTERNAL_ENABLED` está activo y que el servicio externo
  responde.
- Si la cuenta está desactivada, solo la administración del centro o de la plataforma puede
  reactivarla.

## Se ha cerrado mi sesión

Por seguridad, la sesión se cierra sola tras un rato sin usar la aplicación (dos horas por
defecto; la administración de la plataforma puede cambiarlo o desactivarlo en
[Ajustes → Seguridad](10-administrar-la-plataforma.md#seguridad)). La pantalla de inicio de sesión
lo indica; basta con volver a entrar.

## No me deja poner una contraseña

Una contraseña nueva debe tener al menos 12 caracteres y no puede contener tu nombre de usuario (una
frase de varias palabras suele cumplirlo todo). Si la administración de la plataforma lo ha activado
(`APP_PASSWORD_BREACH_CHECK=true`; está desactivado por defecto), tampoco puede ser una de las que
aparecen en filtraciones de datos conocidas: se consulta el servicio externo «Have I Been Pwned» sin
enviarle la contraseña —solo el principio de su huella—, y la comprobación se omite si el servidor
no tiene salida a Internet.

## He olvidado mi contraseña

Desde la pantalla de inicio de sesión, pulsa **¿Olvidaste tu contraseña?** e introduce tu nombre de
usuario. Si tu cuenta tiene un correo electrónico configurado y no usa autenticación externa,
recibirás un enlace válido durante una hora. Si no te llega, comprueba la carpeta de spam o
contacta con la administración del centro.

## No veo un centro educativo al que debería tener acceso

Solo la administración de la plataforma puede añadirte al equipo directivo de un centro
(**Administración → Centros educativos**) o la administración de ese centro puede añadirte a su
curso activo (**Centro educativo → Docentes del centro**).

## He eliminado un documento o una actividad por error

No se ha perdido: está en la [papelera](07-arbol-documental.md#papelera) durante los días que tenga
configurados el centro (30 por defecto). Pide a la dirección o a la persona responsable de calidad que lo
recuperen desde **Papelera**; vuelve tal como estaba, con todas sus versiones o completados. Una
revisión suelta eliminada, en cambio, no pasa por la papelera.

## Una entrega no se abre porque falta su modelo

Puede pasar en centros que eliminaron un modelo, o le subieron un fichero encima, antes de la versión 2.28.0 (ahora no se puede). Lo ya
escrito y lo entregado se conservan. Lo arregla quien gestiona la calidad:

- **«El modelo de este documento está en la papelera»:** en **Papelera**, pulsa **Recuperar** en el modelo. Mientras esté en uso, no se
  borra aunque pasen los días.
- **«El modelo de esta actividad no tiene ninguna revisión en vigor»:** en **Modelos de documento**, el modelo aparece como **Sustituido
  por un fichero**. Pulsa **Volver a la última revisión del modelo**; el fichero sigue en su historial.
- **La actividad ya no tiene modelo**, porque se borró del todo: crea o importa el modelo y elígelo en la actividad.

## No me llegan los correos de la aplicación

Comprueba primero en [Mi perfil](20-mi-perfil.md#correo) que tu correo está puesto y no espera
confirmación, y que en **Ajustes** no has desactivado los avisos. Mira también la carpeta de correo no
deseado. Mientras tanto, lo que tienes pendiente está en el **Inicio** y en la campana.

Si no le llega a nadie, es cosa de la configuración. Comprueba con la administración de la plataforma que el correo del servidor está
[configurado y activo](10-administrar-la-plataforma.md#correo-electronico-del-servidor), y que el
worker (Messenger) está en marcha — ver
[Correos en cola](10-administrar-la-plataforma.md#correos-en-cola-messenger).

## La aplicación no arranca tras una actualización

Comprueba que las migraciones de base de datos se han aplicado:

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

Si el problema persiste, consulta los registros del servidor (ver
[Administrar la plataforma](10-administrar-la-plataforma.md)) para identificar el error concreto.
