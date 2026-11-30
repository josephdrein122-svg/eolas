<?php

namespace App\Enums;

enum ESignPackStatus: string
{
    case Draft = 'draft';
    case ReadyForSigning = 'ready_for_signing';
    case AwaitingSignature = 'awaiting_signature';
    case Signed = 'signed';
    case NeedsCorrection = 'needs_correction';
    case Expired = 'expired';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ReadyForSigning => 'Ready for signing',
            self::AwaitingSignature => 'Awaiting signature',
            self::Signed => 'Signed',
            self::NeedsCorrection => 'Needs correction',
            self::Expired => 'Expired',
            self::Revoked => 'Revoked',
        };
    }
}
