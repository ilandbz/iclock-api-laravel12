<?php

namespace App\Services\Biometric\Contracts;

use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\DTO\DeviceInfo;

interface BiometricDriverInterface
{
    public function getDriverName(): string;

    public function getProtocol(): string;

    public function getIp(): string;

    public function getPort(): int;

    public function connect(?int $timeoutSeconds = null): bool;

    public function disconnect(): void;

    public function getDeviceInfo(): DeviceInfo;

    public function getSerialNumber(): string;

    /**
     * @return BiometricUser[]
     */
    public function getUsers(): array;

    /**
     * @return BiometricAttendance[]
     */
    public function getAttendances(): array;

    /**
     * Crea un nuevo usuario en el dispositivo biométrico sobre un UID libre (CMD_SET_USER).
     */
    public function createUser(
        int $uid,
        string $userid,
        string $name,
        string $password = '',
        int $role = 0,
        int $cardno = 0
    ): bool;

    /**
     * Actualiza un usuario in-place sobre su mismo UID interno (CMD_SET_USER)
     * para preservar intactas sus huellas dactilares y plantillas faciales.
     */
    public function updateUserInPlace(
        int $uid,
        string $userid,
        string $name,
        string $password = '',
        int $role = 0,
        int $cardno = 0
    ): bool;

    public function clearAttendance(): bool;
}
