<?php

namespace App\Services\Biometric\DTO;

class BiometricUser
{
    public function __construct(
        public readonly int $uid,
        public readonly string $userid,
        public readonly string $name,
        public readonly int $role = 0,
        public readonly string $password = '',
        public readonly int $cardno = 0,
    ) {
    }

    public function toArray(): array
    {
        return [
            'uid'      => $this->uid,
            'userid'   => $this->userid,
            'name'     => $this->name,
            'role'     => $this->role,
            'password' => $this->password,
            'cardno'   => $this->cardno,
        ];
    }

    public function toUiArray(): array
    {
        return [
            'uid'    => $this->uid,
            'id'     => $this->userid,
            'nombre' => $this->name,
            'rol'    => $this->role,
            'cardno' => $this->cardno > 0 ? str_pad((string) $this->cardno, 10, '0', STR_PAD_LEFT) : '',
        ];
    }
}
