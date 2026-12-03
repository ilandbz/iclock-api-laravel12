<?php

namespace App\Services\Biometric;

use App\Models\Marcacion;
use App\Services\Biometric\DTO\BiometricAttendance;
use App\Services\Biometric\DTO\BiometricUser;
use App\Services\Biometric\Protocol\ZKTecoProtocol;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Servicio centralizado de sincronización, respaldo .dat y administración biométrica.
 * Desacoplado completamente del modelo Eloquent Marcacion (cero creación de sockets al consultar BD).
 */
class AttendanceSyncService
{
    private ?bool $hasSincronizadoColumn = null;

    public function __construct(
        private readonly BiometricManager $manager
    ) {
    }

    public function getDeviceConfig(?string $deviceKey = null): array
    {
        return $this->manager->getDeviceConfig($deviceKey);
    }

    public function getConfiguredDevices(): array
    {
        return $this->manager->getConfiguredDevices();
    }

    /**
     * Consulta la información técnica del reloj biométrico.
     */
    public function getVersion(?string $deviceKey = null): array
    {
        $cfg = $this->manager->getDeviceConfig($deviceKey);
        $driver = $this->manager->connect($deviceKey);

        if ($driver === null) {
            return [
                'ok'        => 0,
                'conectado' => false,
                'status'    => 503,
                'ip'        => $cfg['ip'],
                'port'      => $cfg['port'],
                'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).",
            ];
        }

        try {
            $info = $driver->getDeviceInfo()->toArray();
            $driver->disconnect();

            return [
                'ok'        => 1,
                'conectado' => true,
                'status'    => 200,
                'mensaje'   => 'Información general del dispositivo obtenida correctamente.',
                'info'      => $info,
            ];
        } catch (\Throwable $e) {
            $driver->disconnect();

            return [
                'ok'        => 0,
                'conectado' => false,
                'status'    => 500,
                'ip'        => $cfg['ip'],
                'port'      => $cfg['port'],
                'mensaje'   => 'Error al obtener información del dispositivo: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * @return BiometricUser[]|false
     */
    public function getUsers(?string $deviceKey = null): array|false
    {
        $driver = $this->manager->connect($deviceKey);
        if ($driver === null) {
            return false;
        }

        try {
            $users = $driver->getUsers();
            $driver->disconnect();
            return $users;
        } catch (\Throwable $e) {
            $driver->disconnect();
            Log::error('Error al leer usuarios del biométrico: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @return BiometricAttendance[]|false
     */
    public function getAttendances(bool $reverse = true, ?string $deviceKey = null): array|false
    {
        set_time_limit(0);
        $driver = $this->manager->connect($deviceKey);
        if ($driver === null) {
            return false;
        }

        try {
            $attendances = $driver->getAttendances();
            $driver->disconnect();

            return $reverse ? array_reverse($attendances) : $attendances;
        } catch (\Throwable $e) {
            $driver->disconnect();
            Log::error('Error al leer marcaciones del biométrico: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Descarga marcaciones del reloj por rango de fechas, guarda en BD local,
     * genera respaldo .dat y sincroniza hacia la nube sin duplicar envíos.
     *
     * @return int Cantidad de registros nuevos insertados, o -1 si no hay conexión.
     */
    public function saveAttendances(string $desde, string $hasta, ?string $deviceKey = null): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '2048M');

        $desdeDt = Carbon::parse($desde)->startOfDay();
        $hastaDt = Carbon::parse($hasta)->endOfDay();

        $t0 = microtime(true);
        $driver = $this->manager->connect($deviceKey);
        if ($driver === null) {
            return -1;
        }

        try {
            $attendances = array_reverse($driver->getAttendances());
            $serial = $driver->getSerialNumber();
            $ip = $driver->getIp();
            $driverName = $driver->getDriverName();
            $driver->disconnect();
        } catch (\Throwable $e) {
            $driver->disconnect();
            Log::error('Error leyendo marcaciones del biométrico: ' . $e->getMessage());
            return -1;
        }

        $tiempoLecturaMs = (int) round((microtime(true) - $t0) * 1000);
        $tDb = microtime(true);

        $insertadas = 0;
        $lineas = [];

        if (!empty($attendances)) {
            // Filtrar primero en memoria las marcaciones del rango solicitado
            $candidatas = [];
            foreach ($attendances as $att) {
                if ($att->userid === '' || $att->timestamp === '') {
                    continue;
                }
                try {
                    $ts = Carbon::parse($att->timestamp);
                } catch (\Throwable) {
                    continue;
                }
                if (!$ts->betweenIncluded($desdeDt, $hastaDt)) {
                    continue;
                }

                $numeroDocumento = str_pad($att->userid, 8, '0', STR_PAD_LEFT);
                $fechaStr = $ts->toDateTimeString();
                $clave = "{$numeroDocumento}|{$fechaStr}";

                if (!isset($candidatas[$clave])) {
                    $candidatas[$clave] = [
                        'numero_documento' => $numeroDocumento,
                        'userid_raw'       => $att->userid,
                        'uid'              => $att->uid,
                        'estado'           => $att->state,
                        'tipo'             => $att->type,
                        'fecha'            => $fechaStr,
                        'serial'           => $serial,
                        'ip'               => $ip,
                    ];
                }
            }

            if (!empty($candidatas)) {
                // Una sola consulta para detectar duplicados existentes en el rango (en vez de N firstOrCreate)
                $existentes = DB::table('marcaciones')
                    ->whereBetween('fecha', [$desdeDt->toDateTimeString(), $hastaDt->toDateTimeString()])
                    ->get(['numero_documento', 'fecha'])
                    ->mapWithKeys(fn ($row) => ["{$row->numero_documento}|{$row->fecha}" => true])
                    ->all();

                $ahora = now();
                $nuevasFilas = [];

                foreach ($candidatas as $clave => $item) {
                    if (isset($existentes[$clave])) {
                        continue;
                    }

                    $nuevasFilas[] = [
                        'numero_documento' => $item['numero_documento'],
                        'uid'              => $item['uid'],
                        'fecha'            => $item['fecha'],
                        'estado'           => $item['estado'],
                        'tipo'             => $item['tipo'],
                        'serial'           => $item['serial'],
                        'ip'               => $item['ip'],
                        'created_at'       => $ahora,
                        'updated_at'       => $ahora,
                    ];

                    $lineas[] = $this->formatearLineaAttlog(
                        $item['userid_raw'],
                        $item['fecha'],
                        $item['tipo'],
                        $item['estado']
                    );
                }

                if (!empty($nuevasFilas)) {
                    foreach (array_chunk($nuevasFilas, 500) as $chunkInsert) {
                        DB::table('marcaciones')->insert($chunkInsert);
                    }
                    $insertadas = count($nuevasFilas);
                }
            }

            if (!empty($lineas)) {
                $nombre = "{$serial}_attlog_" . now()->format('Ymd_His') . '.dat';
                Storage::disk('marcaciones')->put($nombre, implode("\r\n", $lineas) . "\r\n");
            }

            $tiempoBdMs = (int) round((microtime(true) - $tDb) * 1000);

            Log::info('Marcaciones procesadas', [
                'driver'            => $driverName,
                'serial'            => $serial,
                'total_leidas'      => count($attendances),
                'nuevas_insertadas' => $insertadas,
                'archivo'           => $nombre ?? 'no generado',
                'lectura_ms'        => $tiempoLecturaMs,
                'bd_ms'             => $tiempoBdMs,
            ]);
        }

        // Sincronizar hacia la nube una sola vez (solo pendientes si existe sincronizado_at)
        try {
            $this->sincronizarLocalNube($desdeDt->toDateString(), $hastaDt->toDateString(), false);
        } catch (\Throwable $e) {
            Log::error('Excepción en sincronizarLocalNube: ' . $e->getMessage());
        }

        return $insertadas;
    }

    /**
     * Sincroniza marcaciones desde MySQL local hacia el servidor central en lotes de 1,000.
     * Usa toBase() para cero overhead de hidratación de modelos.
     */
    public function sincronizarLocalNube(string $desde, string $hasta, bool $forzarTodos = true): int
    {
        $apiUrl = config('app.api_url');
        if (empty($apiUrl)) {
            return 0;
        }

        $query = DB::table('marcaciones')
            ->whereBetween('fecha', ["{$desde} 00:00:00", "{$hasta} 23:59:59"])
            ->whereNotNull('numero_documento')
            ->orderBy('id');

        $soportaSincronizado = $this->hasSincronizadoAtColumn();
        if ($soportaSincronizado && !$forzarTodos) {
            $query->whereNull('sincronizado_at');
        }

        $marcaciones = $query->get(['id', 'numero_documento', 'uid', 'estado', 'fecha', 'tipo', 'serial', 'ip']);
        if ($marcaciones->isEmpty()) {
            return 0;
        }

        $rutaLote = rtrim($apiUrl, '/') . '/api/guardar-marcaciones-lote';
        $insertadasTotal = 0;

        foreach ($marcaciones->chunk(1000) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $payload = [
                'marcaciones' => $chunk->map(fn ($m) => [
                    'dni'    => $m->numero_documento,
                    'uid'    => $m->uid,
                    'estado' => $m->estado,
                    'fecha'  => $m->fecha,
                    'tipo'   => $m->tipo,
                    'serial' => $m->serial,
                    'ip'     => $m->ip,
                ])->values()->all(),
            ];

            try {
                $response = Http::timeout(120)->retry(3, 1000)->post($rutaLote, $payload);

                if ($response->successful()) {
                    $insertadasTotal += (int) $response->json('insertadas', 0);

                    if ($soportaSincronizado && !empty($ids)) {
                        DB::table('marcaciones')
                            ->whereIn('id', $ids)
                            ->update(['sincronizado_at' => now()]);
                    }
                } else {
                    Log::error('Error sync marcaciones', [
                        'status' => $response->status(),
                        'body'   => $response->body(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Excepción al enviar lote de marcaciones: ' . $e->getMessage());
            }
        }

        return $insertadasTotal;
    }

    /**
     * Rescata cualquier marcación de último segundo antes de limpiar la memoria del biométrico.
     *
     * @return int Cantidad de registros en memoria eliminados, o -1 si no hay conexión.
     */
    public function deleteAttendances(?string $deviceKey = null): int
    {
        $driver = $this->manager->connect($deviceKey);
        if ($driver === null) {
            return -1;
        }

        try {
            $attendances = $driver->getAttendances();
            $registros = count($attendances);
            $serial = $driver->getSerialNumber();
            $ip = $driver->getIp();

            $lineasRescate = [];
            $idsRescatados = [];
            $payloadRescate = [];

            foreach ($attendances as $att) {
                if ($att->userid === '' || $att->timestamp === '') {
                    continue;
                }

                $ts = Carbon::parse($att->timestamp);
                $numeroDocumento = str_pad($att->userid, 8, '0', STR_PAD_LEFT);

                $marcacion = Marcacion::firstOrCreate(
                    [
                        'numero_documento' => $numeroDocumento,
                        'fecha'            => $ts->toDateTimeString(),
                    ],
                    [
                        'uid'    => $att->uid,
                        'estado' => $att->state,
                        'tipo'   => $att->type,
                        'serial' => $serial,
                        'ip'     => $ip,
                    ]
                );

                if ($marcacion->wasRecentlyCreated) {
                    $idsRescatados[] = $marcacion->id;
                    $lineasRescate[] = $this->formatearLineaAttlog(
                        $att->userid,
                        $ts->format('Y-m-d H:i:s'),
                        $marcacion->tipo,
                        $marcacion->estado
                    );
                    $payloadRescate[] = [
                        'dni'    => $numeroDocumento,
                        'uid'    => $marcacion->uid,
                        'estado' => $marcacion->estado,
                        'fecha'  => $marcacion->fecha,
                        'tipo'   => $marcacion->tipo,
                        'serial' => $marcacion->serial,
                        'ip'     => $marcacion->ip,
                    ];
                }
            }

            // Limpiar memoria en la misma sesión activa inmediatamente después de la lectura
            $driver->clearAttendance();
            $driver->disconnect();

            if (!empty($lineasRescate)) {
                $nombre = "{$serial}_attlog_rescate_" . now()->format('Ymd_His') . '.dat';
                Storage::disk('marcaciones')->put($nombre, implode("\r\n", $lineasRescate) . "\r\n");
                Log::info('Marcaciones rescatadas justo antes de clearAttendance', [
                    'rescatadas' => count($lineasRescate),
                    'archivo'    => $nombre,
                ]);
            }

            if (!empty($payloadRescate) && !empty(config('app.api_url'))) {
                $ruta = rtrim(config('app.api_url'), '/') . '/api/guardar-marcaciones-lote';
                $soportaSincronizado = $this->hasSincronizadoAtColumn();

                foreach (array_chunk($payloadRescate, 1000) as $idx => $chunkPayload) {
                    try {
                        $resp = Http::timeout(120)->retry(3, 1000)->post($ruta, ['marcaciones' => $chunkPayload]);
                        if ($resp->successful() && $soportaSincronizado) {
                            $chunkIds = array_slice($idsRescatados, $idx * 1000, 1000);
                            if (!empty($chunkIds)) {
                                DB::table('marcaciones')->whereIn('id', $chunkIds)->update(['sincronizado_at' => now()]);
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::error('Excepción al sincronizar marcaciones rescatadas: ' . $e->getMessage());
                    }
                }
            }

            return $registros;
        } catch (\Throwable $e) {
            $driver->disconnect();
            Log::error('Error en deleteAttendances: ' . $e->getMessage());
            return -1;
        }
    }

    /**
     * Crea un nuevo usuario en el dispositivo biométrico asignando automáticamente
     * un UID interno libre (1..65535) y validando que el UserID/DNI no esté duplicado.
     * Compatible con todos los modelos ZKTeco (72 y 28 bytes, TCP/UDP, Comm Key).
     */
    public function crearUsuarioBiometrico(
        string $userid,
        string $nombre,
        int $rol = 0,
        string $password = '',
        int $cardno = 0,
        ?int $uidPersonalizado = null,
        ?string $deviceKey = null
    ): array {
        $useridLimpio = trim($userid);
        $nombreLimpio = trim($nombre);
        $passwordLimpia = trim($password);

        $cfg = $this->manager->getDeviceConfig($deviceKey);
        $driver = $this->manager->connect($deviceKey);

        if ($driver === null) {
            return [
                'ok'        => 0,
                'conectado' => false,
                'status'    => 503,
                'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).",
            ];
        }

        try {
            // Leer usuarios primero: autodetecta formato del reloj (72 vs 28 bytes) y previene duplicados/colisiones de UID
            $usuarios = $driver->getUsers();

            $uidsOcupados = [];
            $maxUid = 0;

            foreach ($usuarios as $u) {
                if (trim($u->userid) === $useridLimpio) {
                    $driver->disconnect();
                    return [
                        'ok'        => 0,
                        'conectado' => true,
                        'status'    => 409,
                        'mensaje'   => "El ID/DNI '{$useridLimpio}' ya existe en el biométrico (UID: {$u->uid}, Nombre: {$u->name}). Si desea modificarlo, use la opción de actualizar usuario.",
                    ];
                }

                if ($u->uid > 0) {
                    $uidsOcupados[$u->uid] = true;
                    if ($u->uid > $maxUid) {
                        $maxUid = $u->uid;
                    }
                }
            }

            if ($uidPersonalizado !== null) {
                if ($uidPersonalizado <= 0 || $uidPersonalizado > ZKTecoProtocol::USHRT_MAX) {
                    $driver->disconnect();
                    return [
                        'ok'        => 0,
                        'conectado' => true,
                        'status'    => 422,
                        'mensaje'   => 'El UID interno debe estar entre 1 y ' . ZKTecoProtocol::USHRT_MAX . '.',
                    ];
                }

                if (isset($uidsOcupados[$uidPersonalizado])) {
                    $driver->disconnect();
                    return [
                        'ok'        => 0,
                        'conectado' => true,
                        'status'    => 409,
                        'mensaje'   => "El UID interno {$uidPersonalizado} ya está ocupado por otro usuario en el biométrico.",
                    ];
                }

                $uidAsignado = $uidPersonalizado;
            } else {
                $uidAsignado = $this->resolverSiguienteUidLibre($uidsOcupados, $maxUid);
                if ($uidAsignado === null) {
                    $driver->disconnect();
                    return [
                        'ok'        => 0,
                        'conectado' => true,
                        'status'    => 409,
                        'mensaje'   => 'No hay UIDs internos disponibles en el dispositivo biométrico.',
                    ];
                }
            }

            $ok = $driver->createUser(
                uid: $uidAsignado,
                userid: $useridLimpio,
                name: $nombreLimpio,
                password: $passwordLimpia,
                role: $rol,
                cardno: $cardno
            );

            $driverName = $driver->getDriverName();
            $protocol = $driver->getProtocol();
            $driver->disconnect();

            if (!$ok) {
                return [
                    'ok'        => 0,
                    'conectado' => true,
                    'status'    => 500,
                    'mensaje'   => 'El biométrico rechazó el comando de creación del usuario.',
                ];
            }

            Log::info('Usuario creado en el dispositivo biométrico', [
                'uid'      => $uidAsignado,
                'userid'   => $useridLimpio,
                'nombre'   => $nombreLimpio,
                'rol'      => $rol,
                'cardno'   => $cardno,
                'driver'   => $driverName,
                'protocol' => $protocol,
                'ip'       => $cfg['ip'],
            ]);

            return [
                'ok'        => 1,
                'conectado' => true,
                'status'    => 201,
                'mensaje'   => 'Usuario creado correctamente en el dispositivo biométrico.',
                'datos'     => [
                    'uid'      => $uidAsignado,
                    'id'       => $useridLimpio,
                    'nombre'   => $nombreLimpio,
                    'rol'      => $rol,
                    'cardno'   => $cardno,
                    'driver'   => $driverName,
                    'protocol' => $protocol,
                ],
            ];
        } catch (\Throwable $e) {
            $driver->disconnect();

            Log::error('Error en crearUsuarioBiometrico', [
                'userid' => $useridLimpio,
                'nombre' => $nombreLimpio,
                'error'  => $e->getMessage(),
            ]);

            return [
                'ok'        => 0,
                'conectado' => true,
                'status'    => 500,
                'mensaje'   => 'Error al crear el usuario: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Calcula el siguiente UID interno libre (1..65535) evitando sobrescribir usuarios existentes.
     *
     * @param array<int, bool> $uidsOcupados
     */
    private function resolverSiguienteUidLibre(array $uidsOcupados, int $maxUid): ?int
    {
        if ($maxUid < ZKTecoProtocol::USHRT_MAX) {
            $candidato = $maxUid + 1;
            if (!isset($uidsOcupados[$candidato])) {
                return $candidato;
            }
        }

        for ($i = 1; $i <= ZKTecoProtocol::USHRT_MAX; $i++) {
            if (!isset($uidsOcupados[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Modifica el userid (DNI) y/o nombre de un usuario in-place sobre su mismo UID
     * preservando huellas dactilares y plantillas faciales.
     */
    public function actualizarUsuarioBiometrico(
        string $idActual,
        string $idNuevo,
        ?string $nuevoNombre = null,
        bool $actualizarBdLocal = false,
        ?int $nuevoRol = null,
        ?string $deviceKey = null
    ): array {
        $cfg = $this->manager->getDeviceConfig($deviceKey);
        $driver = $this->manager->connect($deviceKey);

        if ($driver === null) {
            return [
                'ok'        => 0,
                'conectado' => false,
                'status'    => 503,
                'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).",
            ];
        }

        try {
            $usuarios = $driver->getUsers();

            /** @var BiometricUser|null $usuarioOriginal */
            $usuarioOriginal = null;
            foreach ($usuarios as $u) {
                if (trim($u->userid) === trim($idActual)) {
                    $usuarioOriginal = $u;
                    break;
                }
            }

            if ($usuarioOriginal === null || $usuarioOriginal->uid <= 0) {
                $driver->disconnect();
                return [
                    'ok'        => 0,
                    'conectado' => true,
                    'status'    => 404,
                    'mensaje'   => "El usuario con ID '{$idActual}' no existe en el biométrico.",
                ];
            }

            // Verificar que el nuevo ID no pertenezca a otro UID
            if (trim($idNuevo) !== trim($idActual)) {
                foreach ($usuarios as $u) {
                    if (trim($u->userid) === trim($idNuevo) && $u->uid !== $usuarioOriginal->uid) {
                        $driver->disconnect();
                        return [
                            'ok'        => 0,
                            'conectado' => true,
                            'status'    => 409,
                            'mensaje'   => "El nuevo ID '{$idNuevo}' ya está ocupado por otro usuario en el biométrico (UID: {$u->uid}).",
                        ];
                    }
                }
            }

            $nombreFinal = ($nuevoNombre !== null && trim($nuevoNombre) !== '')
                ? trim($nuevoNombre)
                : $usuarioOriginal->name;
            $rolFinal = $nuevoRol !== null ? $nuevoRol : $usuarioOriginal->role;

            $ok = $driver->updateUserInPlace(
                uid: $usuarioOriginal->uid,
                userid: trim($idNuevo),
                name: $nombreFinal,
                password: $usuarioOriginal->password,
                role: $rolFinal,
                cardno: $usuarioOriginal->cardno
            );

            $driver->disconnect();

            if (!$ok) {
                return [
                    'ok'        => 0,
                    'conectado' => true,
                    'status'    => 500,
                    'mensaje'   => 'El biométrico rechazó el comando de actualización del usuario.',
                ];
            }

            $registrosLocalesActualizados = 0;
            if ($actualizarBdLocal && trim($idNuevo) !== trim($idActual)) {
                $docAnteriorPadded = str_pad(trim($idActual), 8, '0', STR_PAD_LEFT);
                $docNuevoPadded = str_pad(trim($idNuevo), 8, '0', STR_PAD_LEFT);

                $registrosLocalesActualizados = DB::table('marcaciones')
                    ->whereIn('numero_documento', [trim($idActual), $docAnteriorPadded])
                    ->update(['numero_documento' => $docNuevoPadded]);
            }

            return [
                'ok'        => 1,
                'conectado' => true,
                'status'    => 200,
                'mensaje'   => 'Usuario actualizado correctamente en el dispositivo biométrico.',
                'datos'     => [
                    'uid'                              => $usuarioOriginal->uid,
                    'id_anterior'                      => $idActual,
                    'id_nuevo'                         => $idNuevo,
                    'nombre_anterior'                  => $usuarioOriginal->name,
                    'nombre_nuevo'                     => $nombreFinal,
                    'rol'                              => $rolFinal,
                    'marcaciones_locales_actualizadas' => $registrosLocalesActualizados,
                ],
            ];
        } catch (\Throwable $e) {
            $driver->disconnect();

            Log::error('Error en actualizarUsuarioBiometrico', [
                'id_actual' => $idActual,
                'id_nuevo'  => $idNuevo,
                'error'     => $e->getMessage(),
            ]);

            return [
                'ok'        => 0,
                'conectado' => true,
                'status'    => 500,
                'mensaje'   => 'Error al actualizar el usuario: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Genera el contenido y nombre de archivo {SERIAL}_attlog.dat en el formato nativo ZKTeco.
     */
    public function exportarAttlogDat(
        string $origen = 'biometrico',
        ?string $desde = null,
        ?string $hasta = null,
        ?string $serialPersonalizado = null,
        ?string $deviceKey = null
    ): array {
        set_time_limit(0);
        ini_set('memory_limit', '2048M');

        $fechaDesde = !empty($desde) ? Carbon::parse($desde)->startOfDay() : null;
        $fechaHasta = !empty($hasta) ? Carbon::parse($hasta)->endOfDay() : null;
        $lineas = [];

        if ($origen === 'biometrico') {
            $cfg = $this->manager->getDeviceConfig($deviceKey);
            $driver = $this->manager->connect($deviceKey);

            if ($driver === null) {
                return [
                    'ok'        => 0,
                    'conectado' => false,
                    'status'    => 503,
                    'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}). Puede exportar usando el origen \"Base de Datos Local\".",
                ];
            }

            $serialDetectado = $driver->getSerialNumber();
            $attendances = $driver->getAttendances();
            $driver->disconnect();

            $serial = !empty($serialPersonalizado) ? trim($serialPersonalizado) : $serialDetectado;

            foreach ($attendances as $att) {
                if ($att->timestamp === '') {
                    continue;
                }

                $ts = Carbon::parse($att->timestamp);
                if ($fechaDesde && $ts->lt($fechaDesde)) {
                    continue;
                }
                if ($fechaHasta && $ts->gt($fechaHasta)) {
                    continue;
                }

                $lineas[] = $this->formatearLineaAttlog(
                    $att->userid,
                    $ts->format('Y-m-d H:i:s'),
                    $att->type,
                    $att->state
                );
            }
        } else {
            $query = DB::table('marcaciones')
                ->whereNotNull('numero_documento')
                ->orderBy('fecha', 'asc');

            if ($fechaDesde) {
                $query->where('fecha', '>=', $fechaDesde->toDateTimeString());
            }
            if ($fechaHasta) {
                $query->where('fecha', '<=', $fechaHasta->toDateTimeString());
            }

            $registros = $query->get(['numero_documento', 'fecha', 'estado', 'tipo', 'serial']);

            $serialPrimeraFila = $registros->first()->serial ?? null;
            $serial = !empty($serialPersonalizado)
                ? trim($serialPersonalizado)
                : (!empty($serialPrimeraFila) ? trim((string) $serialPrimeraFila) : 'BIOMETRICO');

            foreach ($registros as $m) {
                $lineas[] = $this->formatearLineaAttlog(
                    $m->numero_documento,
                    substr((string) $m->fecha, 0, 19),
                    255,
                    $m->estado ?? 1
                );
            }
        }

        $contenido = !empty($lineas) ? implode("\r\n", $lineas) . "\r\n" : '';
        $filename = "{$serial}_attlog.dat";

        if (!empty($lineas)) {
            try {
                Storage::disk('marcaciones')->put($filename, $contenido);
            } catch (\Throwable $e) {
                Log::warning('No se pudo guardar copia en disco marcaciones: ' . $e->getMessage());
            }
        }

        return [
            'ok'        => 1,
            'conectado' => true,
            'status'    => 200,
            'filename'  => $filename,
            'serial'    => $serial,
            'total'     => count($lineas),
            'contenido' => $contenido,
        ];
    }

    /**
     * Persiste marcaciones recibidas por protocolo ADMS/PUSH (HTTP /iclock/cdata)
     * con deduplicación, respaldo .dat y sincronización opcional inmediata a la nube.
     *
     * @param array<int, array{userid: string, timestamp: string, status: int, verify: int}> $punches
     * @return array{recibidas: int, insertadas: int}
     */
    public function saveAdmsPunches(string $serial, string $ip, array $punches, bool $syncToCloud = true): array
    {
        $insertadas = 0;
        $lineas = [];
        $payload = [];
        $ids = [];

        foreach ($punches as $punch) {
            try {
                $ts = Carbon::parse($punch['timestamp']);
            } catch (\Throwable) {
                continue;
            }

            $userid = trim((string) $punch['userid']);
            if ($userid === '') {
                continue;
            }

            $numeroDocumento = str_pad($userid, 8, '0', STR_PAD_LEFT);
            $marcacion = Marcacion::firstOrCreate(
                [
                    'numero_documento' => $numeroDocumento,
                    'fecha'            => $ts->toDateTimeString(),
                ],
                [
                    'uid'    => (int) preg_replace('/\D+/', '', $userid) ?: 0,
                    'estado' => (int) ($punch['verify'] ?? 1),
                    'tipo'   => (int) ($punch['status'] ?? 0),
                    'serial' => $serial,
                    'ip'     => $ip,
                ]
            );

            if ($marcacion->wasRecentlyCreated) {
                $insertadas++;
                $ids[] = $marcacion->id;
                $lineas[] = $this->formatearLineaAttlog(
                    $userid,
                    $ts->format('Y-m-d H:i:s'),
                    $marcacion->tipo,
                    $marcacion->estado
                );
                $payload[] = [
                    'dni'    => $numeroDocumento,
                    'uid'    => $marcacion->uid,
                    'estado' => $marcacion->estado,
                    'fecha'  => $marcacion->fecha,
                    'tipo'   => $marcacion->tipo,
                    'serial' => $marcacion->serial,
                    'ip'     => $marcacion->ip,
                ];
            }
        }

        if (!empty($lineas)) {
            $nombre = "{$serial}_adms_" . now()->format('Ymd_His') . '.dat';
            Storage::disk('marcaciones')->put($nombre, implode("\r\n", $lineas) . "\r\n");
        }

        if ($syncToCloud && !empty($payload) && !empty(config('app.api_url'))) {
            $ruta = rtrim(config('app.api_url'), '/') . '/api/guardar-marcaciones-lote';
            $soportaSincronizado = $this->hasSincronizadoAtColumn();

            foreach (array_chunk($payload, 1000) as $idx => $chunk) {
                try {
                    $resp = Http::timeout(30)->retry(2, 500)->post($ruta, ['marcaciones' => $chunk]);
                    if ($resp->successful() && $soportaSincronizado) {
                        $chunkIds = array_slice($ids, $idx * 1000, 1000);
                        if (!empty($chunkIds)) {
                            DB::table('marcaciones')->whereIn('id', $chunkIds)->update(['sincronizado_at' => now()]);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('ADMS: no se pudo sincronizar inmediatamente a la nube (quedará pendiente en BD local): ' . $e->getMessage());
                }
            }
        }

        return [
            'recibidas'  => count($punches),
            'insertadas' => $insertadas,
        ];
    }

    public function getAllAttendancesApi(): array|false
    {
        try {
            $ruta = rtrim((string) config('app.api_url'), '/') . '/api/attendances';
            $response = Http::timeout(5)->get($ruta);
            if ($response->successful()) {
                return $response->json();
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Formatea una línea idéntica al archivo nativo {SERIAL}_attlog.dat de ZKTeco:
     * " 43584972\t2026-05-29 12:30:56\t1\t255\t1\t0"
     */
    public function formatearLineaAttlog($idUsuario, string $fechaHora, $colEstado = 255, $colVerificacion = 1): string
    {
        $idLimpio = trim((string) $idUsuario);
        $idPadded = str_pad($idLimpio, 9, ' ', STR_PAD_LEFT);
        $col4 = ($colEstado === null || $colEstado === '') ? 255 : $colEstado;
        $col5 = ($colVerificacion === null || $colVerificacion === '') ? 1 : $colVerificacion;

        return "{$idPadded}\t{$fechaHora}\t1\t{$col4}\t{$col5}\t0";
    }

    private function hasSincronizadoAtColumn(): bool
    {
        if ($this->hasSincronizadoColumn === null) {
            try {
                $this->hasSincronizadoColumn = Schema::hasColumn('marcaciones', 'sincronizado_at');
            } catch (\Throwable) {
                $this->hasSincronizadoColumn = false;
            }
        }

        return $this->hasSincronizadoColumn;
    }
}
