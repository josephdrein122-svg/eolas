<?php

namespace App\Enums;

enum RuleAuthority: string
{
    case Riviera = 'riviera';
    case Insurer = 'insurer';
    case Regulatory = 'regulatory';
    case Technical = 'technical';

    public function label(): string
    {
        return match ($this) {
            self::Riviera => 'Riviera-controlled',
            self::Insurer => 'Insurer-controlled',
            self::Regulatory => 'Regulatory',
            self::Technical => 'Technical',
        };
    }
}
