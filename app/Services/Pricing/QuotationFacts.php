<?php

namespace App\Services\Pricing;

use App\Models\Quotation;
use App\Services\Commercial\PostcodePattern;
use Illuminate\Support\Carbon;

/**
 * Risk facts already stored on a quotation. Nothing here calls an insurer.
 */
class QuotationFacts
{
    public function __construct(
        public string $brandId,
        public ?string $productCode,
        public ?string $postcode,
        public ?string $postcodeDistrict,
        public ?int $driverAge,
        public ?int $licenceYears,
        public ?string $occupation,
        public ?string $claims,
        public ?string $convictions,
        public ?int $ncbYears,
        public ?string $licensingAuthority,
        public ?int $vehicleAge,
        public ?int $vehicleValue,
        public string $asOf,
    ) {}

    public static function from(Quotation $quotation): self
    {
        $quotation->loadMissing('latestVersion', 'customer.addresses', 'product');
        $answers = [];

        foreach ($quotation->latestVersion?->proposal_data['answers'] ?? [] as $section) {
            if (is_array($section)) {
                $answers = array_merge($answers, $section);
            }
        }

        $postcode = self::text($answers['overnight_postcode'] ?? null)
            ?? self::text($answers['postcode'] ?? null)
            ?? self::text($quotation->customer?->addresses?->sortByDesc('created_at')->first()?->postcode);
        $born = self::text($answers['date_of_birth'] ?? null) ?? $quotation->customer?->date_of_birth?->toDateString();
        $asOf = $quotation->inception_date?->toDateString() ?? now()->toDateString();
        $year = self::text($answers['year'] ?? null);

        return new self(
            brandId: (string) $quotation->brand_id,
            productCode: $quotation->product?->code,
            postcode: $postcode,
            postcodeDistrict: $postcode === null ? null : PostcodePattern::district($postcode),
            driverAge: self::years($born, $asOf),
            licenceYears: self::years(self::text($answers['licence_date'] ?? null), $asOf),
            occupation: self::text($answers['occupation'] ?? null),
            claims: self::yesNo($answers['claims'] ?? null),
            convictions: self::yesNo($answers['convictions'] ?? null),
            ncbYears: self::whole($answers['ncb_years'] ?? null),
            licensingAuthority: self::text($answers['licensing_authority'] ?? null),
            vehicleAge: self::vehicleAge($year, $asOf),
            vehicleValue: self::whole($answers['vehicle_value'] ?? $answers['estimated_value'] ?? null),
            asOf: $asOf,
        );
    }

    /**
     * @return array<string, string|int|null>
     */
    public function listed(): array
    {
        return [
            'postcode' => $this->postcode,
            'postcode_district' => $this->postcodeDistrict,
            'driver_age' => $this->driverAge,
            'licence_years' => $this->licenceYears,
            'occupation' => $this->occupation,
            'claims' => $this->claims,
            'convictions' => $this->convictions,
            'ncb_years' => $this->ncbYears,
            'licensing_authority' => $this->licensingAuthority,
            'vehicle_age' => $this->vehicleAge,
            'vehicle_value' => $this->vehicleValue,
            'product' => $this->productCode,
            'as_of' => $this->asOf,
        ];
    }

    private static function yesNo(mixed $value): ?string
    {
        $text = mb_strtolower((string) self::text($value));

        return in_array($text, ['yes', 'no', 'y', 'n'], true) ? (str_starts_with($text, 'y') ? 'yes' : 'no') : null;
    }

    private static function whole(mixed $value): ?int
    {
        $text = self::text($value);

        if ($text === null || ! is_numeric($text)) {
            return null;
        }

        return (int) round((float) $text);
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private static function years(?string $born, string $asOf): ?int
    {
        if ($born === null) {
            return null;
        }

        try {
            return Carbon::parse($born)->diff(Carbon::parse($asOf))->y;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function vehicleAge(?string $year, string $asOf): ?int
    {
        if ($year === null || preg_match('/^\d{4}$/', $year) !== 1) {
            return null;
        }

        return (int) substr($asOf, 0, 4) - (int) $year;
    }
}
