<?php

namespace App\Console;

use App\Console\Commands\AttendanceExport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        AttendanceExport::class,
    ];

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Sincronización matutina (sin limpieza por estar en ventana de entrada)
        $schedule->command(AttendanceExport::class)
            ->dailyAt('09:00')
            ->withoutOverlapping()
            ->runInBackground();

        // Sincronización vespertina fuera de hora punta (habilita limpieza preventiva lunes y viernes)
        $schedule->command(AttendanceExport::class)
            ->dailyAt('18:30')
            ->withoutOverlapping()
            ->runInBackground();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
