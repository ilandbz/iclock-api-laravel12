<?php

namespace Tests\Feature;

use App\Models\Marcacion;
use App\Services\Biometric\AttendanceSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdmsAndSyncFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_adms_handshake_returns_device_options(): void
    {
        $response = $this->get('/iclock/cdata?SN=CJT2204060001&options=all');

        $response->assertOk();
        $response->assertSee('GET OPTION FROM: CJT2204060001', false);
        $response->assertSee('Realtime=1', false);
    }

    public function test_adms_push_attlog_saves_deduplicates_and_marks_synced(): void
    {
        Storage::fake('marcaciones');
        config(['app.api_url' => 'https://asistencia.test']);

        Http::fake([
            'https://asistencia.test/api/guardar-marcaciones-lote' => Http::response(['insertadas' => 2], 200),
        ]);

        $body = "43584972\t2026-12-01 08:01:15\t0\t1\t0\t0\n"
              . "71234567\t2026-12-01 08:05:30\t0\t15\t0\t0\n"
              . "43584972\t2026-12-01 08:01:15\t0\t1\t0\t0\n"; // duplicada

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN=UF800PLUS001&table=ATTLOG&Stamp=999',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $this->assertSame('OK: 3', $response->getContent());

        // Solo deben guardarse 2 registros únicos
        $this->assertSame(2, Marcacion::count());
        $this->assertSame(2, Marcacion::whereNotNull('sincronizado_at')->count());
        $this->assertDatabaseHas('marcaciones', [
            'numero_documento' => '43584972',
            'serial'           => 'UF800PLUS001',
            'estado'           => 1,
            'tipo'             => 0,
        ]);

        Http::assertSentCount(1);
    }

    public function test_adms_rejects_unauthorized_serial_when_allowlist_configured(): void
    {
        config(['zkteco.adms.allowed_serials' => ['SERIAL_AUTORIZADO']]);

        $response = $this->get('/iclock/cdata?SN=SERIAL_INTRUSO&options=all');
        $response->assertStatus(403);
    }

    public function test_attlog_dat_format_matches_zkteco_usb_spec(): void
    {
        $service = app(AttendanceSyncService::class);
        $line = $service->formatearLineaAttlog('43584972', '2026-05-29 12:30:56', 255, 1);

        $this->assertSame(" 43584972\t2026-05-29 12:30:56\t1\t255\t1\t0", $line);
    }

    public function test_exportar_attlog_desde_bd_local_funciona_sin_biometrico(): void
    {
        Storage::fake('marcaciones');

        Marcacion::create([
            'numero_documento' => '43584972',
            'uid'              => 1,
            'fecha'            => '2026-05-29 12:30:56',
            'estado'           => 1,
            'tipo'             => 255,
            'serial'           => 'CJT123456',
            'ip'               => '192.168.2.253',
        ]);

        $response = $this->get('/api/biometrico/exportar-attlog?origen=local');

        $response->assertOk();
        $response->assertHeader('Content-Disposition', 'attachment; filename="CJT123456_attlog.dat"');
        $this->assertSame(" 43584972\t2026-05-29 12:30:56\t1\t255\t1\t0\r\n", $response->getContent());
    }
}
