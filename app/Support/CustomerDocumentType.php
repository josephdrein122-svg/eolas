<?php

namespace App\Support;

class CustomerDocumentType
{
    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'licence_front' => 'Driving licence — front',
            'licence_back' => 'Driving licence — back',
            'licence_summary' => 'Licence summary',
            'ncb_proof' => 'Proof of no claim bonus',
            'insurer_quotation' => 'Insurer quotation',
            'other' => 'Other',
        ];
    }

    public static function label(?string $kind): string
    {
        return self::options()[$kind] ?? 'Document';
    }

    public static function code(?string $kind): string
    {
        return match ($kind) {
            'licence_front' => 'LF',
            'licence_back' => 'LB',
            'licence_summary' => 'LS',
            'ncb_proof' => 'NCB',
            'insurer_quotation' => 'IQ',
            default => 'DOC',
        };
    }
}
