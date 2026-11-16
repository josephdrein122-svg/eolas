<?php

namespace App\Enums;

enum CommunicationChannel: string
{
    case Email = 'email';
    case Phone = 'phone';
    case Sms = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::Phone => 'Telephone',
            self::Sms => 'SMS',
        };
    }
}
