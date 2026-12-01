# ICLOCK API — Cliente Multimodelo de Integración y Sincronización Biométrica ZKTeco

Aplicación web, API y receptor **ADMS/PUSH** construida en **Laravel 13 (PHP 8.3+)** para la comunicación con relojes biométricos **ZKTeco** de distintas generaciones (**uFace 800**, **uFace 800 Plus**, **SpeedFace**, **MB160/360**, **K40**, **LX14**, **X628**, etc.), almacenamiento local de marcaciones (`biometrico_local`), sincronización sin duplicados hacia el servidor central y herramientas de administración del dispositivo.

---

## Características Principales

1. **Arquitectura Multi-Driver con Autodetección (`BIOMETRIC_DRIVER=auto`):**
   - **Driver Universal PHP (`universal_tcp` / `universal_udp`):** Soporta TCP y UDP en una sola implementación limpia PHP 8.3+, autenticación **Comm Key (`CMD_AUTH 1102`)**, transferencia de buffers grandes (`1503/1504/1502`) y **autodetección de tamaño de registro** (`40`, `16` u `8` bytes en marcaciones; `72` o `28` bytes en usuarios).
   - **Drivers de compatibilidad (`rats_udp`, `zklibrary_tcp`, `zklibrary_udp`):** Mantiene soporte directo para equipos legados sin romper instalaciones existentes.
   - **Fail-Fast (2s) + Ampliación Automática (15s):** Detecta desconexión en 2 segundos y amplía el timeout tras el handshake para descargas masivas.
2. **Receptor Nativo ADMS / iClock HTTP PUSH (`/iclock/cdata`):**
   - Compatible con **uFace 800**, **uFace 800 Plus**, **SpeedFace**, **MB460/560** y cualquier ZKTeco con opción *Cloud Server Settings (ADMS)*.
   - Recibe marcaciones en tiempo real enviadas directamente por el reloj, las guarda con deduplicación, genera respaldo `.dat` y las sincroniza hacia la nube.
3. **Soporte Multi-Dispositivo por Sede:**
   - Permite configurar uno o múltiples relojes (incluso de distintos modelos) en `config/zkteco.php` (`devices`) y consultarlos vía `?device=<clave>` o sincronizarlos todos con `php artisan attendance:export`.
4. **Descarga, Respaldo y Sincronización sin Duplicados:**
   - Registra `sincronizado_at` en `marcaciones` para enviar solo pendientes en lotes de 1,000 hacia `${ASISTENCIA_API_URL}/api/guardar-marcaciones-lote`.
   - Antes de limpiar la memoria del reloj (`deleteAttendances`), ejecuta un **rescate de último segundo** guardando en BD local, generando `{SERIAL}_attlog_rescate_{fecha}.dat` y enviando a la nube.
5. **Modificación Segura de Usuarios (`userid` y `Nombre`):**
   - Sobrescribe in-place sobre el mismo `UID` interno (`CMD_SET_USER 8`) conservando intactas las huellas dactilares y plantillas faciales, protegido con `BIOMETRIC_ADMIN_KEY`.
6. **Exportación Nativa a `{SERIAL}_attlog.dat`:**
   - Exporta en el formato exacto de USB de ZKTeco desde el reloj en vivo o desde MySQL local.

---

## Requisitos del Sistema

- **PHP:** `>= 8.3` con `ext-sockets` y `ext-mbstring` habilitadas.
- **Base de Datos:** MySQL / MariaDB (`biometrico_local`).
- **Conectividad:** Red local (LAN/VPN) al puerto `4370` (TCP/UDP) para modo Pull, o acceso HTTP del reloj hacia esta PC para modo ADMS PUSH.

---

## Instalación y Migración

```powershell
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan optimize:clear
php artisan biometric:test
```

---

## Configuración (`.env`)

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=biometrico_local
DB_USERNAME=root
DB_PASSWORD=tu_password

# Driver biométrico: auto | universal_tcp | universal_udp | rats_udp | zklibrary_tcp | zklibrary_udp
BIOMETRIC_DRIVER=auto
BIOMETRIC_IP=192.168.2.253
BIOMETRIC_PORT=4370
BIOMETRIC_PROTOCOL=TCP
BIOMETRIC_COMM_KEY=0
BIOMETRIC_TIMEOUT=2
BIOMETRIC_DATA_TIMEOUT=15
BIOMETRIC_ATT_PACKET_MODE=auto
BIOMETRIC_USER_PACKET_MODE=auto
BIOMETRIC_ENCODING=ISO-8859-1

# Clave global para autorizar modificación de usuarios
BIOMETRIC_ADMIN_KEY=admin2026

# Receptor ADMS / iClock PUSH (/iclock/cdata)
BIOMETRIC_ADMS_ENABLED=true
BIOMETRIC_ADMS_SYNC_IMMEDIATELY=true
BIOMETRIC_ADMS_ALLOWED_SERIALS=

# Servidor Central receptor de marcaciones
ASISTENCIA_API_URL=https://asistencia.macrocompany.net.pe
```

### Guías Rápidas por Modelo ZKTeco
- **uFace 800:** `BIOMETRIC_DRIVER=auto` (o `rats_udp` / `universal_udp`, `BIOMETRIC_PROTOCOL=UDP`).
- **uFace 800 Plus / SpeedFace / MB460:** `BIOMETRIC_DRIVER=universal_tcp`, `BIOMETRIC_PROTOCOL=TCP` (y opcionalmente activar **ADMS** en el reloj apuntando a esta PC).
- **Modelos antiguos (K14, X628, K40 antiguo):** `BIOMETRIC_DRIVER=auto`, `BIOMETRIC_ATT_PACKET_MODE=auto`, `BIOMETRIC_USER_PACKET_MODE=auto`.

---

## Comandos Artisan y Tareas Programadas

| Comando | Descripción |
| :--- | :--- |
| `php artisan biometric:test` | Diagnostica conectividad, detecta el driver óptimo, muestra serie/firmware/contadores y sugiere el `.env` ideal. |
| `php artisan attendance:export` | Exporta marcaciones de los últimos 6 días de todos los dispositivos configurados (acepta `--device=` y `--days=`, incluye bloqueo anti-colisiones `Cache::lock`). |
| `php artisan schedule:run` | Ejecuta `attendance:export` a las `09:00` (sincronización matutina) y `18:30` (vespertina + limpieza preventiva lunes y viernes fuera de hora punta). |

---

## Automatización en Sedes Windows (Programador de Tareas)

El repositorio incluye scripts portátiles en `scripts/` para desplegar en cualquier establecimiento **sin usar `lanzador.vbs` ni rutas fijas de usuario**:

- **`scripts/install-task.ps1`**: Instala la tarea `ICLOCK_SubirMarcaciones` ejecutándose como `SYSTEM` (oculta sin ventana negra, activa incluso tras un corte de luz sin iniciar sesión en Windows, con retraso de 30s solo en el arranque y protección `MultipleInstances = IgnoreNew`). Detecta automáticamente la ruta del proyecto y `php.exe` (Herd, Laragon, XAMPP o PHP nativo).
- **`scripts/run-export.bat`**: Alternativa portátil si se requiere ejecución manual con log en `storage/logs/task-scheduler.log`.

### Instalación en una sede nueva (PowerShell como Administrador)

```powershell
cd C:\ruta\a\iclock-api

# Instalar con sincronización cada 60 minutos (recomendado si el reloj usa ADMS o tráfico normal)
powershell -ExecutionPolicy Bypass -File .\scripts\install-task.ps1

# O instalar cada 30 minutos (recomendado para sedes sin ADMS)
powershell -ExecutionPolicy Bypass -File .\scripts\install-task.ps1 -IntervalMinutes 30

# Probar la tarea inmediatamente
Start-ScheduledTask -TaskName "ICLOCK_SubirMarcaciones"
```

### Checklist rápido de instalación en nueva sede

1. Copiar/clonar el proyecto y configurar `.env` (`BIOMETRIC_IP`, `BIOMETRIC_DRIVER=auto`, `BIOMETRIC_PROTOCOL=TCP`, `ASISTENCIA_API_URL`).
2. Ejecutar `php artisan migrate`, `php artisan optimize:clear` y `php artisan biometric:test`.
3. Ejecutar `powershell -ExecutionPolicy Bypass -File .\scripts\install-task.ps1` como Administrador.
4. *(Opcional, en uFace 800 Plus / SpeedFace / modelos con ADMS)* Configurar en el reloj *Menú → Red/Comm → Servidor en la Nube (ADMS)* apuntando a la IP y puerto HTTP de esta PC para recibir marcaciones en tiempo real en `/iclock/cdata`.

---

## Rutas y Endpoints Principales

### Vistas, Operaciones y Receptor ADMS (`routes/web.php`)
| Método | Ruta | Descripción |
| :--- | :--- | :--- |
| `GET` | `/` | Formulario principal para guardar y sincronizar marcaciones. |
| `POST` | `/guardar-marcaciones` | Descarga marcaciones en el rango `desde` - `hasta`, guarda en BD local y envía pendientes a la nube. |
| `POST` | `/sincronizar-marcaciones` | Reenvía en lotes de 1,000 las marcaciones de la BD local hacia `ASISTENCIA_API_URL`. |
| `POST` | `/eliminar-datos-biometrico` | Rescata marcaciones de último segundo y limpia la memoria del reloj físico. |
| `GET/POST` | `/iclock/cdata` | Handshake y recepción en tiempo real de marcaciones (`table=ATTLOG`) vía protocolo ZKTeco ADMS PUSH. |
| `GET` | `/iclock/getrequest` | Heartbeat periódico ADMS del reloj biométrico. |
| `POST` | `/iclock/devicecmd` | Confirmación de comandos ADMS ejecutados por el reloj. |

### Panel y Endpoints del Biométrico (`routes/api.php` — prefijo `/api/biometrico`)
> Todos los endpoints aceptan `?device=<clave>` (opcional para sedes multi-dispositivo) y responden HTML o JSON (`Accept: application/json` o `?json=1`).

| Método | Ruta | Nombre de Ruta | Descripción |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/biometrico/version` | `version` | Información técnica del dispositivo (firmware, serie, driver activo, protocolo, MAC, hora). |
| `GET` | `/api/biometrico/users` | `biometrico.users` | Listado de usuarios registrados en el biométrico con buscador y acceso a edición. |
| `GET` | `/api/biometrico/marcaciones` | `biometrico.marcaciones` | Listado de marcaciones almacenadas en la memoria del reloj. |
| `GET` | `/api/biometrico/api-all` | `biometrico.api-all` | Consulta de marcaciones disponibles en el servidor central remoto. |
| `GET` | `/api/biometrico/herramientas` | `biometrico.herramientas` | Módulo para modificar `userid`/nombre y exportar `_attlog.dat`. |
| `POST` | `/api/biometrico/usuarios/actualizar` | `biometrico.usuarios.actualizar` | Actualiza `userid`, `nombre` y `rol` in-place (requiere `clave_acceso`). |
| `GET` | `/api/biometrico/exportar-attlog` | `biometrico.exportar-attlog` | Descarga `{SERIAL}_attlog.dat` desde el biométrico (`origen=biometrico`) o BD local (`origen=local`). |

---

## Formato del Archivo `{SERIAL}_attlog.dat`

```text
 43584972	2026-05-29 12:30:56	1	255	1	0
```

1. **Columna 1:** `userid` (DNI) alineado a la derecha a 9 caracteres con espacios (`str_pad($id, 9, ' ', STR_PAD_LEFT)`).
2. **Columna 2:** Fecha y hora `YYYY-MM-DD HH:MM:SS`.
3. **Columna 3:** ID de dispositivo (`1`).
4. **Columna 4:** Estado de marcación (`255`).
5. **Columna 5:** Método de verificación (`1` = Huella, `3` = Contraseña, `15` = Rostro).
6. **Columna 6:** WorkCode (`0`).
