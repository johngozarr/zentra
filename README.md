# Zentra

Aplicación web en PHP nativo para agendar reuniones y crear enlaces de Google Meet. Los miembros ingresan con Zoho. Una cuenta de administración autorizada ingresa con Google y gestiona los accesos y la integración central con Calendar y Meet.

## Requisitos

- PHP 8.5 con PDO MySQL, cURL, Sodium, mbstring y OpenSSL.
- MariaDB 11.4 para reproducir el entorno de pruebas.
- Node.js 22 para verificar JavaScript, y `zip`, `unzip`, `lftp` y `curl` para el empaquetado o despliegue correspondiente.

## Configuración local

1. Crea una base de datos dedicada e importa `schema.sql` una sola vez. Inserta en `users` la cuenta de administración con rol `admin`. En instalaciones existentes aplica solo las migraciones pendientes de `migrations/`, en orden y con copia de seguridad.
2. Copia `config.example.php` a `config.php`. Rellena la conexión a MariaDB, los campos OAuth, `admin_email` y `calendar_email`. `admin_email` debe coincidir con la cuenta autorizada en la base de datos. Las configuraciones anteriores que omiten ese campo usan `calendar_email`; si ambas cuentas son distintas, declara `admin_email` explícitamente.
3. Genera la clave de cifrado con `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` en una instalación nueva. Conserva la clave de una instalación con credenciales cifradas. Mantén `config.php` fuera de Git y asigna permisos `600`.
4. Para desarrollo, fija `base_url` en `http://localhost:8090` y ejecuta:

   ```sh
   php -S localhost:8090 -t public public/index.php
   ```

## OAuth

Configura un cliente web de Google con acceso a Calendar y Meet y un cliente de servidor en Zoho. Registra estas URI de redirección con el origen exacto de tu instalación (aquí se muestra `https://app.example.com`). Si usas OAuth local, registra también las rutas con tu origen local cuando el proveedor lo permita.

| Cliente | URI |
| --- | --- |
| Google, inicio de sesión | `https://app.example.com/api/v1/auth/sso/google/callback` |
| Google, integración | `https://app.example.com/api/v1/integrations/google/callback` |
| Zoho, inicio de sesión | `https://app.example.com/api/v1/auth/sso/zoho/callback` |

Desde Administración, autoriza Calendar/Meet con la cuenta central y habilita las cuentas Zoho que usarán Zentra.

## Pruebas y paquete

`php tests/verify.php` ejecuta las verificaciones básicas. Para la suite completa, configura `ZENTRA_TEST_DSN`, `ZENTRA_TEST_DB_USER` y `ZENTRA_TEST_DB_PASSWORD` con una MariaDB **vacía y desechable**. La suite de integración usa proveedores simulados. Con esas mismas variables, `sh scripts/package.sh /tmp/zentra.zip` valida y empaqueta la aplicación.

## Hostinger y GitHub Actions

1. Configura PHP 8.5, activa SSL y fuerza HTTPS para el subdominio. Sirve solo `public/` como DocumentRoot, incluido `.htaccess`. Conserva `app/` y `config.php` juntos, fuera de ese DocumentRoot y de cualquier otro sitio público. Una topología admitida es `/domains/tu-dominio.example/public_html/zentra` para los archivos públicos y `/domains/tu-dominio.example/apps/zentra` para el núcleo privado.
2. En GitHub configura `FTP_HOST`, `FTP_USER` y `FTP_PASS` como Secrets. En Variables, establece `REMOTE_PRIVATE_DIR`, `REMOTE_PUBLIC_DIR` y `VERIFY_URL` con las rutas desde la raíz FTP y el origen HTTPS. Configura `FTP_VERIFY_CERT=yes` si el servidor ofrece un nombre y certificado válidos. El valor predeterminado `no` permite FTPS por IP, pero no autentica al servidor.
3. En Actions ejecuta **Zentra · Hostinger FTPS** desde `main`, primero con `dry_run` activado. Desactívalo para publicar. El job depende de la verificación con PHP 8.5, Node 22 y MariaDB 11.4. FTPS usa TLS explícito y modo pasivo por el puerto 21. No borra archivos remotos ni sincroniza `config.php`.
4. Comprueba que la portada responde por HTTPS, que `/config.php` y `/.htaccess` están bloqueados y que `zentra_session` tiene `Secure`, `HttpOnly` y `SameSite=Lax`. Prueba ambos accesos OAuth y la integración con Google. Aplica las migraciones pendientes mediante el administrador de base de datos del hosting, tras probarlas y hacer un respaldo. El flujo FTPS no aplica SQL.

Para una simulación local, proporciona las variables de entorno por un medio privado y ejecuta `bash scripts/deploy-ftp.sh --dry-run`. Usa `SKIP_CHECKS=1` solo si ya verificaste esa misma versión.

FTPS protege el canal de datos por defecto (`FTP_SSL_PROTECT_DATA=yes`). Si el proveedor rechaza TLS en ese canal, la variable opcional `no` deja el contenido de las transferencias sin cifrar y conserva TLS para la autenticación. Ante un fallo, el script muestra el diagnóstico de lftp con las credenciales y el host ocultos.

En Administración, **CSV** descarga las sesiones de la semana seleccionada, las cuentas registradas y todo el historial de auditoría disponible. Si Calendar falla, el archivo indica que las sesiones están incompletas. **Google** se muestra en verde cuando Calendar responde y en rojo cuando la conexión requiere revisión. Al pulsarlo, la autorización se abre en otra pestaña.

Los botones Google y CSV de Administración comparten una altura compacta. Google identifica el estado con un punto de color y CSV usa un icono de descarga.

En la agenda de miembros, los filtros Todas, Hoy y Próximas tienen bordes individuales del mismo color que las acciones de reunión y el filtro seleccionado se destaca en terracota.

El botón Buscar de la agenda usa el mismo borde beige que los filtros.

El contador junto a Tus reuniones muestra solo el número de la página. Las acciones para abrir Meet en Tus reuniones y Tus enlaces usan el icono de enlace externo y abren otra pestaña.

La agenda unifica la tipografía de los títulos con Tus enlaces y la de Buscar con los filtros. Abrir Meet se presenta como un icono con etiqueta para lectores de pantalla.

La búsqueda en Tus reuniones se actualiza al escribir y vuelve al listado del filtro activo al vaciar el campo. Conserva la búsqueda en servidor y admite Enter sin JavaScript. Crear enlace comparte la tipografía de los controles de Agenda.

El buscador de Tus reuniones indica el foco con su borde interno, sin aro exterior.

Al programar una reunión nueva, el correo del miembro conectado aparece en Invitados y se puede quitar antes de guardar.

El formulario de reuniones comparte la tipografía de Agenda en Invitados, Más opciones y sus botones.

El acceso Integración en el aviso de sesiones usa el mismo formulario protegido que Google y abre la autorización en otra pestaña.

Administración comprueba Google por separado del listado semanal. El verde indica que existe una credencial utilizable con los permisos validados al autorizar y que el calendario anuncia compatibilidad con Meet. La comprobación no crea eventos ni salas. Si falla la autorización, el callback vuelve a Administración con una explicación.
