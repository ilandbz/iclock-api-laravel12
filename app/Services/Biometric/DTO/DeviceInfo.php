<?php

namespace App\Services\Biometric\DTO;

class DeviceInfo
{
    public function __construct(
        public readonly string $version = '',
        public readonly string $osVersion = '',
        public readonly string $platform = '',
        public readonly string $fmVersion = '',
        public readonly string $workCode = '',
        public readonly string $ssr = '',
        public readonly string $pinWidth = '',
        public readonly string $faceFunction = '',
        public readonly string $serialNumber = '',
        public readonly string $deviceName = '',
        public readonly string $currentTime = '',
        public readonly string $ipAddress = '',
        public readonly int $port = 4370,
        public readonly string $macAddress = 'No disponible',
        public readonly string $driver = '',
        public readonly string $protocol = '',
    ) {
    }

    public function toArray(): array
    {
        return [
            'version'       => $this->version,
            'os_version'    => $this->osVersion,
            'platform'      => $this->platform,
            'fm_version'    => $this->fmVersion,
            'work_code'     => $this->workCode,
            'ssr'           => $this->ssr,
            'pin_width'     => $this->pinWidth,
            'face_function' => $this->faceFunction,
            'serial_number' => $this->serialNumber,
            'device_name'   => $this->deviceName,
            'current_time'  => $this->currentTime,
            'ip_address'    => $this->ipAddress,
            'port'          => $this->port,
            'mac_address'   => $this->macAddress,
            'driver'        => $this->driver,
            'protocol'      => $this->protocol,
        ];
    }
}
