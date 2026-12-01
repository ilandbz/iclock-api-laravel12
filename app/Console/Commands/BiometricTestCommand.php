<?php

namespace App\Console\Commands;

use App\Services\Biometric\BiometricManager;
use Illuminate\Console\Command;

class BiometricTestCommand extends Command
{
    protected $signature = 'biometric:test
        {--device= : Clave del dispositivo en config/zkteco.php}
        {--driver= : Probar un driver específico (auto, universal_tcp, universal_udp, rats_udp, zklibrary_tcp, zklibrary_udp)}';

    protected $description = 'Diagnostica conectividad y detecta el driver óptimo para el reloj biométrico ZKTeco';

    public function __construct(
        private readonly BiometricManager $manager
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $cfg = $this->manager->getDeviceConfig($this->option('device'));
        if ($driverOpt = $this->option('driver')) {
            $cfg['driver'] = strtolower((string) $driverOpt);
        }

        if (empty($cfg['ip'])) {
            $this->error('BIOMETRIC_IP no está configurado en .env.');
            return self::FAILURE;
        }

        $this->info("Diagnóstico ZKTeco -> {$cfg['ip']}:{$cfg['port']} (driver={$cfg['driver']}, comm_key={$cfg['comm_key']})");

        $candidates = $this->manager->resolveCandidateDrivers($cfg);
        $this->line('Drivers a evaluar: ' . implode(' -> ', $candidates));

        foreach ($candidates as $driverType) {
            $this->output->write("  Probando [{$driverType}]... ");
            $driver = $this->manager->makeDriver($driverType, $cfg);

            $t0 = microtime(true);
            $connected = $driver->connect($cfg['timeout']);
            $ms = round((microtime(true) - $t0) * 1000);

            if (!$connected) {
                $this->line("<fg=red>FALLÓ</> ({$ms} ms)");
                continue;
            }

            $this->line("<fg=green>OK</> ({$ms} ms)");

            try {
                $info = $driver->getDeviceInfo();
                $users = $driver->getUsers();
                $attendances = $driver->getAttendances();
                $driver->disconnect();

                $this->newLine();
                $this->table(
                    ['Campo', 'Valor'],
                    [
                        ['Driver activo', $info->driver],
                        ['Protocolo', $info->protocol],
                        ['Modelo / Nombre', $info->deviceName ?: 'No reportado'],
                        ['Número de Serie', $info->serialNumber],
                        ['Firmware', $info->version ?: 'No reportado'],
                        ['Plataforma', $info->platform ?: 'No reportado'],
                        ['Hora del Reloj', $info->currentTime ?: 'No reportado'],
                        ['Usuarios leídos', (string) count($users)],
                        ['Marcaciones en memoria', (string) count($attendances)],
                    ]
                );

                $this->info("Sugerencia para .env en este establecimiento:");
                $this->line("  BIOMETRIC_DRIVER={$info->driver}");
                $this->line("  BIOMETRIC_PROTOCOL={$info->protocol}");

                return self::SUCCESS;
            } catch (\Throwable $e) {
                $driver->disconnect();
                $this->error("Conectó pero falló al leer datos: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->error('Ningún driver logró conectarse. Verifique IP, puerto 4370, firewall o BIOMETRIC_COMM_KEY.');

        return self::FAILURE;
    }
}
