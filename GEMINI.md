# GEMINI.md — Guía de Contexto y Arquitectura para Google Gemini / Antigravity

Este documento define la arquitectura, reglas de negocio y detalles de bajo nivel del proyecto **ICLOCK API** para asistir en futuras tareas de desarrollo y mantenimiento.

---

## 1. Propósito del Proyecto

`iclock-api` es una aplicación cliente y receptor **ADMS/PUSH** en **Laravel 13 (PHP 8.3+)** que corre en sedes con relojes biométricos **ZKTeco** de múltiples modelos (**uFace 800**, **uFace 800 Plus**, **SpeedFace**, **MB160/360**, **K40**, **X628**, etc.). Sus responsabilidades son:
1. Extraer marcaciones por red local (`TCP`/`UDP` puerto `4370`) o recibirlas en tiempo real vía **ADMS HTTP PUSH** (`/iclock/cdata`).
2. Guardarlas en MySQL local (`biometrico_local`, tabla `marcaciones`) con respaldo `.dat` en `storage/app/marcaciones` (disco `marcaciones`).
3. Sincronizar registros pendientes (`sincronizado_at IS NULL`) hacia `${ASISTENCIA_API_URL}/api/guardar-marcaciones-lote` en lotes de 1,000.
4. Proveer panel web para consultar estado/driver del reloj, listar usuarios/marcaciones, editar `userid`/nombre in-place sin perder huellas y exportar `{SERIAL}_attlog.dat`.

---

## 2. Mapa de Archivos Clave

- **`config/zkteco.php`**: Configuración multi-driver (`auto`, `universal_tcp`, `universal_udp`, `rats_udp`, `zklibrary_tcp`, `zklibrary_udp`), `comm_key`, autodetección de paquetes, ADMS y soporte multi-dispositivo (`devices`).
- **`app/Services/Biometric/Contracts/BiometricDriverInterface.php`**: Contrato común para todos los drivers.
- **`app/Services/Biometric/Protocol/ZKTecoProtocol.php`**: Utilidades binarias puras (checksum, headers UDP/TCP, `makeCommKey` para `CMD_AUTH 1102`, decodificación 40/16/8 bytes y 72/28 bytes, payload `CMD_SET_USER`).
- **`app/Services/Biometric/Drivers/ZKTecoUniversalDriver.php`**: Driver universal PHP 8.3+ (TCP y UDP, Comm Key, `1503/1504/1502`, autodetección de tamaños).
- **`app/Services/Biometric/Drivers/RatsUdpDriver.php`**: Adaptador sobre `Rats\Zkteco\Lib\ZKTeco` (fallback UDP probado en uFace 800).
- **`app/Services/Biometric/Drivers/ZKLibraryLegacyDriver.php`**: Adaptador normalizado sobre `App\ZKService\ZKLibrary` (corrige inversión histórica de índices `[2]`/`[4]`).
- **`app/Services/Biometric/BiometricManager.php`**: Resuelve dispositivos, ejecuta modo `auto` con caché de 15 minutos del driver ganador y soporta múltiples relojes.
- **`app/Services/Biometric/AttendanceSyncService.php`**: Núcleo de negocio (descarga, `.dat`, rescate previo a limpieza, sincronización sin duplicados usando `sincronizado_at`, edición in-place y guardado ADMS).
- **`app/Http/Controllers/Api/ZKLibraryController.php`**: Controlador web y API `/api/biometrico/*` (inyecta `AttendanceSyncService`).
- **`app/Http/Controllers/Api/AdmsPushController.php`**: Receptor HTTP PUSH (`/iclock/cdata`, `/iclock/getrequest`, `/iclock/devicecmd`; exento de CSRF en `VerifyCsrfToken`).
- **`app/Models/Marcacion.php` y `app/Http/Traits/MarcacionTrait.php`**: Modelo Eloquent limpio (**sin creación de sockets en `__construct()`**); el trait delega de forma diferida a `AttendanceSyncService` para compatibilidad hacia atrás.
- **`app/Console/Commands/AttendanceExport.php`**: Comando `attendance:export` (multi-dispositivo, `--device=`, `--days=`).
- **`app/Console/Commands/BiometricTestCommand.php`**: Comando `biometric:test` para diagnosticar cualquier modelo ZKTeco en campo.
- **`app/Console/Kernel.php`**: Programa `attendance:export` a las `09:00` y `18:30` (con `withoutOverlapping()`).
- **`database/migrations/2026_12_01_000001_add_sync_tracking_and_indexes_to_marcaciones_table.php`**: Migración aditiva segura (`sincronizado_at` + índice compuesto no-único `(numero_documento, fecha)`).
- **`scripts/install-task.ps1` y `scripts/run-export.bat`**: Instalador automático y lanzador portátil del Programador de Tareas de Windows para despliegue en múltiples sedes (sin `lanzador.vbs` ni rutas de usuario fijas).

---

## 3. Reglas Técnicas Críticas (No Romper)

1. **Nunca abrir sockets dentro de `Marcacion` ni de `__construct()` de modelos Eloquent.** Toda comunicación con el hardware pasa por `BiometricManager` y `AttendanceSyncService`.
2. **Fail-Fast obligatorio en handshake:** `connect()` usa `config('zkteco.timeout', 2)` y amplía a `config('zkteco.data_timeout', 15)` solo al conectar. Siempre cerrar sockets en `disconnect()` y `__destruct()`.
3. **Edición de usuarios siempre in-place (`CMD_SET_USER = 8`):** Jamás eliminar y recrear usuarios. Usar `ZKTecoProtocol::buildSetUserPayload()` (usa `pack('V', $cardno)` y `mb_convert_encoding`, nunca `Rats\Helper\User::set()` ni `utf8_decode()`). Exigir `clave_acceso` validada con `hash_equals`.
4. **Rescate preventivo en `deleteAttendances()`:** Mantener siempre la lectura de último segundo, respaldo `{SERIAL}_attlog_rescate_*.dat` y envío a la nube antes de `clearAttendance()`.
5. **Formato estricto `{SERIAL}_attlog.dat`:** Preservar `str_pad($id, 9, ' ', STR_PAD_LEFT) . "\t{$fechaHora}\t1\t{$col4}\t{$col5}\t0\r\n"`.
6. **Compatibilidad con sedes sin migrar:** `AttendanceSyncService` verifica `Schema::hasColumn('marcaciones', 'sincronizado_at')` antes de filtrar/actualizar esa columna.
7. **Skill de proyecto:** Consultar `.agents/skills/zkteco-integration/SKILL.md` al depurar modelos nuevos o tocar protocolos.

---

## 4. Comandos Útiles de Verificación

```powershell
php artisan biometric:test
php artisan optimize:clear
php artisan route:list
php artisan test
```
