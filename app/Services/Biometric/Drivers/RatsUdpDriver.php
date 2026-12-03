<?php

namespace App\Services\Biometric\Drivers;

use App\Services\Biometric\Contracts\BiometricDriverInterface;
use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\DTO\DeviceInfo;
use App\Services\Biometric\Protocol\ZKTecoProtocol;
use Rats\Zkteco\Lib\Helper\Util as RatsUtil;
use Rats\Zkteco\Lib\ZKTeco;

/**
 * Adaptador para la librería Rats\Zkteco\Lib\ZKTeco (UDP).
 * Mantiene compatibilidad total con equipos uFace 800 ya probados en producción.
 */
class RatsUdpDriver implements BiometricDriverInterface
{
    private ?ZKTeco $client = null;

    public function __construct(
        private readonly string $ip,
        private readonly int $port = 4370,
        private readonly int $connectTimeout = 2,
        private readonly int $dataTimeout = 15,
    ) {
    }

    public function __destruct()
    {
        $this->closeSocket();
    }

    public function getDriverName(): string
    {
        return 'rats_udp';
    }

    public function getProtocol(): string
    {
        return 'UDP';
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

        try {
            $this->client = new ZKTeco($this->ip, $this->port);
            $this->setSocketTimeout($timeoutSeconds ?? $this->connectTimeout, 0);

            $ok = (bool) @$this->client->connect();
            if ($ok) {
                $this->setSocketTimeout($this->dataTimeout, 0);
                return true;
            }
        } catch (\Throwable) {
        }

        $this->closeSocket();
        return false;
    }

    public function disconnect(): void
    {
        if ($this->client !== null) {
            try {
                @$this->client->disconnect();
            } catch (\Throwable) {
            }
        }

        $this->closeSocket();
    }

    public function getDeviceInfo(): DeviceInfo
    {
        $mac = 'No disponible (no soportado por SDK)';
        if ($this->client !== null && method_exists($this->client, 'getMac')) {
            try {
                $mac = trim((string) $this->client->getMac(), "\0");
            } catch (\Throwable $e) {
                $mac = 'Error al obtener MAC: ' . $e->getMessage();
            }
        }

        return new DeviceInfo(
            version: trim((string) $this->client?->version(), "\0"),
            osVersion: trim((string) $this->client?->osVersion(), "\0"),
            platform: trim((string) $this->client?->platform(), "\0"),
            fmVersion: trim((string) $this->client?->fmVersion(), "\0"),
            workCode: trim((string) $this->client?->workCode(), "\0"),
            ssr: trim((string) $this->client?->ssr(), "\0"),
            pinWidth: trim((string) $this->client?->pinWidth(), "\0"),
            faceFunction: trim((string) $this->client?->faceFunctionOn(), "\0"),
            serialNumber: $this->getSerialNumber(),
            deviceName: trim((string) $this->client?->deviceName(), "\0"),
            currentTime: (string) $this->client?->getTime(),
            ipAddress: $this->ip,
            port: $this->port,
            macAddress: $mac,
            driver: $this->getDriverName(),
            protocol: $this->getProtocol(),
        );
    }

    public function getSerialNumber(): string
    {
        try {
            $raw = (string) $this->client?->serialNumber();
            $serial = str_replace('~SerialNumber=', '', $raw);
            $serial = trim($serial, "\0 \t\n\r\x0B");

            return $serial !== '' ? $serial : 'BIOMETRICO';
        } catch (\Throwable) {
            return 'BIOMETRICO';
        }
    }

    /**
     * @return BiometricUser[]
     */
    public function getUsers(): array
    {
        $rawUsers = $this->client?->getUser();
        if (!is_array($rawUsers)) {
            return [];
        }

        $users = [];
        foreach ($rawUsers as $key => $u) {
            $users[] = new BiometricUser(
                uid: (int) ($u['uid'] ?? $key),
                userid: trim((string) ($u['userid'] ?? '')),
                name: trim((string) ($u['name'] ?? '')),
                role: (int) ($u['role'] ?? 0),
                password: trim((string) ($u['password'] ?? '')),
                cardno: (int) trim((string) ($u['cardno'] ?? 0)),
            );
        }

        return $users;
    }

    /**
     * @return BiometricAttendance[]
     */
    public function getAttendances(): array
    {
        $raw = $this->client?->getAttendance();
        if (!is_array($raw)) {
            return [];
        }

        $records = [];
        foreach ($raw as $item) {
            if (empty($item['timestamp'])) {
                continue;
            }
            $records[] = new BiometricAttendance(
                uid: (int) ($item['uid'] ?? 0),
                userid: trim((string) ($item['id'] ?? '')),
                state: (int) ($item['state'] ?? 1),
                timestamp: (string) $item['timestamp'],
                type: (int) ($item['type'] ?? 0),
            );
        }

        return $records;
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
        if ($this->client === null || $uid <= 0 || $uid > ZKTecoProtocol::USHRT_MAX) {
            return false;
        }

        // Construir directamente el paquete de 72 bytes para evitar el bug PHP 8+ de Rats\Helper\User::set()
        $commandString = ZKTecoProtocol::buildSetUserPayload(
            uid: $uid,
            userid: $userid,
            name: $name,
            password: $password,
            role: $role,
            cardno: $cardno,
            recordSize: 72,
            encoding: 'ISO-8859-1'
        );

        $result = $this->client->_command(RatsUtil::CMD_SET_USER, $commandString);

        return $result !== false;
    }

    public function clearAttendance(): bool
    {
        if ($this->client === null) {
            return false;
        }

        return $this->client->clearAttendance() !== false;
    }

    private function setSocketTimeout(int $seconds, int $microseconds = 0): void
    {
        if ($this->client !== null && isset($this->client->_zkclient) && $this->client->_zkclient) {
            $timeout = ['sec' => $seconds, 'usec' => $microseconds];
            @socket_set_option($this->client->_zkclient, SOL_SOCKET, SO_RCVTIMEO, $timeout);
            @socket_set_option($this->client->_zkclient, SOL_SOCKET, SO_SNDTIMEO, $timeout);
        }
    }

    private function closeSocket(): void
    {
        if ($this->client !== null && isset($this->client->_zkclient) && $this->client->_zkclient) {
            @socket_close($this->client->_zkclient);
            $this->client->_zkclient = null;
        }
        $this->client = null;
    }
}
