<?php

namespace App\Integrations\Nvt;

use App\Support\Money;

/**
 * Reads the JSON shapes the taxi page already consumes.
 * A list of insurer results is kept in the order received.
 */
class NvtResponseReader
{
    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function quotes(array $payload): array
    {
        $schemes = $this->schemeRows($payload);

        if ($schemes !== []) {
            return $schemes;
        }

        $lists = [];

        foreach (['Content.Quotes', 'quotes', 'raw.Content.Quotes', 'raw.Content.QuoteResults'] as $path) {
            $value = $this->path($payload, $path);

            if (is_array($value) && array_is_list($value)) {
                $lists = $value;
                break;
            }
        }

        if ($lists === [] && is_array($payload['bestQuote'] ?? null)) {
            $lists = [$payload['bestQuote']];
        }

        $quoteId = $this->path($payload, 'Content.QuoteID') ?? $this->path($payload, 'raw.Content.QuoteID');
        $transactionId = $payload['TransactionID'] ?? null;
        $results = [];

        foreach ($lists as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quote = is_array($item['Quote'] ?? null) ? $item['Quote'] : $item;
            $insurer = $this->text($quote['insurer'] ?? $quote['Insurer'] ?? $quote['InsurerName'] ?? $quote['InsurerCode'] ?? null);
            $status = $this->status($quote['status'] ?? $quote['Status'] ?? $quote['AcceptDecline'] ?? null);
            $premium = $this->premium($quote['premium'] ?? $quote['Premium'] ?? null, $status);

            if ($insurer === null && $premium === null && $status === null) {
                continue;
            }

            $ownReference = $this->text($quote['Reference'] ?? $quote['quote_reference'] ?? $quote['QuoteReference'] ?? $quote['QuoteRef'] ?? null);

            $results[] = [
                'insurer' => $insurer ?? 'Unknown insurer',
                'premium' => $premium,
                'status' => $status ?? 'unspecified',
                'provider_status' => $this->text($quote['status'] ?? $quote['Status'] ?? $quote['AcceptDecline'] ?? null),
                'quote_id' => $ownReference ?? (is_scalar($quoteId) ? (string) $quoteId : null),
                'nvt_quote_id' => is_scalar($quoteId) ? (string) $quoteId : null,
                'transaction_id' => is_scalar($transactionId) ? (string) $transactionId : null,
                'scheme' => $this->text($quote['scheme'] ?? $quote['Scheme'] ?? $quote['SchemeName'] ?? null),
                'voluntary_excess' => Money::of($quote['voluntary_excess'] ?? $quote['VoluntaryExcess'] ?? $quote['VolExcess'] ?? null),
                'policy_excess' => Money::of($quote['policy_excess'] ?? $quote['PolicyExcess'] ?? $quote['Excess'] ?? null),
                'compulsory_excess' => Money::of($quote['compulsory_excess'] ?? $quote['CompulsoryExcess'] ?? null),
                'ipt' => Money::of($quote['ipt'] ?? $quote['IPT'] ?? $quote['Tax'] ?? null),
                'fees' => Money::of($quote['fees'] ?? $quote['Fees'] ?? $quote['Fee'] ?? null),
                'cover_type' => $this->text($quote['cover'] ?? $quote['Cover'] ?? $quote['CoverType'] ?? null),
                'reason_code' => $this->text($quote['reason_code'] ?? $quote['ReasonCode'] ?? $quote['DeclineCode'] ?? null),
                'reason' => $this->plain($quote['reason'] ?? $quote['Reason'] ?? $quote['DeclineReason'] ?? $quote['ReferralReason'] ?? $quote['ReasonText'] ?? $quote['StatusMessage'] ?? null),
                'expires_at' => $this->text($quote['expiry'] ?? $quote['Expiry'] ?? $quote['ExpiryDate'] ?? $quote['QuoteExpiry'] ?? null),
                'instructions' => $this->plain($quote['instructions'] ?? $quote['Instructions'] ?? $quote['UnderwritingInstructions'] ?? null),
                'extra' => $this->extra($quote),
            ];
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function providerMessage(array $payload): ?string
    {
        foreach (['Message', 'message', 'Error', 'error', 'StatusMessage', 'status_message'] as $key) {
            $text = $this->plain($payload[$key] ?? null);

            if ($text !== null) {
                return $text;
            }
        }

        return $this->plain($this->path($payload, 'Content.Message'));
    }

    /**
     * Optional cover returned once for the whole panel, not on each insurer.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{name: string, code: ?string, included: bool, premium: ?string, description: ?string}>
     */
    public function addons(array $payload): array
    {
        $items = $this->path($payload, 'Content.AddOns');

        if (! is_array($items)) {
            return [];
        }

        $addons = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $addon = is_array($item['AddOn'] ?? null) ? $item['AddOn'] : $item;
            $name = $this->text($addon['Name'] ?? $addon['name'] ?? null);

            if ($name === null) {
                continue;
            }

            $included = strtolower((string) $this->text($addon['Included'] ?? $addon['included'] ?? null));

            $addons[] = [
                'name' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5),
                'code' => $this->text($addon['Code'] ?? $addon['code'] ?? null),
                'included' => in_array($included, ['y', 'yes', 'true', '1'], true),
                'premium' => Money::of($addon['Premium'] ?? $addon['premium'] ?? null),
                'description' => $this->plain($addon['Description'] ?? $addon['description'] ?? null),
            ];
        }

        return $addons;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, ?string>
     */
    public function vehicle(array $payload): array
    {
        $result = $this->path($payload, 'Content.DLVAResult');

        if (! is_array($result)) {
            $result = $this->path($payload, 'Content.DVLAResult');
        }

        $result = is_array($result) ? $result : [];
        $vehicle = is_array($result['Vehicle'] ?? null) ? $result['Vehicle'] : [];
        $full = $this->nestedJson($result['FullResponse'] ?? null);
        $registration = is_array($full['DataItems']['VehicleRegistration'] ?? null) ? $full['DataItems']['VehicleRegistration'] : [];
        $history = is_array($full['DataItems']['VehicleHistory'] ?? null) ? $full['DataItems']['VehicleHistory'] : [];
        $colourChange = is_array($history['ColourChangeDetails'] ?? null) ? $history['ColourChangeDetails'] : [];
        $smmt = is_array($full['DataItems']['SmmtDetails'] ?? null) ? $full['DataItems']['SmmtDetails'] : [];

        return [
            'make' => $this->first($vehicle['Make'] ?? null, $registration['Make'] ?? null),
            'model' => $this->first($vehicle['Model'] ?? null, $registration['Model'] ?? null),
            'fuel' => $this->first($vehicle['FuelType'] ?? null, $registration['FuelType'] ?? null),
            'transmission' => $this->first($vehicle['Transmission'] ?? null, $registration['TransmissionType'] ?? null),
            'year' => $this->first($vehicle['YearOfRegistration'] ?? null, $registration['YearOfManufacture'] ?? null),
            'engine_size' => $this->first($vehicle['EngineSize'] ?? null, $registration['EngineCapacity'] ?? null),
            'abi_code' => $this->first($vehicle['ABICode'] ?? null, $registration['AbiBrokerNetCode'] ?? null),
            'body' => $this->first($vehicle['BodyType'] ?? null, $registration['BodyStyle'] ?? null, $vehicle['Body'] ?? null),
            'colour' => $this->first($registration['Colour'] ?? null, $colourChange['CurrentColour'] ?? null),
            'wheel_plan' => $this->text($registration['WheelPlan'] ?? null),
            'doors' => $this->first($vehicle['Doors'] ?? null, $smmt['NumberOfDoors'] ?? null),
            'seats' => $this->first($vehicle['Seats'] ?? null, $registration['SeatingCapacity'] ?? null),
            'imported' => $this->first($vehicle['Imported'] ?? null, $registration['Imported'] ?? null),
            'left_hand_drive' => $this->text($vehicle['LHD'] ?? null),
            'vehicle_class' => $this->first($vehicle['VehicleClass'] ?? null, $registration['VehicleClass'] ?? null),
            'status' => $this->text($payload['Status'] ?? null),
            'message' => $this->text($payload['Message'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{code: string, description: string, sequence: int}>
     */
    public function enumerations(array $payload): array
    {
        $items = $payload['enumerations'] ?? $this->path($payload, 'Content.Enumerations') ?? [];

        if (! is_array($items)) {
            return [];
        }

        $results = [];

        foreach ($items as $item) {
            if (! is_array($item) || ($item['DE_SHOW'] ?? 'Y') !== 'Y') {
                continue;
            }

            $code = $this->text($item['DE_CODE'] ?? null);
            $description = $this->text($item['DE_DESC'] ?? null);

            if ($code === null || $description === null) {
                continue;
            }

            $results[] = [
                'code' => $code,
                'description' => $description,
                'sequence' => (int) ($item['DE_SEQ'] ?? 0),
            ];
        }

        usort($results, fn (array $left, array $right): int => $left['sequence'] <=> $right['sequence']);

        return $results;
    }

    /**
     * Individual scheme rows are the insurer outcomes. The aggregate RESULT
     * premium and the vehicle-level copy of that total are not added again.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function schemeRows(array $payload): array
    {
        $rows = [];
        $walker = function (array $node) use (&$walker, &$rows): void {
            foreach ($node as $key => $value) {
                if (! is_array($value)) {
                    continue;
                }

                if (is_string($key) && strcasecmp($key, 'SCHEMERESULT') === 0) {
                    foreach (array_is_list($value) ? $value : [$value] as $item) {
                        if (! is_array($item)) {
                            continue;
                        }

                        $row = $this->schemeRow($item);

                        if ($row !== null) {
                            $rows[] = $row;
                        }
                    }

                    continue;
                }

                $walker($value);
            }
        };
        $walker($payload);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function schemeRow(array $item): ?array
    {
        $insurer = $this->text($item['RSS_INSURER'] ?? null);
        $status = $this->status($item['RSS_STATUS'] ?? null);
        $premium = $this->premium($item['RSS_PREMIUM'] ?? null, $status);

        if ($insurer === null && $premium === null && $status === null) {
            return null;
        }

        return [
            'insurer' => $insurer ?? 'Unknown insurer',
            'premium' => $premium,
            'status' => $status ?? 'unspecified',
            'provider_status' => $this->text($item['RSS_STATUS'] ?? null),
            'quote_id' => $this->text($item['RSS_REFERENCE'] ?? null),
            'scheme' => $this->text($item['RSS_SCHEMENAME'] ?? null),
            'voluntary_excess' => Money::of($item['RSS_VOLXS'] ?? null),
            'policy_excess' => Money::of($item['RSS_POLXS'] ?? null),
            'compulsory_excess' => null,
            'ipt' => Money::of($item['RSS_INSPREMTAX'] ?? null),
            'fees' => Money::of($item['RSS_FEE'] ?? null),
            'cover_type' => null,
            'reason_code' => null,
            'reason' => $this->plain($item['RSS_STATUSMESSAGE'] ?? $item['RSS_REFERRAL'] ?? null),
            'expires_at' => $this->text($item['RSS_QUOTEEXPIRYDATETIME'] ?? null),
            'instructions' => null,
            'extra' => [],
            'source' => $this->schemeSource($item),
        ];
    }

    /**
     * Scalar scheme values that the named columns above do not already keep.
     * The NVT request is unchanged. This only retains the response.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, string>
     */
    private function schemeSource(array $item): array
    {
        $kept = [
            'RSS_INSURER', 'RSS_STATUS', 'RSS_PREMIUM', 'RSS_REFERENCE', 'RSS_SCHEMENAME',
            'RSS_VOLXS', 'RSS_POLXS', 'RSS_INSPREMTAX', 'RSS_FEE', 'RSS_STATUSMESSAGE',
            'RSS_REFERRAL', 'RSS_QUOTEEXPIRYDATETIME',
        ];
        $source = [];

        foreach ($item as $key => $value) {
            if (! is_string($key) || in_array($key, $kept, true)) {
                continue;
            }

            $text = $this->text($value);

            if ($text !== null) {
                $source[$key] = $text;
            }
        }

        return $source;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function path(array $payload, string $path): mixed
    {
        $value = $payload;

        foreach (explode('.', $path) as $part) {
            if (! is_array($value) || ! array_key_exists($part, $value)) {
                return null;
            }

            $value = $value[$part];
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function nestedJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function first(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $text = $this->text($value);

            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function plain(mixed $value): ?string
    {
        $text = $this->text($value);

        if ($text === null) {
            return null;
        }

        $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, string>
     */
    private function extra(array $item): array
    {
        $known = [
            'insurer', 'Insurer', 'InsurerName', 'InsurerCode', 'premium', 'Premium',
            'status', 'Status', 'AcceptDecline', 'Reference', 'quote_reference', 'QuoteReference',
            'QuoteRef', 'scheme', 'Scheme', 'SchemeName', 'voluntary_excess',
            'VoluntaryExcess', 'VolExcess', 'policy_excess', 'PolicyExcess', 'Excess',
            'compulsory_excess', 'CompulsoryExcess', 'ipt', 'IPT', 'Tax', 'fees', 'Fees', 'Fee',
            'cover', 'Cover', 'CoverType', 'reason_code', 'ReasonCode', 'DeclineCode',
            'reason', 'Reason', 'DeclineReason', 'ReferralReason', 'ReasonText',
            'expiry', 'Expiry', 'ExpiryDate', 'QuoteExpiry', 'instructions', 'Instructions',
            'UnderwritingInstructions',
        ];
        $extra = [];

        foreach ($item as $key => $value) {
            if (in_array($key, $known, true) || ! is_scalar($value)) {
                continue;
            }

            $text = $this->text($value);

            if ($text !== null) {
                $extra[(string) $key] = $text;
            }
        }

        return $extra;
    }

    private function status(mixed $value): ?string
    {
        $text = strtolower((string) $this->text($value));

        return match ($text) {
            'quoted', 'quote', 'accept', 'accepted', 'complete' => 'quoted',
            'referred', 'refer' => 'referred',
            'declined', 'decline', 'filter decline' => 'declined',
            '' => null,
            default => $text,
        };
    }

    private function premium(mixed $amount, ?string $status): ?string
    {
        $premium = Money::of($amount);

        if ($premium === '0.00' && ! in_array($status, ['quoted', 'referred'], true)) {
            return null;
        }

        return $premium;
    }
}
