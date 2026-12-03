<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Biometric\AttendanceSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ZKLibraryController extends Controller
{
    public function __construct(
        private readonly AttendanceSyncService $syncService
    ) {
    }

    public function obtenerMetodos(Request $request)
    {
        $deviceKey = $request->query('device');
        $cfg = $this->syncService->getDeviceConfig($deviceKey);

        return response()->json([
            'device'   => $cfg['key'],
            'driver'   => $cfg['driver'],
            'protocol' => $cfg['protocol'],
            'ip'       => $cfg['ip'],
            'port'     => $cfg['port'],
            'methods'  => [
                'connect',
                'disconnect',
                'getDeviceInfo',
                'getSerialNumber',
                'getUsers',
                'getAttendances',
                'createUser',
                'updateUserInPlace',
                'clearAttendance',
            ],
        ]);
    }

    public function herramientas(Request $request)
    {
        $totalLocales = DB::table('marcaciones')->count();
        $ultimaMarcacionLocal = DB::table('marcaciones')->orderBy('fecha', 'desc')->first(['fecha']);
        $serialLocal = DB::table('marcaciones')
            ->whereNotNull('serial')
            ->where('serial', '!=', '')
            ->value('serial') ?? 'BIOMETRICO';

        $data = [
            'ok'                 => 1,
            'conectado'          => true,
            'seccion'            => 'herramientas',
            'titulo'             => 'Gestión de Usuarios y Exportación .DAT',
            'mensaje'            => 'Módulo para crear o actualizar usuarios en el reloj biométrico y generar el archivo _attlog.dat.',
            'total_locales'      => $totalLocales,
            'ultima_fecha_local' => $ultimaMarcacionLocal->fecha ?? null,
            'serial_local'       => $serialLocal,
            'id_precargado'      => $request->query('id', ''),
            'nombre_precargado'  => $request->query('nombre', ''),
            'rol_precargado'     => $request->query('rol', '0'),
            'modo_usuario'       => $request->query('modo', 'editar'),
        ];

        return view('info', compact('data'));
    }

    public function crearUsuario(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'clave_acceso' => 'required|string',
            'userid'       => ['required', 'string', 'max:9', 'regex:/^[A-Za-z0-9]+$/'],
            'nombre'       => 'required|string|max:24',
            'rol'          => 'nullable|integer|in:0,14',
            'password'     => 'nullable|string|max:8',
            'cardno'       => 'nullable|integer|min:0|max:4294967295',
            'uid'          => 'nullable|integer|min:1|max:65535',
            'device'       => 'nullable|string|max:50',
        ], [
            'clave_acceso.required' => 'Debe ingresar la clave de acceso de seguridad.',
            'userid.required'       => 'El ID/DNI del nuevo usuario es obligatorio.',
            'userid.max'            => 'El ID/DNI no debe superar los 9 caracteres en el biométrico.',
            'userid.regex'          => 'El ID/DNI solo debe contener letras o números sin espacios.',
            'nombre.required'       => 'El nombre del usuario es obligatorio.',
            'nombre.max'            => 'El nombre en el biométrico soporta hasta 24 caracteres.',
            'rol.in'                => 'El rol debe ser 0 (Usuario Normal) o 14 (Administrador).',
            'password.max'          => 'La contraseña del biométrico soporta hasta 8 caracteres.',
            'cardno.integer'        => 'El número de tarjeta debe ser un entero válido.',
            'cardno.min'            => 'El número de tarjeta no puede ser negativo.',
            'uid.integer'           => 'El UID interno debe ser un número entero.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => 0,
                'success' => false,
                'mensaje' => $validator->errors()->first(),
                'errores' => $validator->errors(),
            ], 422);
        }

        $claveConfigurada = (string) config('zkteco.admin_key', 'admin2026');
        if (!hash_equals($claveConfigurada, (string) $request->input('clave_acceso'))) {
            return response()->json([
                'ok'      => 0,
                'success' => false,
                'mensaje' => 'Clave de acceso incorrecta. No está autorizado para crear usuarios.',
            ], 403);
        }

        $resultado = $this->syncService->crearUsuarioBiometrico(
            userid: trim((string) $request->input('userid')),
            nombre: trim((string) $request->input('nombre')),
            rol: $request->filled('rol') ? (int) $request->input('rol') : 0,
            password: (string) ($request->input('password') ?? ''),
            cardno: $request->filled('cardno') ? (int) $request->input('cardno') : 0,
            uidPersonalizado: $request->filled('uid') ? (int) $request->input('uid') : null,
            deviceKey: $request->input('device')
        );

        return response()->json([
            'ok'        => $resultado['ok'],
            'success'   => $resultado['ok'] === 1,
            'conectado' => $resultado['conectado'] ?? false,
            'mensaje'   => $resultado['mensaje'],
            'datos'     => $resultado['datos'] ?? null,
        ], $resultado['status'] ?? 201);
    }

    public function cambiarIdUsuario(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'clave_acceso'        => 'required|string',
            'id_actual'           => 'required|string|max:9',
            'id_nuevo'            => 'required|string|max:9',
            'nombre_nuevo'        => 'nullable|string|max:24',
            'rol'                 => 'nullable|integer|in:0,14',
            'actualizar_bd_local' => 'nullable|boolean',
            'device'              => 'nullable|string|max:50',
        ], [
            'clave_acceso.required' => 'Debe ingresar la clave de acceso de seguridad.',
            'id_actual.required'    => 'El ID/DNI actual del usuario es obligatorio.',
            'id_actual.max'         => 'El ID actual no debe superar los 9 caracteres.',
            'id_nuevo.required'     => 'El ID/DNI nuevo es obligatorio (si solo cambia el nombre, deje el mismo ID).',
            'id_nuevo.max'          => 'El nuevo ID no debe superar los 9 caracteres en el biométrico.',
            'nombre_nuevo.max'      => 'El nombre en el biométrico soporta hasta 24 caracteres.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => 0,
                'success' => false,
                'mensaje' => $validator->errors()->first(),
                'errores' => $validator->errors(),
            ], 422);
        }

        $claveConfigurada = (string) config('zkteco.admin_key', 'admin2026');
        if (!hash_equals($claveConfigurada, (string) $request->input('clave_acceso'))) {
            return response()->json([
                'ok'      => 0,
                'success' => false,
                'mensaje' => 'Clave de acceso incorrecta. No está autorizado para modificar datos de usuarios.',
            ], 403);
        }

        $resultado = $this->syncService->actualizarUsuarioBiometrico(
            idActual: trim((string) $request->input('id_actual')),
            idNuevo: trim((string) $request->input('id_nuevo')),
            nuevoNombre: $request->input('nombre_nuevo'),
            actualizarBdLocal: $request->boolean('actualizar_bd_local'),
            nuevoRol: $request->filled('rol') ? (int) $request->input('rol') : null,
            deviceKey: $request->input('device')
        );

        return response()->json([
            'ok'        => $resultado['ok'],
            'success'   => $resultado['ok'] === 1,
            'conectado' => $resultado['conectado'] ?? false,
            'mensaje'   => $resultado['mensaje'],
            'datos'     => $resultado['datos'] ?? null,
        ], $resultado['status'] ?? 200);
    }

    public function exportarAttlogDat(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'origen' => 'required|in:biometrico,local',
            'desde'  => 'nullable|date',
            'hasta'  => 'nullable|date|after_or_equal:desde',
            'serial' => 'nullable|string|max:30',
            'device' => 'nullable|string|max:50',
        ], [
            'hasta.after_or_equal' => 'La fecha final debe ser igual o posterior a la fecha inicial.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'      => 0,
                'success' => false,
                'mensaje' => $validator->errors()->first(),
            ], 422);
        }

        $resultado = $this->syncService->exportarAttlogDat(
            origen: (string) $request->input('origen', 'biometrico'),
            desde: $request->input('desde'),
            hasta: $request->input('hasta'),
            serialPersonalizado: $request->input('serial'),
            deviceKey: $request->input('device')
        );

        if (($resultado['ok'] ?? 0) !== 1) {
            return response()->json([
                'ok'        => 0,
                'success'   => false,
                'conectado' => $resultado['conectado'] ?? false,
                'mensaje'   => $resultado['mensaje'] ?? 'No se pudo exportar el archivo .dat.',
            ], $resultado['status'] ?? 503);
        }

        if ($request->boolean('verificar')) {
            return response()->json([
                'ok'       => 1,
                'success'  => true,
                'filename' => $resultado['filename'],
                'total'    => $resultado['total'],
                'mensaje'  => "Listo para descargar ({$resultado['total']} registros).",
            ]);
        }

        return response($resultado['contenido'], 200, [
            'Content-Type'        => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $resultado['filename'] . '"',
            'X-Total-Records'     => $resultado['total'],
        ]);
    }

    public function getUsers(Request $request)
    {
        $deviceKey = $request->query('device');
        $cfg = $this->syncService->getDeviceConfig($deviceKey);
        $users = $this->syncService->getUsers($deviceKey);

        if ($users === false) {
            $data = [
                'ok'        => 0,
                'conectado' => false,
                'seccion'   => 'users',
                'titulo'    => 'Usuarios del Dispositivo Biométrico',
                'ip'        => $cfg['ip'],
                'port'      => $cfg['port'],
                'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).",
            ];

            if ($request->wantsJson() || $request->boolean('json')) {
                return response()->json($data, 503);
            }

            return view('info', compact('data'));
        }

        $usuarios = array_map(fn ($user) => $user->toUiArray(), $users);

        if ($request->wantsJson() || $request->boolean('json')) {
            return response()->json($usuarios, 200, ['Content-Type' => 'application/json; charset=utf-8']);
        }

        $data = [
            'ok'        => 1,
            'conectado' => true,
            'seccion'   => 'users',
            'titulo'    => 'Usuarios del Dispositivo Biométrico',
            'mensaje'   => 'Usuarios obtenidos correctamente del dispositivo biométrico.',
            'usuarios'  => $usuarios,
        ];

        return view('info', compact('data'));
    }

    public function getversion(Request $request)
    {
        $deviceKey = $request->query('device');
        $res = $this->syncService->getVersion($deviceKey);
        $status = $res['status'] ?? 200;
        unset($res['status']);

        $data = $res;
        $data['seccion'] = 'version';
        $data['titulo'] = 'Información del Dispositivo Biométrico';

        if ($request->wantsJson() || $request->boolean('json')) {
            return response()->json($res, $status);
        }

        return view('info', compact('data'));
    }

    public function getAttendances(Request $request)
    {
        $deviceKey = $request->query('device');
        $cfg = $this->syncService->getDeviceConfig($deviceKey);
        $attendances = $this->syncService->getAttendances(true, $deviceKey);

        if ($attendances === false) {
            $data = [
                'ok'        => 0,
                'conectado' => false,
                'seccion'   => 'marcaciones',
                'titulo'    => 'Marcaciones del Dispositivo Biométrico',
                'ip'        => $cfg['ip'],
                'port'      => $cfg['port'],
                'mensaje'   => "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).",
            ];

            if ($request->wantsJson() || $request->boolean('json')) {
                return response()->json($data, 503);
            }

            return view('info', compact('data'));
        }

        if ($request->wantsJson() || $request->boolean('json')) {
            return response()->json(array_map(fn ($a) => $a->toArray(), $attendances), 200);
        }

        $marcaciones = array_map(fn ($a) => $a->toUiArray(), $attendances);

        $data = [
            'ok'          => 1,
            'conectado'   => true,
            'seccion'     => 'marcaciones',
            'titulo'      => 'Marcaciones del Dispositivo Biométrico',
            'mensaje'     => 'Marcaciones obtenidas correctamente del dispositivo biométrico.',
            'marcaciones' => $marcaciones,
        ];

        return view('info', compact('data'));
    }

    public function sincronizarLocalNube(Request $request)
    {
        $reglas = [
            'desde' => 'required|date|before_or_equal:' . now()->toDateString(),
            'hasta' => 'required|date|after_or_equal:desde|before_or_equal:' . now()->toDateString(),
        ];
        $mensajes = [
            'desde.required'        => 'El campo de fecha de inicio es obligatorio.',
            'desde.date'            => 'La fecha de inicio debe ser una fecha válida.',
            'desde.before_or_equal' => 'La fecha de inicio no puede ser posterior a hoy.',
            'hasta.required'        => 'El campo de fecha de fin es obligatorio.',
            'hasta.date'            => 'La fecha de fin debe ser una fecha válida.',
            'hasta.after_or_equal'  => 'La fecha de fin no puede ser anterior a la fecha de inicio.',
            'hasta.before_or_equal' => 'La fecha de fin no puede ser posterior a hoy.',
        ];

        set_time_limit(0);
        ini_set('memory_limit', '2048M');

        $validator = Validator::make($request->all(), $reglas, $mensajes);
        if ($validator->fails()) {
            return response()->json([
                'success' => 0,
                'mensaje' => 'Error en los datos enviados.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $insertadasTotal = $this->syncService->sincronizarLocalNube(
            desde: (string) $request->input('desde'),
            hasta: (string) $request->input('hasta'),
            forzarTodos: true
        );

        return response()->json([
            'success' => 1,
            'mensaje' => "Guardado satisfactoriamente, {$insertadasTotal} registros procesados",
        ], 200);
    }

    public function saveAttendandes(Request $request)
    {
        set_time_limit(0);
        ini_set('memory_limit', '2048M');

        $reglas = [
            'desde'  => 'required|date|before_or_equal:' . now()->toDateString(),
            'hasta'  => 'required|date|after_or_equal:desde|before_or_equal:' . now()->toDateString(),
            'device' => 'nullable|string|max:50',
        ];
        $mensajes = [
            'desde.required'        => 'El campo de fecha de inicio es obligatorio.',
            'desde.date'            => 'La fecha de inicio debe ser una fecha válida.',
            'desde.before_or_equal' => 'La fecha de inicio no puede ser posterior a hoy.',
            'hasta.required'        => 'El campo de fecha de fin es obligatorio.',
            'hasta.date'            => 'La fecha de fin debe ser una fecha válida.',
            'hasta.after_or_equal'  => 'La fecha de fin no puede ser anterior a la fecha de inicio.',
            'hasta.before_or_equal' => 'La fecha de fin no puede ser posterior a hoy.',
        ];

        $validator = Validator::make($request->all(), $reglas, $mensajes);
        if ($validator->fails()) {
            return response()->json([
                'success' => 0,
                'mensaje' => 'Error en los datos enviados.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $deviceKey = $request->input('device');
        $cfg = $this->syncService->getDeviceConfig($deviceKey);
        $estadoSave = $this->syncService->saveAttendances(
            desde: (string) $request->input('desde'),
            hasta: (string) $request->input('hasta'),
            deviceKey: $deviceKey
        );

        if ($estadoSave === -1) {
            $msg = "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).";
            return response()->json([
                'success'   => 0,
                'conectado' => false,
                'mensaje'   => $msg,
                'message'   => $msg,
            ], 503);
        }

        return response()->json([
            'success'   => 1,
            'conectado' => true,
            'mensaje'   => "Guardado satisfactoriamente, {$estadoSave} registros procesados",
        ], 200);
    }

    public function obtenerMarcacionesApi(Request $request)
    {
        $marcacionesApi = $this->syncService->getAllAttendancesApi();

        if ($marcacionesApi === false) {
            $data = [
                'ok'        => 0,
                'conectado' => false,
                'seccion'   => 'api-all',
                'titulo'    => 'Marcaciones en Servidor Remoto (API)',
                'ip'        => config('app.api_url'),
                'port'      => null,
                'mensaje'   => 'No hay conexión con el servidor API externo (' . config('app.api_url') . ').',
            ];

            if ($request->wantsJson() || $request->boolean('json')) {
                return response()->json($data, 503);
            }

            return view('info', compact('data'));
        }

        if ($request->wantsJson() || $request->boolean('json')) {
            return response()->json($marcacionesApi, 200);
        }

        $data = [
            'ok'        => 1,
            'conectado' => true,
            'seccion'   => 'api-all',
            'titulo'    => 'Marcaciones en Servidor Remoto (API)',
            'mensaje'   => 'Marcaciones del servidor remoto obtenidas correctamente.',
            'api_data'  => is_array($marcacionesApi) ? $marcacionesApi : [],
        ];

        return view('info', compact('data'));
    }

    public function eliminarDatosBiometrico(Request $request)
    {
        $deviceKey = $request->input('device');
        $cfg = $this->syncService->getDeviceConfig($deviceKey);
        $cantRegistros = $this->syncService->deleteAttendances($deviceKey);

        if ($cantRegistros === -1) {
            $msg = "No hay conexión con el dispositivo biométrico ({$cfg['ip']}:{$cfg['port']}).";
            return response()->json([
                'success'   => 0,
                'conectado' => false,
                'mensaje'   => $msg,
                'message'   => $msg,
            ], 503);
        }

        return response()->json([
            'success'   => 1,
            'conectado' => true,
            'mensaje'   => "{$cantRegistros} Registros Eliminados",
        ], 200);
    }
}
