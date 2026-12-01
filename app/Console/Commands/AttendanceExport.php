<?php

namespace App\Console\Commands;

use App\Services\Biometric\AttendanceSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AttendanceExport extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:export {--device= : Clave específica del dispositivo en config/zkteco.php} {--days=6 : Cantidad de días hacia atrás a sincronizar}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Exportar marcaciones del reloj biométrico (soporta uno o múltiples dispositivos)';

    public function __construct(
        private readonly AttendanceSyncService $syncService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '2048M');

        // Evitar ejecuciones simultáneas desde el Programador de Tareas o cron
        $lockKey = 'biometric:attendance-export:' . ($this->option('device') ?: 'all');
        $lock = Cache::lock($lockKey, 300);

        if (!$lock->get()) {
            $this->warn('Ya hay una exportación en curso. Se omite esta ejecución para evitar colisiones.');
            Log::info("attendance:export omitido por bloqueo activo ({$lockKey}).");
            return self::SUCCESS;
        }

        $startTime = microtime(true);

        try {
            $this->info('Iniciando exportación de marcaciones...');
            Log::info('Iniciando exportación de marcaciones...');

            $days = max(0, (int) $this->option('days'));
            $fechahasta = Carbon::today()->toDateString();
            $fechadesde = Carbon::today()->subDays($days)->toDateString();

            $hoy = Carbon::now();
            $esLunes = $hoy->isMonday();
            $esViernes = $hoy->isFriday();
            // Evitar borrar la memoria del reloj en horas punta de entrada (07:00-09:59) o refrigerio (12:00-14:59)
            $esHoraPunta = in_array($hoy->hour, [7, 8, 9, 12, 13, 14], true);

            $deviceOption = $this->option('device');
            $devices = $deviceOption
                ? [$deviceOption => $this->syncService->getDeviceConfig($deviceOption)]
                : $this->syncService->getConfiguredDevices();

            if (empty($devices)) {
                $this->warn('No hay dispositivos biométricos configurados.');
                return self::SUCCESS;
            }

            foreach ($devices as $key => $cfg) {
                try {
                    $tDev = microtime(true);
                    $this->line("Procesando dispositivo [{$key}] ({$cfg['ip']}:{$cfg['port']})...");
                    $nuevas = $this->syncService->saveAttendances($fechadesde, $fechahasta, $key);

                    if ($nuevas === -1) {
                        $this->warn("Sin conexión con el dispositivo [{$key}] ({$cfg['ip']}:{$cfg['port']}).");
                        continue;
                    }

                    $elapsed = round(microtime(true) - $tDev, 2);
                    $this->info("Dispositivo [{$key}]: {$nuevas} nuevas marcaciones procesadas en {$elapsed}s.");

                    if (($esLunes || $esViernes) && !$esHoraPunta && $nuevas > 30) {
                        $eliminadas = $this->syncService->deleteAttendances($key);
                        Log::info("Limpieza preventiva ejecutada en horario seguro ({$hoy->format('H:i')}) [{$key}]: {$eliminadas} registros limpiados del reloj.");
                    }
                } catch (\Throwable $e) {
                    Log::warning("Error en attendance:export [{$key}]: " . $e->getMessage());
                    $this->error("Error en [{$key}]: " . $e->getMessage());
                }
            }

            $totalElapsed = round(microtime(true) - $startTime, 2);
            Log::info("Comando attendance:export finalizado en {$totalElapsed}s");

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
