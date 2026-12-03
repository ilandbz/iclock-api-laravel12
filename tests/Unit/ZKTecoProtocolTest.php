<?php

namespace Tests\Unit;

use App\Models\Marcacion;
use App\Services\Biometric\Protocol\ZKTecoProtocol;
use Tests\TestCase;

class ZKTecoProtocolTest extends TestCase
{
    public function test_encode_and_decode_time_roundtrip(): void
    {
        $dateTime = '2026-05-29 12:30:56';
        $encoded = ZKTecoProtocol::encodeTime($dateTime);

        $this->assertGreaterThan(0, $encoded);
        $this->assertSame($dateTime, ZKTecoProtocol::decodeTime($encoded));
    }

    public function test_create_udp_and_tcp_packets(): void
    {
        $udp = ZKTecoProtocol::createPacket(ZKTecoProtocol::CMD_CONNECT, 0, 65534, '', false);
        $this->assertSame(8, strlen($udp));

        $parsed = ZKTecoProtocol::parseZkPacket($udp);
        $this->assertNotNull($parsed);
        $this->assertSame(ZKTecoProtocol::CMD_CONNECT, $parsed['command']);
        $this->assertSame(0, $parsed['session_id']);
        $this->assertSame(0, $parsed['reply_id']);

        $tcp = ZKTecoProtocol::createPacket(ZKTecoProtocol::CMD_CONNECT, 0, 65534, '', true);
        $this->assertSame(16, strlen($tcp));
        $top = unpack('vm1/vm2/Vlen', substr($tcp, 0, 8));
        $this->assertSame(ZKTecoProtocol::TCP_MAGIC_1, $top['m1']);
        $this->assertSame(ZKTecoProtocol::TCP_MAGIC_2, $top['m2']);
        $this->assertSame(8, $top['len']);
    }

    public function test_make_comm_key_matches_zkteco_algorithm(): void
    {
        // Vector conocido del algoritmo ZKTeco (key=0, session_id=1234, ticks=50)
        $token = ZKTecoProtocol::makeCommKey(0, 1234, 50);
        $this->assertSame(4, strlen($token));
        // Byte índice 2 siempre lleva el byte de ticks (50 = 0x32)
        $this->assertSame(50, ord($token[2]));
    }

    public function test_decode_40_byte_attendance_does_not_drop_last_record(): void
    {
        $t1 = ZKTecoProtocol::encodeTime('2026-05-29 08:00:00');
        $t2 = ZKTecoProtocol::encodeTime('2026-05-29 17:30:00');

        $r1 = pack('va24CVCa8', 1, str_pad('43584972', 24, "\0"), 1, $t1, 0, str_repeat("\0", 8));
        $r2 = pack('va24CVCa8', 2, str_pad('71234567', 24, "\0"), 15, $t2, 1, str_repeat("\0", 8));

        $records = ZKTecoProtocol::decodeAttendanceBuffer($r1 . $r2, 'auto', 2);

        $this->assertCount(2, $records);
        $this->assertSame('43584972', $records[0]->userid);
        $this->assertSame(1, $records[0]->state);
        $this->assertSame(0, $records[0]->type);
        $this->assertSame('2026-05-29 08:00:00', $records[0]->timestamp);

        $this->assertSame('71234567', $records[1]->userid);
        $this->assertSame(15, $records[1]->state);
        $this->assertSame(1, $records[1]->type);
        $this->assertSame('2026-05-29 17:30:00', $records[1]->timestamp);
    }

    public function test_decode_16_byte_and_8_byte_legacy_attendance(): void
    {
        $t = ZKTecoProtocol::encodeTime('2025-11-10 09:15:00');

        // Registro de 16 bytes
        $r16 = pack('VVCCvV', 12345678, $t, 1, 0, 0, 0);
        $records16 = ZKTecoProtocol::decodeAttendanceBuffer($r16, 'auto', 1);
        $this->assertCount(1, $records16);
        $this->assertSame('12345678', $records16[0]->userid);
        $this->assertSame('2025-11-10 09:15:00', $records16[0]->timestamp);

        // Registro de 8 bytes
        $r8 = pack('vCVC', 42, 1, $t, 1);
        $records8 = ZKTecoProtocol::decodeAttendanceBuffer($r8, 'auto', 1);
        $this->assertCount(1, $records8);
        $this->assertSame('42', $records8[0]->userid);
        $this->assertSame(1, $records8[0]->type);
    }

    public function test_build_set_user_payload_72_bytes_with_zero_cardno(): void
    {
        $payload = ZKTecoProtocol::buildSetUserPayload(
            uid: 15,
            userid: '43584972',
            name: 'JUAN PEREZ',
            password: '',
            role: 0,
            cardno: 0,
            recordSize: 72
        );

        $this->assertSame(72, strlen($payload));

        // Decodificar el mismo payload para verificar integridad
        $decoded = ZKTecoProtocol::decodeUserBuffer($payload, 72);
        $this->assertCount(1, $decoded['users']);
        $this->assertSame(15, $decoded['users'][0]->uid);
        $this->assertSame('43584972', $decoded['users'][0]->userid);
        $this->assertSame('JUAN PEREZ', $decoded['users'][0]->name);
        $this->assertSame(0, $decoded['users'][0]->cardno);
    }

    public function test_build_set_user_payload_28_bytes_legacy_and_utf8_truncation(): void
    {
        $payload28 = ZKTecoProtocol::buildSetUserPayload(
            uid: 7,
            userid: '43584972',
            name: 'MARIA LOPEZ',
            password: '12345',
            role: 14,
            cardno: 555001,
            recordSize: 28,
            encoding: 'ISO-8859-1'
        );

        $this->assertSame(28, strlen($payload28));
        $decoded28 = ZKTecoProtocol::decodeUserBuffer($payload28, 28);
        $this->assertCount(1, $decoded28['users']);
        $this->assertSame(7, $decoded28['users'][0]->uid);
        $this->assertSame('43584972', $decoded28['users'][0]->userid);
        $this->assertSame('MARIA LO', $decoded28['users'][0]->name);
        $this->assertSame(14, $decoded28['users'][0]->role);
        $this->assertSame(555001, $decoded28['users'][0]->cardno);

        // UTF-8 con tildes/ñ que supera 24 bytes debe truncarse sin romper secuencia multibyte
        $payloadUtf8 = ZKTecoProtocol::buildSetUserPayload(
            uid: 8,
            userid: '70123456',
            name: 'JOSÉ MARÍA PEÑA NÚÑEZ ÁLVAREZ',
            password: '',
            role: 0,
            cardno: 0,
            recordSize: 72,
            encoding: 'UTF-8'
        );

        $this->assertSame(72, strlen($payloadUtf8));
        $decodedUtf8 = ZKTecoProtocol::decodeUserBuffer($payloadUtf8, 72);
        $this->assertCount(1, $decodedUtf8['users']);
        $this->assertTrue(mb_check_encoding($decodedUtf8['users'][0]->name, 'UTF-8'));
        $this->assertLessThanOrEqual(24, strlen($decodedUtf8['users'][0]->name));
    }

    public function test_instantiating_marcacion_model_does_not_open_sockets(): void
    {
        // Instanciar 500 modelos Eloquent no debe fallar ni mantener sockets
        $models = [];
        for ($i = 0; $i < 500; $i++) {
            $models[] = new Marcacion(['numero_documento' => '12345678']);
        }

        $this->assertCount(500, $models);
        $this->assertObjectNotHasProperty('zklib', $models[0]);
    }
}
