<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Configuración Principal del Reloj Biométrico ZKTeco
    |--------------------------------------------------------------------------
    | Drivers disponibles:
    |   - 'auto'          : Autodetecta el mejor driver (TCP -> UDP -> Rats UDP) y lo guarda en caché
    |   - 'universal_tcp' : Driver PHP universal por TCP (recomendado para uFace 800 Plus, SpeedFace, MB)
    |   - 'universal_udp' : Driver PHP universal por UDP (uFace 800, K40, modelos antiguos 8/16/40 bytes)
    |   - 'rats_udp'      : Driver heredado Rats\Zkteco (solo UDP, probado en uFace 800)
    |   - 'zklibrary_tcp' : Driver heredado App\ZKService\ZKLibrary en TCP
    |   - 'zklibrary_udp' : Driver heredado App\ZKService\ZKLibrary en UDP
    */
    'driver' => env('BIOMETRIC_DRIVER', 'auto'),
    'ip' => env('BIOMETRIC_IP'),
    'port' => (int) env('BIOMETRIC_PORT', 4370),
    'protocol' => strtoupper((string) env('BIOMETRIC_PROTOCOL', 'UDP')),
    'comm_key' => (int) env('BIOMETRIC_COMM_KEY', 0),
    'establecimiento_master' => filter_var(env('ESTABLECIMIENTO_MASTER', true), FILTER_VALIDATE_BOOLEAN),
    'timeout' => (int) env('BIOMETRIC_TIMEOUT', 2),
    'data_timeout' => (int) env('BIOMETRIC_DATA_TIMEOUT', 15),

    // Tamaños de paquete: 'auto' (recomendado), o fijo: 40/16/8 para marcaciones y 72/28 para usuarios
    'attendance_packet_mode' => env('BIOMETRIC_ATT_PACKET_MODE', 'auto'),
    'user_packet_mode' => env('BIOMETRIC_USER_PACKET_MODE', 'auto'),
    'encoding' => env('BIOMETRIC_ENCODING', 'ISO-8859-1'),

    // Clave de autorización para modificar usuarios del biométrico
    'admin_key' => env('BIOMETRIC_ADMIN_KEY', 'admin2026'),

    // Protocolo ADMS / iClock PUSH HTTP (/iclock/cdata)
    'adms' => [
        'enabled' => filter_var(env('BIOMETRIC_ADMS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'sync_immediately' => filter_var(env('BIOMETRIC_ADMS_SYNC_IMMEDIATELY', true), FILTER_VALIDATE_BOOLEAN),
        'allowed_serials' => array_filter(array_map('trim', explode(',', (string) env('BIOMETRIC_ADMS_ALLOWED_SERIALS', '')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Soporte Multi-Dispositivo (Opcional)
    |--------------------------------------------------------------------------
    | Si una sede tiene 2 o más relojes (incluso de distintos modelos), defínelos
    | aquí. Si este arreglo está vacío, se usará el dispositivo único del .env.
    |
    | Ejemplo:
    | 'devices' => [
    |     'puerta_principal' => [
    |         'name' => 'Puerta Principal (uFace 800)',
    |         'ip' => '192.168.2.253',
    |         'port' => 4370,
    |         'driver' => 'auto',
    |         'protocol' => 'UDP',
    |         'comm_key' => 0,
    |     ],
    |     'puerta_anexo' => [
    |         'name' => 'Anexo (uFace 800 Plus)',
    |         'ip' => '192.168.2.254',
    |         'port' => 4370,
    |         'driver' => 'universal_tcp',
    |         'protocol' => 'TCP',
    |         'comm_key' => 0,
    |     ],
    | ],
    */
    'default_device' => env('BIOMETRIC_DEFAULT_DEVICE', 'default'),
    'devices' => [],
];
