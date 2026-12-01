<?php

namespace App\Http\Traits;

use App\Services\Biometric\AttendanceSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

/**
 * Capa de compatibilidad hacia atrás sobre el modelo Marcacion.
 * NO define __construct() ni abre sockets al instanciar el modelo Eloquent;
 * delega de forma diferida al servicio AttendanceSyncService.
 */
trait MarcacionTrait
{
    private function biometricSyncService(): AttendanceSyncService
    {
        return app(AttendanceSyncService::class);
    }

    public function getVersion(?string $deviceKey = null): JsonResponse
    {
        $res = $this->biometricSyncService()->getVersion($deviceKey);
        $status = $res['status'] ?? 200;
        unset($res['status']);

        return response()->json($res, $status);
    }

    public function getUsers(?string $deviceKey = null): array|false
    {
        $users = $this->biometricSyncService()->getUsers($deviceKey);
        if ($users === false) {
            return false;
        }

        return array_map(fn ($u) => $u->toArray(), $users);
    }

    public function getAttedances(?string $deviceKey = null): array|int
    {
        $attendances = $this->biometricSyncService()->getAttendances(true, $deviceKey);
        if ($attendances === false) {
            return 404;
        }

        return array_map(fn ($a) => $a->toArray(), $attendances);
    }

    public function getAttedancesByAsc(?string $deviceKey = null): array|int
    {
        $attendances = $this->biometricSyncService()->getAttendances(false, $deviceKey);
        if ($attendances === false) {
            return 404;
        }

        return array_map(fn ($a) => $a->toArray(), $attendances);
    }

    public function cantidadAttendances(?string $deviceKey = null): int
    {
        $attendances = $this->biometricSyncService()->getAttendances(false, $deviceKey);

        return is_array($attendances) ? count($attendances) : 0;
    }

    public function saveAttendancesByAsc(string $desde, string $hasta, ?string $deviceKey = null): int
    {
        return $this->biometricSyncService()->saveAttendances($desde, $hasta, $deviceKey);
    }

    public function deleteAttendances(?string $deviceKey = null): int
    {
        return $this->biometricSyncService()->deleteAttendances($deviceKey);
    }

    public function sincronizarLocalNube(string $desde, string $hasta, bool $forzarTodos = true): int
    {
        return $this->biometricSyncService()->sincronizarLocalNube($desde, $hasta, $forzarTodos);
    }

    public function formatearLineaAttlog($idUsuario, string $fechaHora, $colEstado = 255, $colVerificacion = 1): string
    {
        return $this->biometricSyncService()->formatearLineaAttlog($idUsuario, $fechaHora, $colEstado, $colVerificacion);
    }

    public function actualizarUsuarioBiometrico(
        string $idActual,
        string $idNuevo,
        ?string $nuevoNombre = null,
        bool $actualizarBdLocal = false,
        ?int $nuevoRol = null,
        ?string $deviceKey = null
    ): array {
        return $this->biometricSyncService()->actualizarUsuarioBiometrico(
            $idActual,
            $idNuevo,
            $nuevoNombre,
            $actualizarBdLocal,
            $nuevoRol,
            $deviceKey
        );
    }

    public function exportarAttlogDat(
        string $origen = 'biometrico',
        ?string $desde = null,
        ?string $hasta = null,
        ?string $serialPersonalizado = null,
        ?string $deviceKey = null
    ): array {
        return $this->biometricSyncService()->exportarAttlogDat(
            $origen,
            $desde,
            $hasta,
            $serialPersonalizado,
            $deviceKey
        );
    }

    public function getAllAttendacesApi(): array|false
    {
        return $this->biometricSyncService()->getAllAttendancesApi();
    }

    public function getVerificarDniPersonalApp(string $dni)
    {
        try {
            $ruta = rtrim((string) config('app.api_url'), '/') . '/api/attendances/verificar-dni';
            $response = Http::timeout(10)->get($ruta, ['dni' => $dni]);

            if ($response->successful()) {
                return $response->json();
            }
        } catch (\Throwable) {
        }

        return null;
    }
}
