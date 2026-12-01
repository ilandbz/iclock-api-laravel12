<?php

namespace Tests\Feature;

use App\Models\Marcacion;
use App\Services\Biometric\AttendanceSyncService;
use App\Services\Biometric\BiometricManager;
use App\Services\Biometric\Contracts\BiometricDriverInterface;
use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\DTO\DeviceInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class BiometricSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_attendances_syncs_only_once_without_duplicating_cloud_requests(): void
    {
        Storage::fake('marcaciones');
        config(['app.api_url' => 'https://asistencia.test']);

        Http::fake([
            'https://asistencia.test/api/guardar-marcaciones-lote' => Http::response(['insertadas' => 1], 200),
        ]);

        $driver = Mockery::mock(BiometricDriverInterface::class);
        $driver->shouldReceive('getAttendances')->once()->andReturn([
            new BiometricAttendance(uid: 1, userid: '43584972', state: 1, timestamp: '2026-12-01 08:10:00', type: 0),
            new BiometricAttendance(uid: 2, userid: '71234567', state: 15, timestamp: '2026-11-01 08:10:00', type: 0), // fuera de rango
        ]);
        $driver->shouldReceive('getSerialNumber')->once()->andReturn('UF800PLUS99');
        $driver->shouldReceive('getIp')->once()->andReturn('192.168.2.254');
        $driver->shouldReceive('getDriverName')->once()->andReturn('universal_tcp');
        $driver->shouldReceive('disconnect')->once();

        $manager = Mockery::mock(BiometricManager::class);
        $manager->shouldReceive('connect')->once()->andReturn($driver);

        $service = new AttendanceSyncService($manager);
        $inserted = $service->saveAttendances('2026-12-01', '2026-12-01');

        $this->assertSame(1, $inserted);
        $this->assertSame(1, Marcacion::count());
        $this->assertSame(1, Marcacion::whereNotNull('sincronizado_at')->count());
        $this->assertDatabaseHas('marcaciones', [
            'numero_documento' => '43584972',
            'serial'           => 'UF800PLUS99',
            'estado'           => 1,
            'tipo'             => 0,
        ]);

        // Un solo envío a la nube (eliminado el doble envío histórico)
        Http::assertSentCount(1);
    }

    public function test_delete_attendances_rescues_unsaved_punches_before_clearing(): void
    {
        Storage::fake('marcaciones');
        config(['app.api_url' => 'https://asistencia.test']);

        Http::fake([
            'https://asistencia.test/api/guardar-marcaciones-lote' => Http::response(['insertadas' => 1], 200),
        ]);

        $driver = Mockery::mock(BiometricDriverInterface::class);
        $driver->shouldReceive('getAttendances')->once()->andReturn([
            new BiometricAttendance(uid: 5, userid: '44556677', state: 1, timestamp: '2026-12-01 18:29:55', type: 1),
        ]);
        $driver->shouldReceive('getSerialNumber')->once()->andReturn('CJT999');
        $driver->shouldReceive('getIp')->once()->andReturn('192.168.2.253');
        $driver->shouldReceive('clearAttendance')->once()->andReturn(true);
        $driver->shouldReceive('disconnect')->once();

        $manager = Mockery::mock(BiometricManager::class);
        $manager->shouldReceive('connect')->once()->andReturn($driver);

        $service = new AttendanceSyncService($manager);
        $cleared = $service->deleteAttendances();

        $this->assertSame(1, $cleared);
        $this->assertDatabaseHas('marcaciones', [
            'numero_documento' => '44556677',
            'serial'           => 'CJT999',
        ]);
        Http::assertSentCount(1);
    }

    public function test_update_user_in_place_preserves_uid_and_updates_local_db(): void
    {
        Marcacion::create([
            'numero_documento' => '05532962',
            'uid'              => 10,
            'fecha'            => '2026-12-01 08:00:00',
            'estado'           => 1,
            'tipo'             => 0,
            'serial'           => 'CJT123',
            'ip'               => '192.168.2.253',
        ]);

        $driver = Mockery::mock(BiometricDriverInterface::class);
        $driver->shouldReceive('getUsers')->once()->andReturn([
            new BiometricUser(uid: 10, userid: '5532962', name: 'JUAN', role: 0, password: '123', cardno: 999),
        ]);
        $driver->shouldReceive('updateUserInPlace')
            ->once()
            ->with(10, '45532962', 'JUAN PEREZ', '123', 0, 999)
            ->andReturn(true);
        $driver->shouldReceive('disconnect')->once();

        $manager = Mockery::mock(BiometricManager::class);
        $manager->shouldReceive('getDeviceConfig')->once()->andReturn(['ip' => '192.168.2.253', 'port' => 4370]);
        $manager->shouldReceive('connect')->once()->andReturn($driver);

        $service = new AttendanceSyncService($manager);
        $res = $service->actualizarUsuarioBiometrico('5532962', '45532962', 'JUAN PEREZ', true);

        $this->assertSame(1, $res['ok']);
        $this->assertSame(1, $res['datos']['marcaciones_locales_actualizadas']);
        $this->assertDatabaseHas('marcaciones', ['numero_documento' => '45532962']);
    }

    public function test_get_version_includes_driver_and_protocol_fields(): void
    {
        $driver = Mockery::mock(BiometricDriverInterface::class);
        $driver->shouldReceive('getDeviceInfo')->once()->andReturn(new DeviceInfo(
            version: 'Ver 6.60',
            serialNumber: 'UF800PLUS1',
            deviceName: 'uFace800 Plus',
            ipAddress: '192.168.2.254',
            port: 4370,
            driver: 'universal_tcp',
            protocol: 'TCP'
        ));
        $driver->shouldReceive('disconnect')->once();

        $manager = Mockery::mock(BiometricManager::class);
        $manager->shouldReceive('getDeviceConfig')->once()->andReturn(['ip' => '192.168.2.254', 'port' => 4370]);
        $manager->shouldReceive('connect')->once()->andReturn($driver);

        $service = new AttendanceSyncService($manager);
        $res = $service->getVersion();

        $this->assertSame(1, $res['ok']);
        $this->assertSame('universal_tcp', $res['info']['driver']);
        $this->assertSame('TCP', $res['info']['protocol']);
    }
}
