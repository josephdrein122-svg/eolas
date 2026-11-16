<?php

namespace App\Enums;

enum InstructionCategory: string
{
    case Appetite = 'appetite';
    case Rating = 'rating';
    case QuoteBind = 'quote_bind';
    case Referral = 'referral';
    case Documents = 'documents';
    case Commission = 'commission';
    case Wording = 'wording';
    case Claims = 'claims';
    case Channel = 'channel';
    case Suspension = 'suspension';

    public function label(): string
    {
        return match ($this) {
            self::Appetite => 'Underwriting appetite',
            self::Rating => 'Temporary rating',
            self::QuoteBind => 'Quote and bind',
            self::Referral => 'Referral contacts',
            self::Documents => 'Documents and evidence',
            self::Commission => 'Commission or fee notice',
            self::Wording => 'Cover wording',
            self::Claims => 'Claims contact',
            self::Channel => 'Sales channel',
            self::Suspension => 'Suspension or expiry',
        };
    }
}
