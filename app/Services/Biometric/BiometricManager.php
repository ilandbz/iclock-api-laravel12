<?php

namespace App\Services\Biometric;

use App\Services\Biometric\Contracts\BiometricDriverInterface;
use App\Services\Biometric\Drivers\RatsUdpDriver;
use App\Services\Biometric\Drivers\ZKLibraryLegacyDriver;
use App\Services\Biometric\Drivers\ZKTecoUniversalDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Resuelve y conecta el driver biométrico apropiado para cada dispositivo configurado.
 * Soporta selección explícita, compatibilidad heredada con ESTABLECIMIENTO_MASTER
 * y modo 'auto' (autodetección TCP -> UDP -> Rats UDP).
 */
class BiometricManager
{
    /**
     * Devuelve la configuración normalizada de un dispositivo (por clave o el dispositivo por defecto).
     */
    public function getDeviceConfig(?string $deviceKey = null): array
    {
        $devices = config('zkteco.devices', []);
        $key = $deviceKey ?: config('zkteco.default_device', 'default');

        if (!empty($devices) && isset($devices[$key]) && is_array($devices[$key])) {
            return $this->normalizeConfig($devices[$key], $key);
        }

        return $this->normalizeConfig([
            'name'                   => 'Principal',
            'ip'                     => config('zkteco.ip'),
            'port'                   => config('zkteco.port', 4370),
            'driver'                 => config('zkteco.driver'),
            'protocol'               => config('zkteco.protocol', 'UDP'),
            'establecimiento_master' => config('zkteco.establecimiento_master', true),
            'comm_key'               => config('zkteco.comm_key', 0),
            'timeout'                => config('zkteco.timeout', 2),
            'data_timeout'           => config('zkteco.data_timeout', 15),
            'attendance_packet_mode' => config('zkteco.attendance_packet_mode', 'auto'),
            'user_packet_mode'       => config('zkteco.user_packet_mode', 'auto'),
            'encoding'               => config('zkteco.encoding', 'ISO-8859-1'),
        ], 'default');
    }

    /**
     * Lista todos los dispositivos configurados y activos.
     *
     * @return array<string, array>
     */
    public function getConfiguredDevices(): array
    {
        $devices = config('zkteco.devices', []);

        if (empty($devices)) {
            $default = $this->getDeviceConfig('default');
            return !empty($default['ip']) ? ['default' => $default] : [];
        }

        $result = [];
        foreach ($devices as $key => $cfg) {
            if (!is_array($cfg) || empty($cfg['ip'])) {
                continue;
            }
            if (array_key_exists('active', $cfg) && !$cfg['active']) {
                continue;
            }
            $result[(string) $key] = $this->normalizeConfig($cfg, (string) $key);
        }

        return $result;
    }

    /**
     * Crea e intenta conectar el driver adecuado.
     * En modo 'auto', intenta primero el último driver exitoso en caché y luego hace fallback automático.
     */
    public function connect(?string $deviceKey = null, ?int $timeoutSeconds = null): ?BiometricDriverInterface
    {
        $cfg = $this->getDeviceConfig($deviceKey);
        if (empty($cfg['ip'])) {
            return null;
        }

        $requestedDriver = $cfg['driver'];
        $candidates = $this->resolveCandidateDrivers($cfg);

        foreach ($candidates as $driverType) {
            $driver = $this->makeDriver($driverType, $cfg);
            if ($driver->connect($timeoutSeconds ?? $cfg['timeout'])) {
                if ($requestedDriver === 'auto') {
                    Cache::put($this->autoCacheKey($cfg), $driverType, now()->addMinutes(15));
                }
                return $driver;
            }
        }

        Log::warning('BiometricManager: no se pudo conectar con ningún driver candidato', [
            'device'     => $cfg['key'],
            'ip'         => $cfg['ip'],
            'port'       => $cfg['port'],
            'candidates' => $candidates,
        ]);

        return null;
    }

    /**
     * Crea una instancia de driver sin conectarla todavía.
     */
    public function makeDriver(string $driverType, array $cfg): BiometricDriverInterface
    {
        return match ($driverType) {
            'universal_tcp' => new ZKTecoUniversalDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                protocol: 'TCP',
                commKey: (int) $cfg['comm_key'],
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
                attendancePacketMode: $cfg['attendance_packet_mode'],
                userPacketMode: $cfg['user_packet_mode'],
                encoding: (string) $cfg['encoding'],
            ),
            'universal_udp' => new ZKTecoUniversalDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                protocol: 'UDP',
                commKey: (int) $cfg['comm_key'],
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
                attendancePacketMode: $cfg['attendance_packet_mode'],
                userPacketMode: $cfg['user_packet_mode'],
                encoding: (string) $cfg['encoding'],
            ),
            'rats_udp' => new RatsUdpDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
            ),
            'zklibrary_tcp' => new ZKLibraryLegacyDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                protocol: 'TCP',
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
            ),
            'zklibrary_udp', 'zklibrary' => new ZKLibraryLegacyDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                protocol: strtoupper((string) ($cfg['protocol'] ?? 'UDP')),
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
            ),
            default => new ZKTecoUniversalDriver(
                ip: (string) $cfg['ip'],
                port: (int) $cfg['port'],
                protocol: strtoupper((string) ($cfg['protocol'] ?? 'TCP')),
                commKey: (int) $cfg['comm_key'],
                connectTimeout: (int) $cfg['timeout'],
                dataTimeout: (int) $cfg['data_timeout'],
                attendancePacketMode: $cfg['attendance_packet_mode'],
                userPacketMode: $cfg['user_packet_mode'],
                encoding: (string) $cfg['encoding'],
            ),
        };
    }

    /**
     * @return string[]
     */
    public function resolveCandidateDrivers(array $cfg): array
    {
        $driver = strtolower((string) ($cfg['driver'] ?? ''));

        if ($driver !== '' && $driver !== 'auto') {
            return [$driver];
        }

        // En modo 'auto', ordenar según el protocolo preferido + último driver exitoso en caché
        $preferredProtocol = strtoupper((string) ($cfg['protocol'] ?? 'TCP'));
        $defaultOrder = $preferredProtocol === 'UDP'
            ? ['universal_udp', 'rats_udp', 'universal_tcp']
            : ['universal_tcp', 'universal_udp', 'rats_udp'];

        $cached = Cache::get($this->autoCacheKey($cfg));
        if (is_string($cached) && $cached !== '') {
            $defaultOrder = array_values(array_unique(array_merge([$cached], $defaultOrder)));
        }

        return $defaultOrder;
    }

    private function normalizeConfig(array $cfg, string $key): array
    {
        $explicitDriver = $cfg['driver'] ?? null;

        // Compatibilidad hacia atrás: si BIOMETRIC_DRIVER no está definido en .env,
        // respetar ESTABLECIMIENTO_MASTER=true (auto con preferencia UDP / rats_udp) o false (zklibrary / auto)
        if (empty($explicitDriver)) {
            $explicitDriver = 'auto';
        }

        $protocol = strtoupper((string) ($cfg['protocol'] ?? 'UDP'));
        if (
            empty($cfg['driver'])
            && array_key_exists('establecimiento_master', $cfg)
            && $cfg['establecimiento_master'] === true
        ) {
            // En establecimientos master clásicos (uFace 800) priorizar UDP para cero latencia de fallback
            $protocol = 'UDP';
        }

        return [
            'key'                    => $key,
            'name'                   => (string) ($cfg['name'] ?? $key),
            'ip'                     => (string) ($cfg['ip'] ?? ''),
            'port'                   => (int) ($cfg['port'] ?? 4370),
            'driver'                 => strtolower((string) $explicitDriver),
            'protocol'               => $protocol,
            'comm_key'               => (int) ($cfg['comm_key'] ?? 0),
            'timeout'                => (int) ($cfg['timeout'] ?? 2),
            'data_timeout'           => (int) ($cfg['data_timeout'] ?? 15),
            'attendance_packet_mode' => $cfg['attendance_packet_mode'] ?? 'auto',
            'user_packet_mode'       => $cfg['user_packet_mode'] ?? 'auto',
            'encoding'               => (string) ($cfg['encoding'] ?? 'ISO-8859-1'),
        ];
    }

    private function autoCacheKey(array $cfg): string
    {
        return sprintf('biometric:driver:%s:%d', $cfg['ip'], $cfg['port']);
    }
}
