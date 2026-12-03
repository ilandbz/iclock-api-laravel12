<?php

namespace App\Services\Biometric\Drivers;

use App\Services\Biometric\Contracts\BiometricDriverInterface;
use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\DTO\DeviceInfo;
use App\Services\Biometric\Protocol\ZKTecoProtocol;
use App\ZKService\ZKLibrary;

/**
 * Adaptador para la librería heredada App\ZKService\ZKLibrary (TCP/UDP).
 * Corrige la inversión histórica de índices [2] (state) y [4] (type) normalizando a DTOs.
 */
class ZKLibraryLegacyDriver implements BiometricDriverInterface
{
    private ?ZKLibrary $client = null;

    public function __construct(
        private readonly string $ip,
        private readonly int $port = 4370,
        private readonly string $protocol = 'UDP',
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
        return 'zklibrary_' . strtolower($this->protocol);
    }

    public function getProtocol(): string
    {
        return strtoupper($this->protocol);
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
            $this->client = new ZKLibrary($this->ip, $this->port, $this->getProtocol());
            $this->client->setTimeout($timeoutSeconds ?? $this->connectTimeout, 0);

            $ok = (bool) @$this->client->connect();
            if ($ok) {
                $this->client->setTimeout($this->dataTimeout, 0);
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
        return new DeviceInfo(
            version: trim((string) @$this->client?->getVersion(), "\0"),
            serialNumber: $this->getSerialNumber(),
            deviceName: trim((string) @$this->client?->getDeviceName(), "\0"),
            currentTime: (string) @$this->client?->getTime(),
            ipAddress: $this->ip,
            port: $this->port,
            macAddress: 'No disponible (no soportado por SDK)',
            driver: $this->getDriverName(),
            protocol: $this->getProtocol(),
        );
    }

    public function getSerialNumber(): string
    {
        try {
            $raw = (string) @$this->client?->getSerialNumber(false);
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
        foreach ($rawUsers as $uid => $u) {
            $users[] = new BiometricUser(
                uid: (int) $uid,
                userid: trim((string) ($u[0] ?? '')),
                name: ZKTecoProtocol::decodeDeviceString((string) ($u[1] ?? '')),
                role: (int) ($u[2] ?? 0),
                password: trim((string) ($u[3] ?? '')),
                cardno: 0,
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

        // ZKLibrary::getAttendance retorna exactamente: [0=>uid, 1=>id, 2=>state, 3=>timestamp, 4=>type]
        $records = [];
        foreach ($raw as $item) {
            if (empty($item[3])) {
                continue;
            }
            $records[] = new BiometricAttendance(
                uid: (int) ($item[0] ?? 0),
                userid: trim((string) ($item[1] ?? '')),
                state: (int) ($item[2] ?? 1),
                timestamp: (string) $item[3],
                type: (int) ($item[4] ?? 0),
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

        $payload = ZKTecoProtocol::buildSetUserPayload(
            uid: $uid,
            userid: $userid,
            name: $name,
            password: $password,
            role: $role,
            cardno: $cardno,
            recordSize: 72,
            encoding: 'ISO-8859-1'
        );

        $res = $this->client->execCommand(ZKTecoProtocol::CMD_SET_USER, $payload);

        return $res !== false;
    }

    public function clearAttendance(): bool
    {
        if ($this->client === null) {
            return false;
        }

        return $this->client->clearAttendance() !== false;
    }

    private function closeSocket(): void
    {
        if ($this->client !== null && isset($this->client->socket) && $this->client->socket) {
            @socket_close($this->client->socket);
            $this->client->socket = null;
        }
        $this->client = null;
    }
}
