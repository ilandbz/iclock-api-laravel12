<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Biometric\AttendanceSyncService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receptor nativo del protocolo ZKTeco ADMS / iClock HTTP PUSH.
 * Compatible con uFace 800, uFace 800 Plus, SpeedFace, MB460/560, G3, K40 Pro e iClock.
 *
 * En el menú del reloj: Comm -> Cloud Server Settings (ADMS):
 *   - Server Address: IP de esta PC/servidor
 *   - Server Port: puerto HTTP donde corre Laravel (ej. 80 o 8000)
 */
class AdmsPushController extends Controller
{
    public function __construct(
        private readonly AttendanceSyncService $syncService
    ) {
    }

    /**
     * GET /iclock/cdata — Handshake inicial y entrega de opciones al reloj.
     * POST /iclock/cdata — Recepción en tiempo real de marcaciones (table=ATTLOG) y logs operativos.
     */
    public function cdata(Request $request): Response
    {
        if (!config('zkteco.adms.enabled', true)) {
            return response('DISABLED', 403, ['Content-Type' => 'text/plain']);
        }

        $serial = trim((string) $request->query('SN', ''));
        if ($serial === '') {
            return response('MISSING SN', 400, ['Content-Type' => 'text/plain']);
        }

        if (!$this->isSerialAllowed($serial)) {
            Log::warning('ADMS: dispositivo no autorizado rechazado', [
                'serial' => $serial,
                'ip'     => $request->ip(),
            ]);
            return response('UNAUTHORIZED', 403, ['Content-Type' => 'text/plain']);
        }

        $this->touchHeartbeat($serial, (string) $request->ip(), $request->query());

        if ($request->isMethod('GET')) {
            return $this->handleHandshake($serial);
        }

        return $this->handlePushData($request, $serial);
    }

    /**
     * GET /iclock/getrequest — Heartbeat periódico del reloj consultando comandos pendientes.
     */
    public function getRequest(Request $request): Response
    {
        if (!config('zkteco.adms.enabled', true)) {
            return response('DISABLED', 403, ['Content-Type' => 'text/plain']);
        }

        $serial = trim((string) $request->query('SN', ''));
        if ($serial !== '' && $this->isSerialAllowed($serial)) {
            $this->touchHeartbeat($serial, (string) $request->ip(), $request->query());
        }

        return response('OK', 200, ['Content-Type' => 'text/plain']);
    }

    /**
     * POST /iclock/devicecmd — Confirmación de comandos ejecutados por el reloj.
     */
    public function deviceCmd(Request $request): Response
    {
        return response('OK', 200, ['Content-Type' => 'text/plain']);
    }

    private function handleHandshake(string $serial): Response
    {
        $lastStamp = Cache::get("adms:stamp:{$serial}", 0);
        $tzOffset = (int) round(Carbon::now()->utcOffset() / 60);

        $lines = [
            "GET OPTION FROM: {$serial}",
            "ATTLOGStamp={$lastStamp}",
            "Stamp={$lastStamp}",
            'OpStamp=9999',
            'ErrorDelay=60',
            'Delay=30',
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=1111000000',
            "TimeZone={$tzOffset}",
            'Realtime=1',
            'Encrypt=0',
        ];

        Log::info('ADMS: handshake completado', ['serial' => $serial, 'stamp' => $lastStamp]);

        return response(implode("\n", $lines) . "\n", 200, ['Content-Type' => 'text/plain']);
    }

    private function handlePushData(Request $request, string $serial): Response
    {
        $table = strtoupper((string) $request->query('table', ''));
        $rawBody = (string) $request->getContent();

        if ($table !== 'ATTLOG') {
            // Confirmar OPERLOG, BIODATA, USERPIC, etc. para que el reloj no quede reintentando
            return response('OK', 200, ['Content-Type' => 'text/plain']);
        }

        $punches = $this->parseAttlogBody($rawBody);
        $result = $this->syncService->saveAdmsPunches(
            serial: $serial,
            ip: (string) $request->ip(),
            punches: $punches,
            syncToCloud: (bool) config('zkteco.adms.sync_immediately', true)
        );

        $stamp = $request->query('Stamp');
        if ($stamp !== null && $stamp !== '') {
            Cache::put("adms:stamp:{$serial}", (string) $stamp, now()->addDays(30));
        }

        Log::info('ADMS: lote ATTLOG recibido', [
            'serial'     => $serial,
            'ip'         => $request->ip(),
            'recibidas'  => $result['recibidas'],
            'insertadas' => $result['insertadas'],
        ]);

        return response('OK: ' . $result['recibidas'], 200, ['Content-Type' => 'text/plain']);
    }

    /**
     * Parsea líneas tabuladas del formato ATTLOG ADMS:
     * "{PIN}\t{YYYY-MM-DD HH:MM:SS}\t{Status}\t{Verify}\t{WorkCode}\t{Reserved}"
     *
     * @return array<int, array{userid: string, timestamp: string, status: int, verify: int}>
     */
    private function parseAttlogBody(string $body): array
    {
        $punches = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($body)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $cols = explode("\t", $line);
            if (count($cols) < 2) {
                continue;
            }

            $userid = trim($cols[0]);
            $timestamp = trim($cols[1]);
            $status = isset($cols[2]) && is_numeric(trim($cols[2])) ? (int) trim($cols[2]) : 0;
            $verify = isset($cols[3]) && is_numeric(trim($cols[3])) ? (int) trim($cols[3]) : 1;

            if ($userid === '' || $timestamp === '') {
                continue;
            }

            $punches[] = [
                'userid'    => $userid,
                'timestamp' => $timestamp,
                'status'    => $status,
                'verify'    => $verify,
            ];
        }

        return $punches;
    }

    private function isSerialAllowed(string $serial): bool
    {
        $allowed = config('zkteco.adms.allowed_serials', []);
        if (empty($allowed)) {
            return true;
        }

        return in_array($serial, $allowed, true);
    }

    private function touchHeartbeat(string $serial, string $ip, array $query): void
    {
        Cache::put("adms:device:{$serial}", [
            'serial'    => $serial,
            'ip'        => $ip,
            'last_seen' => now()->toDateTimeString(),
            'pushver'   => $query['pushver'] ?? null,
        ], now()->addHours(24));
    }
}
