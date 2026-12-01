<?php

namespace App\Services\Biometric\DTO;

class BiometricAttendance
{
    public function __construct(
        public readonly int $uid,
        public readonly string $userid,
        public readonly int $state,
        public readonly string $timestamp,
        public readonly int $type = 0,
    ) {
    }

    public function toArray(): array
    {
        return [
            'uid'       => $this->uid,
            'id'        => $this->userid,
            'userid'    => $this->userid,
            'state'     => $this->state,
            'timestamp' => $this->timestamp,
            'type'      => $this->type,
        ];
    }

    public function toUiArray(): array
    {
        return [
            'uid'    => $this->uid,
            'id'     => $this->userid,
            'estado' => $this->state,
            'fecha'  => $this->timestamp,
            'tipo'   => $this->type,
        ];
    }
}
