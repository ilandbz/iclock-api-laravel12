# CLAUDE.md — Guía de Desarrollo y Arquitectura del Proyecto (`iclock-api`)

Este archivo proporciona el contexto arquitectónico, convenciones y restricciones técnicas del repositorio `iclock-api` para Claude Code y otros asistentes de programación.

---

## Resumen del Sistema

`iclock-api` es una pasarela local multimodelo y receptor **ADMS/PUSH** para relojes biométricos **ZKTeco** en **Laravel 13 (PHP 8.3+)**:
1. **Pull multimodelo (`App\Services\Biometric\*`):** Conecta por TCP o UDP (puerto `4370`) con soporte de `CMD_AUTH (1102)` y autodetección de paquetes (`40/16/8` bytes en asistencia, `72/28` bytes en usuarios) para cubrir desde modelos legados hasta **uFace 800**, **uFace 800 Plus** y **SpeedFace**.
2. **Receptor ADMS / iClock HTTP PUSH (`AdmsPushController`):** Recibe marcaciones en tiempo real en `/iclock/cdata`, las deduplica en MySQL local, genera respaldo `.dat` y sincroniza a la nube.
3. **Sincronización sin duplicados (`AttendanceSyncService`):** Usa `sincronizado_at` (con fallback seguro si aún no se ha migrado) y consultas `DB::table('marcaciones')` sin hidratación Eloquent.
4. **Administración y rescate:** Edición in-place de `userid`/nombre conservando huellas, rescate de último segundo antes de `clearAttendance()`, exportación `{SERIAL}_attlog.dat` y diagnóstico CLI (`php artisan biometric:test`).

---

## Comandos Frecuentes

```powershell
php artisan biometric:test
php artisan attendance:export
php artisan optimize:clear
php artisan route:list
php artisan test
```

---

## Arquitectura y Reglas Críticas

### 1. Capa de Servicios Desacoplada (`App\Services\Biometric\*`)
- **`BiometricDriverInterface`:** Contrato común con DTOs tipados (`DeviceInfo`, `BiometricUser`, `BiometricAttendance`). Nunca devolver arrays posicionales crudos fuera de los drivers.
- **`ZKTecoProtocol`:** Helpers binarios puros (checksum, TCP/UDP framing, `makeCommKey`, `encodeTime`/`decodeTime`, decodificadores 40/16/8 y 72/28, `buildSetUserPayload`).
- **`ZKTecoUniversalDriver`:** Driver principal TCP/UDP con fail-fast (2s -> 15s), `CMD_AUTH`, `CMD_PREPARE_BUFFER (1503)` / `CMD_READ_BUFFER (1504)` / `CMD_FREE_DATA (1502)` y cierre seguro de sockets.
- **`RatsUdpDriver` y `ZKLibraryLegacyDriver`:** Adaptadores normalizados para compatibilidad heredada.
- **`BiometricManager`:** Gestiona `BIOMETRIC_DRIVER=auto` (con caché de 15 min por IP:puerto) y múltiples dispositivos en `config('zkteco.devices')`.
- **`Marcacion` / `MarcacionTrait`:** No crea sockets en `__construct()`; el trait solo delega de forma diferida a `AttendanceSyncService`.

### 2. Seguridad en Edición de Usuarios y Limpieza
- **Edición in-place (`CMD_SET_USER = 8`):** Siempre sobrescribir el mismo `uid` mediante `ZKTecoProtocol::buildSetUserPayload()` (evita el bug PHP 8+ de `Rats\Helper\User::set()` con `cardno=0`). Requiere `clave_acceso` validada con `hash_equals`.
- **Rescate previo a `clearAttendance()`:** `AttendanceSyncService::deleteAttendances()` lee de nuevo la memoria en la misma sesión, persiste faltantes, escribe `{SERIAL}_attlog_rescate_*.dat` y sincroniza antes de finalizar.

### 3. Protocolo ADMS / PUSH (`/iclock/*`)
- Rutas exentas de CSRF en `app/Http/Middleware/VerifyCsrfToken.php` (`'iclock/*'`).
- `GET /iclock/cdata` entrega opciones con `Realtime=1` y `TimeZone` calculado desde `America/Lima`.
- `POST /iclock/cdata?SN=...&table=ATTLOG` parsea líneas tabuladas y responde `OK: <total>`.
- Configurable con `BIOMETRIC_ADMS_ENABLED`, `BIOMETRIC_ADMS_SYNC_IMMEDIATELY` y `BIOMETRIC_ADMS_ALLOWED_SERIALS`.

### 4. Automatización Windows Multi-Sede (`scripts/`)
- **`scripts/install-task.ps1`**: Registra la tarea `ICLOCK_SubirMarcaciones` como `NT AUTHORITY\SYSTEM` detectando `PHP_BINARY` automáticamente (sin `lanzador.vbs` ni rutas hardcodeadas).
- **`scripts/run-export.bat`**: Alternativa portátil con salida a `storage/logs/task-scheduler.log`.

### 5. Skill de Proyecto
- Consultar `.agents/skills/zkteco-integration/SKILL.md` y `.agents/skills/zkteco-integration/references/protocol-matrix.md` antes de agregar modelos o modificar el protocolo binario.
