---
name: zkteco-integration
description: >-
  Runbook técnico para diagnosticar, agregar o refactorizar drivers y modelos de
  relojes biométricos ZKTeco en iclock-api (uFace 800, uFace 800 Plus, SpeedFace,
  MB160/360, K40, LX14 y generaciones previas). Úsala al integrar un nuevo modelo
  de establecimiento, depurar fallos de conexión UDP/TCP/ADMS o modificar la capa
  de comunicación biométrica.
---

# Integración y Compatibilidad Multimodelo ZKTeco (`iclock-api`)

Esta skill guía el diagnóstico e incorporación segura de distintos modelos de relojes biométricos **ZKTeco** sin romper establecimientos existentes (como los que operan con **uFace 800**).

## Cuándo Consultar la Matriz de Protocolos

Antes de implementar un nuevo driver o ajustar buffers binarios, lee [protocol-matrix.md](./references/protocol-matrix.md) para revisar las diferencias exactas entre familias ZKTeco (tamaños de paquete 8/16/40 bytes, usuarios 28/72 bytes, `CMD_AUTH`, TCP vs UDP y ADMS/PUSH).

## Reglas Inquebrantables al Tocar la Capa Biométrica

1. **Fail-Fast obligatorio en handshake:** Mantener timeout corto (`config('zkteco.timeout', 2)`) durante `connect()` y elevar a `>= 15s` solo tras confirmar sesión activa.
2. **Edición de usuarios siempre in-place (`CMD_SET_USER = 8`):** Jamás eliminar y recrear un usuario para cambiar DNI o nombre; eso borra huellas y rostros asociados al `uid`.
3. **Contrato normalizado obligatorio:** Todo driver nuevo o refactorizado debe implementar una interfaz común y devolver:
   - Usuarios: `['uid' => int, 'userid' => string, 'name' => string, 'role' => int, 'password' => string, 'cardno' => int]`
   - Marcaciones: `['uid' => int, 'userid' => string, 'state' => int, 'timestamp' => string, 'type' => int]`
   - Nunca exponer arrays posicionales (`$att[0]..$att[4]`) fuera del driver.
4. **Rescate antes de limpiar (`clearAttendance`):** Conservar la lectura de último segundo + respaldo `{SERIAL}_attlog_rescate_*.dat` antes de vaciar la memoria del reloj.
5. **No abrir sockets en modelos Eloquent:** La capa de transporte biométrico debe vivir en `App\Services\Biometric\*` y nunca dentro del `__construct()` de un modelo `Eloquent`.
6. **Formato `.dat` compatible con USB nativo:** Preservar exactamente `str_pad($id, 9, ' ', STR_PAD_LEFT) . "\t{$fechaHora}\t1\t{$col4}\t{$col5}\t0\r\n"`.

## Procedimiento de Diagnóstico para un Nuevo Modelo en Establecimiento

1. **Ejecutar el diagnóstico automático integrado:**
   ```powershell
   php artisan biometric:test
   ```
   Evalúa automáticamente `universal_tcp`, `universal_udp` y `rats_udp`, reporta firmware/serie/contadores y sugiere las variables exactas de `.env`.
2. **Verificar conectividad de red y puerto `4370` (si falla el diagnóstico):**
   - Probar alcance TCP al puerto `4370` (`Test-NetConnection <IP> -Port 4370`).
   - Confirmar si el dispositivo tiene **Comm Key** distinta de `0` (Menú > Comm > PC Connection / Clave de comunicación) y configurarla en `BIOMETRIC_COMM_KEY`.
3. **Verificar soporte de ADMS / Cloud Server (PUSH):**
   - Revisar en el reloj: *Menú > Comm > Cloud Server Settings (ADMS)*.
   - Si el equipo soporta ADMS (uFace 800, uFace 800 Plus, SpeedFace, MB460/560, G3, iClock), apuntar la IP/puerto del reloj hacia esta instancia (rutas `/iclock/cdata` y `/iclock/getrequest` en `AdmsPushController`).
4. **Identificar perfil Pull (si no usa ADMS):**
   - Revisar `config/zkteco.php` (`driver`, `protocol`, `comm_key`, `attendance_packet_mode`, `user_packet_mode`, `encoding`).
   - Para depuración en código, toda lógica binaria vive en `App\Services\Biometric\Protocol\ZKTecoProtocol` y `App\Services\Biometric\Drivers\ZKTecoUniversalDriver`.
5. **Validar cambios localmente antes de desplegar en sede:**
   ```powershell
   php artisan optimize:clear
   php artisan test
   ```
