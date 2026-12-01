# Matriz de Protocolos y Generaciones ZKTeco

Referencia rápida de diferencias de firmware y protocolo entre modelos de la marca **ZKTeco** para seleccionar el driver adecuado en cada establecimiento.

## 1. Comparativa por Familia / Modelo

| Familia / Modelo Ejemplo | Plataforma Típica | Transporte Pull (4370) | Tamaño Registro Asistencia | Tamaño Registro Usuario | Comm Key (`CMD_AUTH 1102`) | Soporta ADMS / PUSH HTTP |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **uFace 800** | ZMM220 / ZMM100 | UDP (y TCP) | 40 bytes | 72 bytes | Opcional | Sí (según firmware) |
| **uFace 800 Plus** | ZMM510 / Linux | **TCP recomendado** (UDP a veces limitado) | 40 bytes | 72 bytes (UTF-8) | Frecuente (`CMD_ACK_UNAUTH 2005`) | **Sí (nativo)** |
| **SpeedFace / ProFace / SenseFace** | Visible Light Linux | TCP 4370 (o bloqueado si ADMS activo) | 40 bytes | 72 bytes | Frecuente | **Sí (nativo, recomendado)** |
| **MB160 / MB360 / MB460 / iFace** | ZEM / ZMM | TCP o UDP | 40 bytes | 72 bytes | Opcional | Depende de variante (`ID`/ADMS) |
| **K40 / K14 / LX14 / LX50** | ZEM800 / ZMM | UDP o TCP | 40 bytes (algunos antiguos 16 bytes) | 72 bytes (algunos 28 bytes) | Opcional | Generalmente No (solo K40 Pro/ADMS) |
| **X628 / MA300 / iClock Legacy** | ZEM500 / ZEM560 | UDP / TCP | **8 o 16 bytes** | **28 bytes** | Opcional | Solo variantes iClock PUSH |

## 2. Causas Frecuentes de Fallo en Librerías PHP Legadas (`rats/zkteco` y `ZKLibrary`)

1. **`rats/zkteco` solo habla UDP:** Si el equipo (p. ej. uFace 800 Plus) requiere TCP o la red/VPN descarta datagramas UDP fragmentados > 1024 bytes, la descarga falla o regresa vacía.
2. **Sin autenticación `CMD_AUTH (1102)`:** Cuando el dispositivo devuelve `CMD_ACK_UNAUTH (2005)`, `rats/zkteco` ignora el reto y continúa sin sesión autorizada; `ZKLibrary` devuelve `false`.
3. **Offsets y tamaños hardcodeados:**
   - Ambos asumen registros de **40 bytes** (asistencia) y **72 bytes** (usuarios). En modelos antiguos (8/16 bytes y 28 bytes), el parseo produce fechas inválidas o basura.
   - Ambos usan `while (strlen($data) > 40)` en lugar de `>= 40`, perdiendo el **último registro** del buffer cuando el tamaño es exacto.
4. **Falta de `CMD_FREE_DATA (1502)`:** En firmwares nuevos, no liberar el buffer tras leer bloques grandes deja el dispositivo lento o rechazando la siguiente petición.
5. **Codificación de nombres:** `utf8_decode()` / `utf8_encode()` están deprecados desde PHP 8.2; usar `mb_convert_encoding()`.

## 3. Estrategias Recomendadas de Integración

- **Opción A (Óptima para equipos con ADMS):** Receptor **iClock PUSH (`/iclock/cdata`, `/iclock/getrequest`)** dentro de Laravel. El reloj empuja marcaciones en texto plano tabulado por HTTP, eliminando incompatibilidades binarias y descargas completas repetitivas.
- **Opción B (Pull universal en PHP):** Patrón **Strategy / Manager** (`BiometricDriverInterface`) con auto-detección: intenta TCP con `CMD_PREPARE_BUFFER (1503)` + `CMD_AUTH`, fallback a UDP, y autodetecta tamaños de registro (40/16/8 y 72/28) leyendo la cabecera de tamaño de paquete.
- **Opción C (Puente `pyzk` para casos difíciles):** Driver `PyZkBridgeDriver` invocando un script CLI mínimo con la librería Python `pyzk` (`fananimi/pyzk`), la más madura para cubrir TCP/UDP, `CMD_AUTH` y todos los tamaños de paquete de ZKTeco.
