<?php

namespace App\Services\Biometric\Drivers;

use App\Services\Biometric\Contracts\BiometricDriverInterface;
use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\DTO\DeviceInfo;
use App\Services\Biometric\Protocol\ZKTecoProtocol;
use Illuminate\Support\Facades\Log;

/**
 * Driver universal ZKTeco 100% PHP 8.3+.
 * Soporta transporte TCP y UDP, autenticación Comm Key (CMD_AUTH 1102),
 * lectura de buffers grandes (CMD_PREPARE_BUFFER 1503 / CMD_READ_BUFFER 1504 / CMD_FREE_DATA 1502)
 * y autodetección de tamaños de paquete (40/16/8 bytes para marcaciones y 72/28 bytes para usuarios).
 */
class ZKTecoUniversalDriver implements BiometricDriverInterface
{
    private $socket = null;
    private bool $connected = false;
    private int $sessionId = 0;
    private int $replyId = ZKTecoProtocol::USHRT_MAX - 1;
    private int $detectedUserRecordSize = 72;
    private float $currentTimeoutSeconds = 2.0;

    public function __construct(
        private readonly string $ip,
        private readonly int $port = 4370,
        private readonly string $protocol = 'TCP',
        private readonly int $commKey = 0,
        private readonly int $connectTimeout = 2,
        private readonly int $dataTimeout = 15,
        private readonly string|int $attendancePacketMode = 'auto',
        private readonly string|int $userPacketMode = 'auto',
        private readonly string $encoding = 'ISO-8859-1',
    ) {
        if (is_numeric($this->userPacketMode) && in_array((int) $this->userPacketMode, [28, 72], true)) {
            $this->detectedUserRecordSize = (int) $this->userPacketMode;
        }
    }

    public function __destruct()
    {
        $this->closeSocket();
    }

    public function getDriverName(): string
    {
        return $this->isTcp() ? 'universal_tcp' : 'universal_udp';
    }

    public function getProtocol(): string
    {
        return $this->isTcp() ? 'TCP' : 'UDP';
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function connect(?int $timeoutSeconds = null): bool
    {
        if (empty($this->ip)) {
            return false;
        }

        $this->closeSocket();
        $this->sessionId = 0;
        $this->replyId = ZKTecoProtocol::USHRT_MAX - 1;

        $timeout = $timeoutSeconds ?? $this->connectTimeout;

        try {
            if ($this->isTcp()) {
                // Conexión TCP única no bloqueante con socket_select() para respetar el timeout
                // sin abrir un socket previo con fsockopen() que pueda saturar sesiones en uFace 800 Plus.
                if (!$this->connectTcpWithTimeout($timeout)) {
                    $this->closeSocket();
                    return false;
                }

                $this->setSocketTimeout($timeout, 0);
            } else {
                $this->socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
                if ($this->socket === false) {
                    $this->socket = null;
                    return false;
                }

                $this->setSocketTimeout($timeout, 0);
            }

            $reply = $this->sendCommand(ZKTecoProtocol::CMD_CONNECT, '');
            if ($reply === null) {
                $this->closeSocket();
                return false;
            }

            $this->sessionId = $reply['session_id'];

            // Si el dispositivo exige Comm Key (muy frecuente en uFace 800 Plus / SpeedFace)
            if ($reply['command'] === ZKTecoProtocol::CMD_ACK_UNAUTH) {
                $authPayload = ZKTecoProtocol::makeCommKey($this->commKey, $this->sessionId);
                $authReply = $this->sendCommand(ZKTecoProtocol::CMD_AUTH, $authPayload);
                if ($authReply === null || $authReply['command'] !== ZKTecoProtocol::CMD_ACK_OK) {
                    Log::warning('ZKTecoUniversalDriver: CMD_AUTH rechazado (verificar BIOMETRIC_COMM_KEY)', [
                        'ip' => $this->ip,
                        'protocol' => $this->getProtocol(),
                    ]);
                    $this->closeSocket();
                    return false;
                }
            } elseif ($reply['command'] !== ZKTecoProtocol::CMD_ACK_OK) {
                $this->closeSocket();
                return false;
            }

            $this->connected = true;
            // Ampliar timeout tras handshake exitoso para descargas masivas
            $this->setSocketTimeout($this->dataTimeout, 0);

            return true;
        } catch (\Throwable $e) {
            $this->closeSocket();
            return false;
        }
    }

    public function disconnect(): void
    {
        if ($this->connected && $this->socket !== null) {
            try {
                $this->setSocketTimeout(2, 0);
                $this->sendCommand(ZKTecoProtocol::CMD_EXIT, '');
            } catch (\Throwable) {
            }
        }

        $this->closeSocket();
    }

    public function getDeviceInfo(): DeviceInfo
    {
        // Las consultas de metadatos (~OS, WorkCode, MAC, etc.) responden en milisegundos cuando son soportadas.
        // Usar timeout corto (1s) evita exceder max_execution_time (30s) en web si un firmware ignora alguna opción.
        $this->setSocketTimeout(1, 0);

        try {
            $version = $this->getFirmwareVersion();
            $serialNumber = $this->getSerialNumber();
            $deviceName = $this->getOption('~DeviceName');
            $platform = $this->getOption('~Platform');
            $currentTime = $this->getTime();
            $osVersion = $this->getOption('~OS');
            $fmVersion = $this->getOption('~ZKFPVersion');
            $workCode = $this->getOption('WorkCode');
            $ssr = $this->getOption('~SSR');
            $pinWidth = $this->getOption('~PIN2Width');
            $faceFunction = $this->getOption('FaceFunOn');
            $macAddress = $this->getOption('MAC') ?: 'No disponible';

            return new DeviceInfo(
                version: $version,
                osVersion: $osVersion,
                platform: $platform,
                fmVersion: $fmVersion,
                workCode: $workCode,
                ssr: $ssr,
                pinWidth: $pinWidth,
                faceFunction: $faceFunction,
                serialNumber: $serialNumber,
                deviceName: $deviceName,
                currentTime: $currentTime,
                ipAddress: $this->ip,
                port: $this->port,
                macAddress: $macAddress,
                driver: $this->getDriverName(),
                protocol: $this->getProtocol(),
            );
        } finally {
            $this->setSocketTimeout($this->dataTimeout, 0);
        }
    }

    public function getSerialNumber(): string
    {
        $raw = $this->getOption('~SerialNumber');
        $clean = str_replace('~SerialNumber=', '', $raw);
        $clean = trim($clean, "\0 \t\n\r\x0B");

        return $clean !== '' ? $clean : 'BIOMETRICO';
    }

    /**
     * @return BiometricUser[]
     */
    public function getUsers(): array
    {
        $sizes = $this->readSizes();
        $expectedUsers = $sizes['users'] ?? null;

        $raw = $this->isTcp()
            ? $this->readWithBufferTcp(ZKTecoProtocol::CMD_USERTEMP_RRQ, ZKTecoProtocol::FCT_USER)
            : $this->readLargeDataUdp(ZKTecoProtocol::CMD_USERTEMP_RRQ, chr(ZKTecoProtocol::FCT_USER));

        if ($raw === '' || strlen($raw) <= 4) {
            return [];
        }

        // Los primeros 4 bytes del buffer ensamblado indican la longitud total
        $userBuffer = substr($raw, 4);
        $decoded = ZKTecoProtocol::decodeUserBuffer(
            $userBuffer,
            $this->userPacketMode,
            $expectedUsers
        );

        $this->detectedUserRecordSize = $decoded['record_size'];

        return $decoded['users'];
    }

    /**
     * @return BiometricAttendance[]
     */
    public function getAttendances(): array
    {
        $sizes = $this->readSizes();
        $expectedRecords = $sizes['records'] ?? null;

        $raw = $this->isTcp()
            ? $this->readWithBufferTcp(ZKTecoProtocol::CMD_ATTLOG_RRQ, 0)
            : $this->readLargeDataUdp(ZKTecoProtocol::CMD_ATTLOG_RRQ, '');

        if ($raw === '' || strlen($raw) <= 4) {
            return [];
        }

        $attBuffer = substr($raw, 4);

        return ZKTecoProtocol::decodeAttendanceBuffer(
            $attBuffer,
            $this->attendancePacketMode,
            $expectedRecords
        );
    }

    public function createUser(
        int $uid,
        string $userid,
        string $name,
        string $password = '',
        int $role = 0,
        int $cardno = 0
    ): bool {
        return $this->updateUserInPlace($uid, $userid, $name, $password, $role, $cardno);
    }

    public function updateUserInPlace(
        int $uid,
        string $userid,
        string $name,
        string $password = '',
        int $role = 0,
        int $cardno = 0
    ): bool {
        if ($uid <= 0 || $uid > ZKTecoProtocol::USHRT_MAX) {
            return false;
        }

        $payload = ZKTecoProtocol::buildSetUserPayload(
            uid: $uid,
            userid: $userid,
            name: $name,
            password: $password,
            role: $role,
            cardno: $cardno,
            recordSize: $this->detectedUserRecordSize,
            encoding: $this->encoding
        );

        $reply = $this->sendCommand(ZKTecoProtocol::CMD_SET_USER, $payload);

        return $reply !== null && $reply['command'] === ZKTecoProtocol::CMD_ACK_OK;
    }

    public function clearAttendance(): bool
    {
        $reply = $this->sendCommand(ZKTecoProtocol::CMD_CLEAR_ATTLOG, '');

        return $reply !== null && $reply['command'] === ZKTecoProtocol::CMD_ACK_OK;
    }

    private function getFirmwareVersion(): string
    {
        $reply = $this->sendCommand(ZKTecoProtocol::CMD_VERSION, '');
        if ($reply === null || $reply['command'] !== ZKTecoProtocol::CMD_ACK_OK) {
            return '';
        }

        return ZKTecoProtocol::decodeDeviceString($reply['payload']);
    }

    private function getOption(string $optionKey): string
    {
        $reply = $this->sendCommand(ZKTecoProtocol::CMD_OPTIONS_RRQ, $optionKey . "\0");
        if ($reply === null || $reply['command'] !== ZKTecoProtocol::CMD_ACK_OK) {
            return '';
        }

        $text = ZKTecoProtocol::decodeDeviceString($reply['payload']);
        if (str_contains($text, '=')) {
            $parts = explode('=', $text, 2);
            return trim($parts[1]);
        }

        return $text;
    }

    private function getTime(): string
    {
        $reply = $this->sendCommand(ZKTecoProtocol::CMD_GET_TIME, '');
        if ($reply === null || $reply['command'] !== ZKTecoProtocol::CMD_ACK_OK || strlen($reply['payload']) < 4) {
            return '';
        }

        $timeInt = unpack('V', substr($reply['payload'], 0, 4))[1];

        return ZKTecoProtocol::decodeTime((int) $timeInt);
    }

    /**
     * Consulta los contadores internos (usuarios, marcaciones) con CMD_GET_FREE_SIZES (50)
     * para ayudar a la autodetección exacta de tamaño de registro.
     *
     * @return array{users: int|null, records: int|null}
     */
    private function readSizes(): array
    {
        try {
            $reply = $this->sendCommand(ZKTecoProtocol::CMD_GET_FREE_SIZES, '');
            if ($reply === null || $reply['command'] !== ZKTecoProtocol::CMD_ACK_OK || strlen($reply['payload']) < 40) {
                return ['users' => null, 'records' => null];
            }

            // En ZKTeco CMD_GET_FREE_SIZES retorna una matriz de enteros LE de 32 bits:
            // índice 4 (offset 16) = users, índice 8 (offset 32) = records
            $ints = array_values(unpack('V10', substr($reply['payload'], 0, 40)));

            return [
                'users'   => ($ints[4] ?? 0) > 0 ? (int) $ints[4] : null,
                'records' => ($ints[8] ?? 0) > 0 ? (int) $ints[8] : null,
            ];
        } catch (\Throwable) {
            return ['users' => null, 'records' => null];
        }
    }

    /**
     * Lectura robusta de bloques grandes por TCP usando CMD_PREPARE_BUFFER (1503) + CMD_READ_BUFFER (1504).
     */
    private function readWithBufferTcp(int $command, int $fct = 0): string
    {
        $payload = pack('CvVV', 1, $command, $fct, 0);
        $reply = $this->sendCommand(ZKTecoProtocol::CMD_PREPARE_BUFFER, $payload);

        if ($reply === null) {
            return '';
        }

        if ($reply['command'] === ZKTecoProtocol::CMD_DATA) {
            return $reply['payload'];
        }

        if ($reply['command'] !== ZKTecoProtocol::CMD_ACK_OK || strlen($reply['payload']) < 5) {
            return '';
        }

        $meta = unpack('Cflag/Vsize', substr($reply['payload'], 0, 5));
        $totalSize = (int) $meta['size'];
        if ($totalSize <= 0) {
            $this->freeData();
            return '';
        }

        $chunkSize = 0xFFC0; // 65,472 bytes por bloque (estándar TCP ZKTeco)
        $data = '';
        $start = 0;

        while ($start < $totalSize) {
            $remaining = $totalSize - $start;
            $requestSize = min($chunkSize, $remaining);

            $chunkReply = $this->sendCommand(
                ZKTecoProtocol::CMD_READ_BUFFER,
                pack('VV', $start, $requestSize)
            );

            if ($chunkReply === null) {
                break;
            }

            if ($chunkReply['command'] === ZKTecoProtocol::CMD_DATA) {
                $chunkData = $chunkReply['payload'];
            } elseif ($chunkReply['command'] === ZKTecoProtocol::CMD_PREPARE_DATA) {
                $chunkExpected = strlen($chunkReply['payload']) >= 4
                    ? (int) unpack('V', substr($chunkReply['payload'], 0, 4))[1]
                    : $requestSize;
                $chunkData = $this->receiveDataPackets($chunkExpected);
            } else {
                break;
            }

            if ($chunkData === '') {
                break;
            }

            $data .= $chunkData;
            $start += strlen($chunkData);
        }

        $this->freeData();

        return $data;
    }

    /**
     * Lectura de bloques grandes por UDP usando CMD_PREPARE_DATA (1500) + secuencia de CMD_DATA (1501).
     */
    private function readLargeDataUdp(int $command, string $payload): string
    {
        $reply = $this->sendCommand($command, $payload);
        if ($reply === null) {
            return '';
        }

        if ($reply['command'] === ZKTecoProtocol::CMD_DATA) {
            return $reply['payload'];
        }

        if ($reply['command'] !== ZKTecoProtocol::CMD_PREPARE_DATA || strlen($reply['payload']) < 4) {
            return '';
        }

        $expectedSize = (int) unpack('V', substr($reply['payload'], 0, 4))[1];
        if ($expectedSize <= 0) {
            $this->freeData();
            return '';
        }

        $data = $this->receiveDataPackets($expectedSize);
        $this->freeData();

        return $data;
    }

    private function receiveDataPackets(int $expectedSize): string
    {
        $buffer = '';
        $errors = 0;
        $maxErrors = 5;

        while (strlen($buffer) < $expectedSize) {
            $packet = $this->receivePacket();
            if ($packet === null) {
                $errors++;
                if ($errors >= $maxErrors) {
                    break;
                }
                continue;
            }

            $errors = 0;

            if ($packet['command'] === ZKTecoProtocol::CMD_DATA) {
                $buffer .= $packet['payload'];
            } elseif ($packet['command'] === ZKTecoProtocol::CMD_ACK_OK) {
                // El dispositivo notificó fin de transmisión
                return $buffer;
            } elseif ($packet['command'] === ZKTecoProtocol::CMD_ACK_ERROR) {
                break;
            }
        }

        // Consumir el paquete CMD_ACK_OK final con timeout corto (250ms) para evitar
        // esperar 15s en firmwares que no envían ACK extra tras completar los bytes esperados.
        $this->setSocketTimeout(0, 250000);
        $this->receivePacket();
        $this->setSocketTimeout($this->dataTimeout, 0);

        return $buffer;
    }

    private function freeData(): void
    {
        try {
            $this->sendCommand(ZKTecoProtocol::CMD_FREE_DATA, '');
        } catch (\Throwable) {
        }
    }

    /**
     * @return array{command: int, checksum: int, session_id: int, reply_id: int, payload: string}|null
     */
    private function sendCommand(int $command, string $payload): ?array
    {
        if ($this->socket === null) {
            return null;
        }

        $packet = ZKTecoProtocol::createPacket(
            command: $command,
            sessionId: $this->sessionId,
            replyId: $this->replyId,
            payload: $payload,
            tcp: $this->isTcp()
        );

        if ($this->isTcp()) {
            $written = $this->writeAllTcp($packet);
            if (!$written) {
                return null;
            }
        } else {
            $sent = @socket_sendto($this->socket, $packet, strlen($packet), 0, $this->ip, $this->port);
            if ($sent === false) {
                return null;
            }
        }

        $reply = $this->receivePacket();
        if ($reply !== null) {
            $this->replyId = $reply['reply_id'];
        }

        return $reply;
    }

    /**
     * Lee exactamente un paquete ZKTeco (respetando framing TCP o datagrama UDP).
     *
     * @return array{command: int, checksum: int, session_id: int, reply_id: int, payload: string}|null
     */
    private function receivePacket(): ?array
    {
        if ($this->socket === null) {
            return null;
        }

        if ($this->isTcp()) {
            $tcpHeader = $this->readExactTcp(8);
            if ($tcpHeader === null) {
                return null;
            }

            $top = unpack('vm1/vm2/Vlen', $tcpHeader);
            if (!is_array($top) || $top['m1'] !== ZKTecoProtocol::TCP_MAGIC_1 || $top['m2'] !== ZKTecoProtocol::TCP_MAGIC_2) {
                return null;
            }

            $zkLen = (int) $top['len'];
            if ($zkLen < 8 || $zkLen > 16 * 1024 * 1024) {
                return null;
            }

            $zkPacket = $this->readExactTcp($zkLen);
            if ($zkPacket === null) {
                return null;
            }

            return ZKTecoProtocol::parseZkPacket($zkPacket);
        }

        $buf = '';
        $fromIp = $this->ip;
        $fromPort = $this->port;
        $bytes = @socket_recvfrom($this->socket, $buf, 65535, 0, $fromIp, $fromPort);

        if ($bytes === false || $bytes < 8) {
            return null;
        }

        return ZKTecoProtocol::parseZkPacket($buf);
    }

    private function writeAllTcp(string $data): bool
    {
        $total = strlen($data);
        $sent = 0;

        while ($sent < $total) {
            $n = @socket_write($this->socket, substr($data, $sent), $total - $sent);
            if ($n === false || $n === 0) {
                return false;
            }
            $sent += $n;
        }

        return true;
    }

    private function readExactTcp(int $length): ?string
    {
        if ($this->socket === null) {
            return null;
        }

        $buffer = '';
        $deadline = microtime(true) + max(0.25, $this->currentTimeoutSeconds + 0.25);

        while (strlen($buffer) < $length) {
            if (microtime(true) > $deadline) {
                return null;
            }

            $chunk = @socket_read($this->socket, $length - strlen($buffer), PHP_BINARY_READ);
            if ($chunk === '') {
                // El reloj cerró la conexión TCP (EOF): evitar más lecturas sobre un socket muerto
                $this->closeSocket();
                return null;
            }
            if ($chunk === false) {
                $err = @socket_last_error($this->socket);
                if (!in_array($err, [10060, 11, 35, 110, 10035], true)) {
                    $this->closeSocket();
                }
                return null;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function connectTcpWithTimeout(int $timeoutSeconds): bool
    {
        $this->socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($this->socket === false) {
            $this->socket = null;
            return false;
        }

        @socket_set_nonblock($this->socket);
        $ok = @socket_connect($this->socket, $this->ip, $this->port);

        if (!$ok) {
            $err = @socket_last_error($this->socket);
            // En Windows: WSAEWOULDBLOCK (10035) / WSAEINPROGRESS (10036); en Linux: EINPROGRESS (115)
            $inProgressCodes = [10035, 10036, 115];
            if (defined('SOCKET_EINPROGRESS')) {
                $inProgressCodes[] = SOCKET_EINPROGRESS;
            }
            if (defined('SOCKET_EWOULDBLOCK')) {
                $inProgressCodes[] = SOCKET_EWOULDBLOCK;
            }

            if (!in_array($err, $inProgressCodes, true)) {
                return false;
            }

            $read = null;
            $write = [$this->socket];
            $except = [$this->socket];
            $selected = @socket_select($read, $write, $except, max(1, $timeoutSeconds), 0);

            if ($selected === false || $selected === 0 || !empty($except) || empty($write)) {
                return false;
            }

            $soError = @socket_get_option($this->socket, SOL_SOCKET, SO_ERROR);
            if ($soError !== 0) {
                return false;
            }
        }

        @socket_set_block($this->socket);

        return true;
    }

    private function setSocketTimeout(int $seconds, int $microseconds = 0): void
    {
        $this->currentTimeoutSeconds = $seconds + ($microseconds / 1_000_000);

        if ($this->socket === null) {
            return;
        }

        $timeout = ['sec' => $seconds, 'usec' => $microseconds];
        @socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, $timeout);
        @socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, $timeout);
    }

    private function closeSocket(): void
    {
        $this->connected = false;
        if ($this->socket !== null) {
            @socket_close($this->socket);
            $this->socket = null;
        }
    }

    private function isTcp(): bool
    {
        return strtoupper($this->protocol) === 'TCP';
    }
}
