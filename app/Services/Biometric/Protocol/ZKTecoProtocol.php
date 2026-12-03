<?php

namespace App\Services\Biometric\Protocol;

use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;

/**
 * Utilidades binarias puras del protocolo ZKTeco (UDP y TCP).
 * Cubre autenticación CMD_AUTH (Comm Key), decodificación multimodelo
 * (8/16/40 bytes para marcaciones y 28/72 bytes para usuarios) y
 * construcción de paquetes CMD_SET_USER sin dependencias deprecated en PHP 8.3+.
 */
class ZKTecoProtocol
{
    public const USHRT_MAX = 65535;

    // Cabecera TCP ZKTeco: bytes 50 50 82 7D
    public const TCP_MAGIC_1 = 0x5050;
    public const TCP_MAGIC_2 = 0x7D82;

    // Comandos de sesión y control
    public const CMD_CONNECT = 1000;
    public const CMD_EXIT = 1001;
    public const CMD_ENABLE_DEVICE = 1002;
    public const CMD_DISABLE_DEVICE = 1003;
    public const CMD_VERSION = 1100;
    public const CMD_AUTH = 1102;

    // Respuestas
    public const CMD_ACK_OK = 2000;
    public const CMD_ACK_ERROR = 2001;
    public const CMD_ACK_DATA = 2002;
    public const CMD_ACK_UNAUTH = 2005;

    // Transferencia de datos y buffers
    public const CMD_PREPARE_DATA = 1500;
    public const CMD_DATA = 1501;
    public const CMD_FREE_DATA = 1502;
    public const CMD_PREPARE_BUFFER = 1503;
    public const CMD_READ_BUFFER = 1504;

    // Comandos de datos y configuración
    public const CMD_SET_USER = 8;
    public const CMD_USERTEMP_RRQ = 9;
    public const CMD_OPTIONS_RRQ = 11;
    public const CMD_ATTLOG_RRQ = 13;
    public const CMD_CLEAR_ATTLOG = 15;
    public const CMD_GET_FREE_SIZES = 50;
    public const CMD_GET_TIME = 201;
    public const CMD_SET_TIME = 202;

    // Constantes FCT
    public const FCT_ATTLOG = 1;
    public const FCT_USER = 5;

    /**
     * Calcula el checksum de 16 bits del protocolo ZKTeco.
     */
    public static function createChecksum(string $packet): int
    {
        $len = strlen($packet);
        $chksum = 0;
        $i = 0;

        while ($len - $i > 1) {
            $word = unpack('v', substr($packet, $i, 2))[1];
            $chksum += $word;
            if ($chksum > self::USHRT_MAX) {
                $chksum -= self::USHRT_MAX;
            }
            $i += 2;
        }

        if ($len - $i === 1) {
            $chksum += ord($packet[$i]);
        }

        while ($chksum > self::USHRT_MAX) {
            $chksum -= self::USHRT_MAX;
        }

        if ($chksum > 0) {
            $chksum = -$chksum;
        } else {
            $chksum = abs($chksum);
        }

        $chksum -= 1;

        while ($chksum < 0) {
            $chksum += self::USHRT_MAX;
        }

        return $chksum & self::USHRT_MAX;
    }

    /**
     * Construye un paquete ZK completo (con o sin encapsulamiento TCP de 8 bytes).
     */
    public static function createPacket(
        int $command,
        int $sessionId,
        int $replyId,
        string $payload = '',
        bool $tcp = false
    ): string {
        $rawForChecksum = pack('vvvv', $command, 0, $sessionId, $replyId) . $payload;
        $chksum = self::createChecksum($rawForChecksum);

        $nextReplyId = $replyId + 1;
        if ($nextReplyId >= self::USHRT_MAX) {
            $nextReplyId -= self::USHRT_MAX;
        }

        $zkPacket = pack('vvvv', $command, $chksum, $sessionId, $nextReplyId) . $payload;

        if ($tcp) {
            return pack('vvV', self::TCP_MAGIC_1, self::TCP_MAGIC_2, strlen($zkPacket)) . $zkPacket;
        }

        return $zkPacket;
    }

    /**
     * Desempaqueta la cabecera ZK de 8 bytes.
     *
     * @return array{command: int, checksum: int, session_id: int, reply_id: int, payload: string}|null
     */
    public static function parseZkPacket(string $zkPacket): ?array
    {
        if (strlen($zkPacket) < 8) {
            return null;
        }

        $header = unpack('vcommand/vchecksum/vsession_id/vreply_id', substr($zkPacket, 0, 8));
        if (!is_array($header)) {
            return null;
        }

        return [
            'command'    => (int) $header['command'],
            'checksum'   => (int) $header['checksum'],
            'session_id' => (int) $header['session_id'],
            'reply_id'   => (int) $header['reply_id'],
            'payload'    => substr($zkPacket, 8),
        ];
    }

    /**
     * Genera el token de 4 bytes para CMD_AUTH (1102) a partir de la Comm Key y Session ID.
     * Compatible con uFace 800 Plus, SpeedFace y firmwares con autenticación habilitada.
     */
    public static function makeCommKey(int $key, int $sessionId, int $ticks = 50): string
    {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            if (($key & (1 << $i)) !== 0) {
                $k = (($k << 1) | 1);
            } else {
                $k = ($k << 1);
            }
        }
        $k = ($k + $sessionId) & 0xFFFFFFFF;

        $bytes = array_values(unpack('C4', pack('V', $k)));
        $xored = [
            $bytes[0] ^ ord('Z'),
            $bytes[1] ^ ord('K'),
            $bytes[2] ^ ord('S'),
            $bytes[3] ^ ord('O'),
        ];

        // Intercambiar las dos mitades de 16 bits
        $swapped = [$xored[2], $xored[3], $xored[0], $xored[1]];
        $b = $ticks & 0xFF;

        return pack(
            'CCCC',
            $swapped[0] ^ $b,
            $swapped[1] ^ $b,
            $b,
            $swapped[3] ^ $b
        );
    }

    /**
     * Decodifica el timestamp entero de 32 bits usado por ZKTeco.
     */
    public static function decodeTime(int $t): string
    {
        $second = $t % 60;
        $t = intdiv($t, 60);

        $minute = $t % 60;
        $t = intdiv($t, 60);

        $hour = $t % 24;
        $t = intdiv($t, 24);

        $day = ($t % 31) + 1;
        $t = intdiv($t, 31);

        $month = ($t % 12) + 1;
        $t = intdiv($t, 12);

        $year = $t + 2000;

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    /**
     * Codifica una fecha "Y-m-d H:i:s" al entero de 32 bits de ZKTeco.
     */
    public static function encodeTime(string $dateTime): int
    {
        $ts = strtotime($dateTime);
        if ($ts === false) {
            return 0;
        }

        $year = (int) date('Y', $ts);
        $month = (int) date('m', $ts);
        $day = (int) date('d', $ts);
        $hour = (int) date('H', $ts);
        $minute = (int) date('i', $ts);
        $second = (int) date('s', $ts);

        return ((($year % 100) * 12 * 31) + (($month - 1) * 31) + ($day - 1)) * 86400
            + ($hour * 3600) + ($minute * 60) + $second;
    }

    /**
     * Convierte texto recibido del dispositivo a UTF-8 limpio sin usar utf8_encode/utf8_decode.
     */
    public static function decodeDeviceString(string $raw): string
    {
        $clean = explode("\0", $raw, 2)[0];
        $clean = trim($clean);
        if ($clean === '') {
            return '';
        }

        if (mb_check_encoding($clean, 'UTF-8')) {
            return $clean;
        }

        return (string) mb_convert_encoding($clean, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Codifica un nombre para enviarlo al biométrico (ISO-8859-1 o UTF-8 según configuración).
     */
    public static function encodeDeviceString(string $text, string $encoding = 'ISO-8859-1'): string
    {
        if (strtoupper($encoding) === 'UTF-8') {
            return $text;
        }

        return (string) mb_convert_encoding($text, $encoding, 'UTF-8');
    }

    /**
     * Autodetecta el tamaño de registro de asistencia (40, 16 u 8 bytes) y decodifica todos los registros.
     *
     * @return BiometricAttendance[]
     */
    public static function decodeAttendanceBuffer(
        string $buffer,
        string|int $packetMode = 'auto',
        ?int $expectedCount = null
    ): array {
        $len = strlen($buffer);
        if ($len < 8) {
            return [];
        }

        $recordSize = self::detectAttendanceRecordSize($buffer, $packetMode, $expectedCount);
        if ($recordSize === null) {
            return [];
        }

        $records = [];
        $offset = 0;

        // Usar <= ($len - $recordSize) para NO perder el último registro (corrige bug > 40 histórico)
        while ($offset + $recordSize <= $len) {
            $chunk = substr($buffer, $offset, $recordSize);
            $offset += $recordSize;

            if ($recordSize === 40) {
                $u = unpack('vuid/a24userid/Cstate/Vtime/Ctype', $chunk);
                $uid = (int) $u['uid'];
                $userid = self::decodeDeviceString($u['userid']);
                $state = (int) $u['state'];
                $timestamp = self::decodeTime((int) $u['time']);
                $type = (int) $u['type'];
            } elseif ($recordSize === 16) {
                $u = unpack('Vuserid/Vtime/Cstate/Ctype', $chunk);
                $uid = (int) $u['userid'];
                $userid = (string) $u['userid'];
                $state = (int) $u['state'];
                $timestamp = self::decodeTime((int) $u['time']);
                $type = (int) $u['type'];
            } else {
                // 8 bytes (modelos antiguos ZEM500 / X628)
                $u = unpack('vuid/Cstate/Vtime/Ctype', $chunk);
                $uid = (int) $u['uid'];
                $userid = (string) $uid;
                $state = (int) $u['state'];
                $timestamp = self::decodeTime((int) $u['time']);
                $type = (int) $u['type'];
            }

            if ($userid === '' || !self::isPlausibleTimestamp($timestamp)) {
                continue;
            }

            $records[] = new BiometricAttendance(
                uid: $uid,
                userid: $userid,
                state: $state,
                timestamp: $timestamp,
                type: $type,
            );
        }

        return $records;
    }

    /**
     * Determina el tamaño del registro de marcación (40, 16 u 8 bytes).
     */
    public static function detectAttendanceRecordSize(
        string $buffer,
        string|int $packetMode = 'auto',
        ?int $expectedCount = null
    ): ?int {
        if (is_numeric($packetMode) && in_array((int) $packetMode, [8, 16, 40], true)) {
            return (int) $packetMode;
        }

        $len = strlen($buffer);

        if ($expectedCount !== null && $expectedCount > 0 && ($len % $expectedCount) === 0) {
            $candidate = intdiv($len, $expectedCount);
            if (in_array($candidate, [40, 16, 8], true)) {
                return $candidate;
            }
        }

        foreach ([40, 16, 8] as $size) {
            if ($len < $size || ($len % $size) !== 0) {
                continue;
            }

            if (self::sampleTimestampIsValid($buffer, $size)) {
                return $size;
            }
        }

        // Fallback por validación de primer registro aunque haya bytes sobrantes al final
        foreach ([40, 16, 8] as $size) {
            if ($len >= $size && self::sampleTimestampIsValid($buffer, $size)) {
                return $size;
            }
        }

        return $len >= 40 ? 40 : ($len >= 16 ? 16 : 8);
    }

    /**
     * Autodetecta el tamaño de registro de usuario (72 o 28 bytes) y decodifica los usuarios.
     *
     * @return array{users: BiometricUser[], record_size: int}
     */
    public static function decodeUserBuffer(
        string $buffer,
        string|int $packetMode = 'auto',
        ?int $expectedCount = null
    ): array {
        $len = strlen($buffer);
        if ($len < 28) {
            return ['users' => [], 'record_size' => 72];
        }

        $recordSize = self::detectUserRecordSize($buffer, $packetMode, $expectedCount);
        $users = [];
        $offset = 0;

        while ($offset + $recordSize <= $len) {
            $chunk = substr($buffer, $offset, $recordSize);
            $offset += $recordSize;

            if ($recordSize === 72) {
                $u = unpack('vuid/Crole/a8password/a24name/Vcardno/Cgroup/a8pad1/a9userid/a15pad2', $chunk);
                $uid = (int) $u['uid'];
                $role = (int) $u['role'];
                $password = self::decodeDeviceString($u['password']);
                $name = self::decodeDeviceString($u['name']);
                $cardno = (int) $u['cardno'];
                $userid = self::decodeDeviceString($u['userid']);
            } else {
                // 28 bytes (generaciones anteriores)
                $u = unpack('vuid/Crole/a5password/a8name/Vcardno/Cpad/Cgroup/vtz/Vuserid', $chunk);
                $uid = (int) $u['uid'];
                $role = (int) $u['role'];
                $password = self::decodeDeviceString($u['password']);
                $name = self::decodeDeviceString($u['name']);
                $cardno = (int) $u['cardno'];
                $userid = (string) ((int) $u['userid'] ?: $uid);
            }

            if ($uid === 0 && $userid === '') {
                continue;
            }

            if ($userid === '') {
                $userid = (string) $uid;
            }
            if ($name === '') {
                $name = $userid;
            }

            $users[] = new BiometricUser(
                uid: $uid,
                userid: $userid,
                name: $name,
                role: $role,
                password: $password,
                cardno: $cardno,
            );
        }

        return ['users' => $users, 'record_size' => $recordSize];
    }

    public static function detectUserRecordSize(
        string $buffer,
        string|int $packetMode = 'auto',
        ?int $expectedCount = null
    ): int {
        if (is_numeric($packetMode) && in_array((int) $packetMode, [28, 72], true)) {
            return (int) $packetMode;
        }

        $len = strlen($buffer);

        if ($expectedCount !== null && $expectedCount > 0 && ($len % $expectedCount) === 0) {
            $candidate = intdiv($len, $expectedCount);
            if (in_array($candidate, [72, 28], true)) {
                return $candidate;
            }
        }

        if ($len >= 72 && ($len % 72) === 0) {
            return 72;
        }

        if ($len >= 28 && ($len % 28) === 0) {
            return 28;
        }

        return $len >= 72 ? 72 : 28;
    }

    /**
     * Construye el payload binario de CMD_SET_USER (8) para crear o actualizar usuarios (72 o 28 bytes).
     * Evita el bug PHP 8+ de hex2bin(dechex(0)) usando pack('V', $cardno) y trunca nombres UTF-8 sin cortar caracteres.
     */
    public static function buildSetUserPayload(
        int $uid,
        string $userid,
        string $name,
        string $password = '',
        int $role = 0,
        int $cardno = 0,
        int $recordSize = 72,
        string $encoding = 'ISO-8859-1'
    ): string {
        $encodedName = self::encodeDeviceString(trim($name), $encoding);
        $isUtf8 = strtoupper($encoding) === 'UTF-8';

        if ($recordSize === 28) {
            $nameBytes = $isUtf8
                ? mb_strcut($encodedName, 0, 8, 'UTF-8')
                : substr($encodedName, 0, 8);

            return pack(
                'vCa5a8VCCvV',
                $uid,
                $role & 0xFF,
                substr($password, 0, 5),
                $nameBytes,
                $cardno,
                1,
                0,
                0,
                (int) preg_replace('/\D+/', '', $userid)
            );
        }

        $nameBytes = $isUtf8
            ? mb_strcut($encodedName, 0, 24, 'UTF-8')
            : substr($encodedName, 0, 24);

        // Formato estándar de 72 bytes (uFace 800, uFace 800 Plus, SpeedFace, MB, K40)
        return pack('vC', $uid, $role & 0xFF)
            . str_pad(substr($password, 0, 8), 8, "\0")
            . str_pad($nameBytes, 24, "\0")
            . pack('V', $cardno)
            . str_pad("\x01", 9, "\0")
            . str_pad(substr(trim($userid), 0, 9), 9, "\0")
            . str_repeat("\0", 15);
    }

    private static function sampleTimestampIsValid(string $buffer, int $size): bool
    {
        $chunk = substr($buffer, 0, $size);

        if ($size === 40) {
            $timeVal = unpack('V', substr($chunk, 27, 4))[1];
        } elseif ($size === 16) {
            $timeVal = unpack('V', substr($chunk, 4, 4))[1];
        } else {
            $timeVal = unpack('V', substr($chunk, 3, 4))[1];
        }

        $decoded = self::decodeTime((int) $timeVal);

        return self::isPlausibleTimestamp($decoded);
    }

    public static function isPlausibleTimestamp(string $ts): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $ts, $m)) {
            return false;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $min = (int) $m[5];
        $sec = (int) $m[6];

        return $year >= 2005 && $year <= 2050
            && checkdate($month, $day, $year)
            && $hour <= 23 && $min <= 59 && $sec <= 59;
    }
}
