<?php

namespace App\Enums;

enum InsurerOutcome: string
{
    case Quoted = 'quoted';
    case Referred = 'referred';
    case Declined = 'declined';
    case NotEligible = 'not_eligible';
    case Unavailable = 'unavailable';
    case ValidationError = 'validation_error';
    case TechnicalError = 'technical_error';
    case Timeout = 'timeout';
    case NotAttempted = 'not_attempted';

    public function label(): string
    {
        return match ($this) {
            self::Quoted => 'Quoted',
            self::Referred => 'Referred',
            self::Declined => 'Declined',
            self::NotEligible => 'Not eligible',
            self::Unavailable => 'No quotation available',
            self::ValidationError => 'Validation error',
            self::TechnicalError => 'Technical error',
            self::Timeout => 'Timeout',
            self::NotAttempted => 'Not attempted',
        };
    }
}
