# Inventario Institucional

Aplicación Laravel 13 para inventario institucional. El repositorio contiene implementación de activos, productos, movimientos, inventario físico y otros módulos; los documentos y prompts históricos describen la planificación original.

## Requisitos locales

- Docker Desktop con backend Linux/WSL 2 iniciado.
- Puerto `8080` disponible, o un valor alternativo en `APP_PORT` dentro de `.env`.

No se requiere PHP, Composer ni Node instalados en Windows: se ejecutan dentro de contenedores. Los recursos web se compilan automáticamente al levantar el proyecto; `public/build` no se sube a Git.

## Inicio local

Desde PowerShell, en un clon limpio:

1. Preparar `.env` y generar una clave solo si está vacía. La clave temporal solo permite interpolar Compose. El bloque conserva una clave existente y restaura la variable de entorno previa incluso si falla la construcción o la generación.

   ```powershell
   if (-not (Test-Path .env)) { Copy-Item .env.example .env }
   $contenidoLocal = Get-Content -Raw .env
   if ($contenidoLocal -match '(?m)^APP_KEY=[ \t]*\r?$') {
       $claveAnterior = [Environment]::GetEnvironmentVariable('APP_KEY', 'Process')
       try {
           $env:APP_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
           docker compose build app
           if ($LASTEXITCODE -ne 0) { throw 'Falló la construcción de app' }
           $claveLocal = docker compose run --rm --no-deps app php artisan key:generate --show
           if ($LASTEXITCODE -ne 0 -or $claveLocal -notmatch '^base64:[A-Za-z0-9+/]{43}=$') { throw 'Falló la generación de APP_KEY' }
           $nuevoContenido = $contenidoLocal -replace '(?m)^APP_KEY=[ \t]*\r?$', "APP_KEY=$claveLocal"
           [IO.File]::WriteAllText((Join-Path (Get-Location) '.env'), $nuevoContenido, [Text.UTF8Encoding]::new($false))
       } finally {
           if ($null -eq $claveAnterior) { Remove-Item Env:APP_KEY -ErrorAction SilentlyContinue }
           else { $env:APP_KEY = $claveAnterior }
       }
   }
   ```

2. Reemplazar las contraseñas de desarrollo si corresponde. Validar la configuración, construir e iniciar:

   ```powershell
   docker compose config --quiet
   docker compose up --build -d
   ```

3. Comprobar el estado y la aplicación:

   ```powershell
   docker compose ps
   Invoke-WebRequest http://localhost:8080/up
   ```

La aplicación queda expuesta solo mediante el proxy en `http://localhost:8080`. MySQL pertenece a la red interna de Docker y no publica puertos al host.

## Primera cuenta en un servidor nuevo

Al iniciar una base de datos vacía, el proyecto prepara automáticamente los roles, las bodegas y los catálogos necesarios. Luego abre la dirección del sistema y, en la pantalla de acceso, selecciona **Configurar primera cuenta**. Completa los datos solicitados y se creará el primer **superadministrador** desde el navegador.

La opción desaparece en forma automática apenas se guarda la primera cuenta. Desde ese momento, los demás usuarios se crean en **Usuarios** con una cuenta superadministradora; no se necesita usar consola ni ChatGPT.

Antes de publicar el servidor, define en su archivo `.env` un `ADMIN_RECOVERY_CODE` largo, único y guardado en un lugar seguro. Si alguna vez quedaran usuarios pero ningún superadministrador, el acceso mostrará **Recuperar administración**; al ingresar ese código se podrá crear un nuevo superadministrador desde el navegador. El código nunca se muestra en la aplicación.

## Operación habitual

```powershell
# Registros de servicios
docker compose logs -f proxy app queue scheduler

# Pruebas aisladas (SQLite en memoria; nunca usa la base local)
docker compose --profile tools run --build --rm --no-deps test

# Formato
docker compose run --rm app ./vendor/bin/pint --test

# Reconstruir imagen y recursos frontend
docker compose build app proxy

# Detener servicios sin borrar datos
docker compose down
```

La prueba reconstruye la imagen `test` con el código y los recursos Vite actuales y usa un `.env.example` efímero dentro del contenedor desechable. No es necesario generar `public/build` en el host. Pint se ejecuta por separado y su resultado no sustituye el de PHPUnit.

Para reiniciar desde cero en desarrollo se deben detener los servicios y eliminar explícitamente los volúmenes del proyecto. No ejecutar esa operación sobre datos que se deban conservar.

## Servicios

| Servicio | Función |
|---|---|
| `proxy` | Nginx; único puerto expuesto al host. |
| `app` | PHP-FPM con Laravel y PHP 8.4. |
| `database` | MySQL 8.4 con volumen persistente. |
| `migrate` | Ejecuta las migraciones técnicas una vez por inicio. |
| `queue` | Procesa colas con driver de base de datos. |
| `scheduler` | Ejecuta el planificador Laravel. |
| `backup` | Genera un dump verificado diario en un volumen persistente de Docker y se marca como no saludable si no existe una copia íntegra reciente. |

Los valores de `.env.example` son exclusivos para desarrollo. Producción requiere secretos propios, HTTPS configurado en el proxy, correo institucional y un destino externo cifrado y verificado para respaldos.

## Acceso inicial a un pañol

Los pañoles y sus membresías son espacios explícitos; el rol superadministrador no omite sus permisos. Después de iniciar los servicios y tener un usuario creado, el administrador de infraestructura puede crear el pañol y asignar capacidades desde el contenedor de aplicación:

```powershell
docker compose exec app php artisan panol:create informatica "Pañol de Informática"
docker compose exec app php artisan panol:membership informatica tecnico-sintetico encargado
```

El último argumento de `panol:membership` puede ser `consulta`, `catalogo`, `importacion`, `confirmacion` o `encargado`. Los comandos no crean usuarios ni amplían el acceso institucional fuera del pañol asignado. El menú Pañol aparece para usuarios activos con capacidad de consulta.

## Publicación segura en servidor

1. Copia `.env.production.example` como `.env` en el servidor. Nunca copies el `.env` local ni subas ese archivo a Git.
2. Genera `APP_KEY` en un entorno seguro con `php artisan key:generate --show`, o con la secuencia local anterior, y configúrala en el servidor. Reemplaza todas las claves `CAMBIAR...` por secretos únicos y guarda `ADMIN_RECOVERY_CODE` fuera del servidor.
3. Publica el sitio detrás de un proxy HTTPS (por ejemplo, Nginx, Caddy o el servicio del proveedor). El proxy debe redirigir HTTP a HTTPS y entregar el tráfico a este proyecto por la red privada; no expongas el puerto `8080` directamente a Internet.
4. Configura el SMTP institucional y realiza una prueba de recuperación de contraseña antes de abrir el sistema a usuarios.
5. En cada actualización, ejecuta `docker compose up --build -d`, luego `docker compose exec app php artisan optimize:clear` y revisa `https://tu-dominio/up`. El contenedor reconoce los cambios de código sin conservar rutas o vistas antiguas.

Los respaldos diarios se crean de forma temporal y se publican solo después de verificarse. Se conservan en un volumen persistente de Docker, fuera del repositorio. Para producción, cifra la copia y envíala a un segundo destino con acceso restringido; conserva y prueba periódicamente una restauración.

### Revisión periódica de respaldos

En Portainer, revisa que el contenedor `backup` figure como **healthy**. Eso confirma que existe una copia válida, comprobada con integridad y con una antigüedad máxima de 26 horas. Si aparece como `unhealthy`, el inventario sigue funcionando, pero se debe revisar el registro del contenedor y generar una nueva copia antes de continuar con cambios relevantes.

El superadministrador también puede usar **Estado del sistema → Generar respaldo ahora**. La solicitud se entrega al servicio de respaldo y se ejecuta en menos de un minuto, sin detener la aplicación ni la base de datos.

### Operación para el equipo institucional

- **Importaciones:** carga el archivo, espera el resultado de la validación y confirma solo después de revisar las filas con error. La pantalla evita envíos dobles y advierte antes de cerrar o recargar durante una operación extensa. Cada importación registra un resultado y notifica al equipo autorizado cuando termina.
- **Bitácora:** conserva usuario, fecha, acción, motivo y valores anteriores/posteriores. Desde la pantalla se pueden desplegar los cambios concretos de cada registro. Las contraseñas y secretos no se guardan en la bitácora.
- **Estado del sistema:** solo el superadministrador ve el menú **Estado del sistema**. Reúne la salud de la base de datos, los respaldos, la cola y las importaciones. El planificador revisa estos puntos cada 15 minutos y crea una sola alerta interna por incidente, sin inundar las notificaciones.
- **Alertas:** consulta la campana del sistema. Se notifican situaciones relevantes, como importaciones finalizadas, solicitudes pendientes y problemas de supervisión; los escaneos normales no generan ruido.
- **Actualizaciones:** en Portainer usa **Pull and redeploy** desde `main`. Revisa que los contenedores `app`, `proxy`, `database` y `backup` terminen en estado saludable antes de entregar el sistema a usuarios.

### Despliegue desde Portainer

El archivo `docker-compose.yml` está preparado para recibir secretos desde **Environment variables** de la Stack en Portainer; no requiere ni busca un archivo `.env` en el servidor ni monta carpetas del host sobre la aplicación. Antes de pulsar **Deploy the stack**, agrega las variables indicadas en `.env.production.example`. Las obligatorias son `APP_KEY`, `ADMIN_RECOVERY_CODE`, `APP_URL`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS`.

La aplicación y los contenedores usan `APP_TIMEZONE=America/Santiago` y `TZ=America/Santiago` para mantener consistentes las horas visibles, las tareas programadas y los registros. En Portainer conserva ambos valores, especialmente si el servidor físico usa UTC.

Mantén `DB_QUEUE_RETRY_AFTER=960` o un valor superior al `--timeout=900` del worker. Así una importación extensa no vuelve a la cola mientras su ejecución anterior todavía está activa. El healthcheck público consulta `/ready`, que solo responde correctamente cuando Laravel y la base de datos están disponibles.

Usa valores nuevos y privados para los secretos. Para `APP_KEY`, genera una clave de Laravel en un entorno seguro con `php artisan key:generate --show` y copia solo su resultado a Portainer. No subas `.env` ni contraseñas a GitHub.

Los errores del servidor se envían a los registros del contenedor `app` (`LOG_CHANNEL=stderr`), por lo que se pueden revisar desde **Containers → app → Logs** en Portainer sin abrir una consola.

## Restauración verificada (entorno vacío)

La restauración se realiza únicamente con servicios detenidos y sobre una base de datos de destino creada para ese fin. No ejecute este procedimiento sobre la base productiva sin una ventana de mantenimiento y una copia adicional verificada.

```powershell
# Listar y verificar el respaldo dentro del volumen Docker.
docker compose exec backup ls -1 /backups
docker compose exec backup gzip -t /backups/mysql-AAAAMMDDTHHMMSSZ.sql.gz

# Restaurar hacia la base configurada en .env.
docker compose exec -T backup sh -c 'gzip -dc /backups/mysql-AAAAMMDDTHHMMSSZ.sql.gz' |
  docker compose exec -T database sh -lc 'mysql -u root -p"$MYSQL_ROOT_PASSWORD"'
```

Después se debe iniciar la aplicación, ejecutar `php artisan migrate --force`, comprobar `/ready` y registrar el resultado de la prueba de restauración. Para producción, configure además un segundo destino externo cifrado; la copia local no es suficiente.
