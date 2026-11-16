<?php

namespace App\Enums;

enum ReconciliationStatus: string
{
    case Matched = 'matched';
    case Review = 'review';
    case UnmatchedCustomer = 'unmatched_customer';
    case UnmatchedReference = 'unmatched_reference';
    case Complete = 'complete';

    public function label(): string
    {
        return match ($this) {
            self::Matched => 'Matched',
            self::Review => 'Needs review',
            self::UnmatchedCustomer => 'Unmatched customer',
            self::UnmatchedReference => 'Unmatched reference',
            self::Complete => 'Complete',
        };
    }
}
