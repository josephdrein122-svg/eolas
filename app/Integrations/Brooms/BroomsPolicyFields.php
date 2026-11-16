<?php

namespace App\Integrations\Brooms;

use App\Models\InsurancePolicy;
use App\Models\QuoteVersion;

/**
 * Copies stored customer, proposal and premium values into the observed
 * create-brooms fields. A field with no stored value stays empty.
 */
class BroomsPolicyFields
{
    public function __construct(private OpenInterchangeBrandCode $brandCodes) {}

    /**
     * @return array{0: array<string, string>, 1: array<string, array<string, string>>}
     */
    public function forPolicy(InsurancePolicy $policy): array
    {
        $policy->loadMissing([
            'customer.addresses',
            'customer.brand',
            'product',
            'insurer',
            'quotation.latestVersion',
            'quotation.externalReferences',
        ]);

        $customer = $policy->customer;
        $address = $customer?->addresses->first();
        $proposal = $policy->quotation?->latestVersion?->proposal_data;
        $proposal = is_array($proposal) ? $proposal : [];
        $answers = $this->answers($proposal);
        $version = $policy->quotation?->latestVersion;
        $inception = $this->date($policy->inception_date);
        $marketing = is_array($proposal['marketing'] ?? null) ? $proposal['marketing'] : [];
        $forenames = $this->text($customer?->first_name);
        $surname = $this->text($customer?->last_name);
        $name = trim($forenames.' '.$surname);

        if ($name === '') {
            $name = trim((string) ($customer?->display_name ?? ''));
        }

        $client = [
            'refno' => '',
            'agent' => '',
            'name' => $name,
            'addr1' => $this->text($address?->line_1),
            'addr2' => $this->text($address?->line_2),
            'addr3' => $this->text($address?->city),
            'addr4' => '',
            'pcode' => $this->text($address?->postcode),
            'tel' => $this->text($customer?->phone),
            'email' => $this->text($customer?->email),
            'title' => $this->text($customer?->title),
            'forenames' => $forenames,
            'dob' => $this->date($customer?->date_of_birth),
            'sex' => '',
            'mar' => '',
        ];

        $bpy = [
            'Brand' => $this->text($this->brandCodes->forBrand($customer?->brand)),
            'Idat' => $inception,
            'Insco' => $this->text($policy->insurer?->name),
            'UltIns01' => '',
            'Cust.Class' => '',
        ];

        $gd = [
            'Dpc.date1' => $inception,
            'Mktc.date1' => $inception,
            'Sms.consent' => $this->consent($marketing, 'sms'),
            'Sms.request' => $inception,
            'Email.consent' => $this->consent($marketing, 'email', $answers, 'marketing_email'),
            'Email.request' => $inception,
            'Tel.consent' => $this->consent($marketing, 'phone'),
            'Tel.request' => $inception,
            'Post.consent' => $this->consent($marketing, 'post'),
            'Post.request' => $inception,
        ];

        $dc = [
            'Paid.amt' => $this->text($version?->total),
            'Paymethod' => '',
            'Card.paid' => '',
            'Use.pf' => '',
            'Settle.charge' => '',
        ];

        $shared = [
            'bpy' => $bpy,
            'GD' => $gd,
            'DC' => $dc,
        ];

        $product = $policy->product->code === 'wedding'
            ? $this->wedding($proposal, $answers, $client, $surname, $inception, $policy)
            : $this->gap($proposal, $answers, $client, $surname, $version, $inception);

        return [$client, array_merge($shared, $product)];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $answers
     * @param  array<string, string>  $client
     * @return array<string, array<string, string>>
     */
    private function gap(array $proposal, array $answers, array $client, string $surname, ?QuoteVersion $version, string $inception): array
    {
        $makeModel = trim(implode(' ', array_filter([
            $this->first($proposal['make'] ?? null, $answers['make'] ?? null),
            $this->first($proposal['model'] ?? null, $answers['model'] ?? null),
        ], fn (string $part): bool => $part !== '')));

        $registration = $this->first($proposal['registration'] ?? null, $answers['registration'] ?? null);
        $year = $this->first($proposal['year'] ?? null, $answers['year'] ?? null);
        $purchaseDate = $this->date($this->first($proposal['purchase_date'] ?? null, $answers['purchase_date'] ?? null));
        $purchasePrice = $this->first($proposal['purchase_price'] ?? null, $answers['purchase_price'] ?? null);
        $coverType = $this->first($proposal['cover_type'] ?? null, $answers['cover_type'] ?? null);

        return [
            'GAPQ' => [
                'Type' => '',
                'Reg' => $registration,
                'Makemodel' => $makeModel,
                'Enginesize' => $this->first($proposal['engine_size'] ?? null, $answers['engine_size'] ?? null),
                'Year' => $year,
                'Fuel' => $this->first($proposal['fuel'] ?? null, $answers['fuel'] ?? null),
                'Gears' => $this->text($proposal['gears'] ?? null),
                'Price' => $purchasePrice,
                'Price2' => '',
                'Mileage' => $this->first($proposal['mileage'] ?? null, $answers['mileage'] ?? null),
                'Date' => $purchaseDate,
                'Type2' => '',
                'Covertype' => $coverType,
                'Origin' => '',
                'wonderref' => '',
                'Firstname' => $client['forenames'],
                'Lastname' => $this->first($surname, $answers['last_name'] ?? null),
                'Payment' => '',
                'Address1' => $client['addr1'],
            ],
            'BFH' => [
                'Ac.holder' => '',
                'Ac.number' => '',
                'Sort.code' => '',
                'Ac.title' => $client['title'],
                'Ac.forenames' => $client['forenames'],
                'Ac.surname' => $surname,
                'Ac.addr1' => $client['addr1'],
                'Ac.addr2' => $client['addr2'],
                'Ac.addr3' => $client['addr3'],
                'Ac.addr4' => '',
                'Ac.pcode' => $client['pcode'],
                'Ac.holder.dob' => '',
                'Ac.mobile' => '',
                'Bank.addr1' => '',
                'Bank.addr2' => '',
                'Bank.addr3' => '',
                'Bank.addr4' => '',
                'Bank.pcode' => '',
                'Bank.name' => '',
            ],
            'GAPP' => [
                'Poltype' => '',
                'Covertype' => $coverType,
                'Reg' => $registration,
                'Year' => $year,
                'Purchasedate' => $purchaseDate,
                'Purchaseprice' => $purchasePrice,
                'Indemnity' => $this->text($proposal['indemnity_limit'] ?? null),
                'Policyterm' => $this->first($proposal['term_years'] ?? null, $answers['term_years'] ?? null),
                'Net' => $this->text($version?->net_premium),
                'Comm' => $this->text($version?->commission),
                'IPT' => $this->text($version?->ipt),
                'Total' => '',
                'Fee' => $this->text($version?->fees),
                'Grandtotal' => $this->text($version?->total),
                'Startdate' => $inception,
                'LPGpolnum' => '',
                'Discount' => '',
            ],
            'EARN' => [
                'Date' => $inception,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $answers
     * @param  array<string, string>  $client
     * @return array<string, array<string, string>>
     */
    private function wedding(array $proposal, array $answers, array $client, string $surname, string $inception, InsurancePolicy $policy): array
    {
        $ceremony = $this->group($proposal, 'ceremony');
        $reception = $this->group($proposal, 'reception');
        $partner = $this->group($proposal, 'partner');
        $cover = $this->group($proposal, 'cover');
        $purchaser = $this->group($proposal, 'purchaser');

        return [
            'WEDI' => [
                'Ceremonyname' => $this->first($ceremony['name'] ?? null, $answers['venue_name'] ?? null),
                'Ceremonypcode' => $this->first($ceremony['postcode'] ?? null, $answers['venue_postcode'] ?? null),
                'Ceremonydate' => $this->date($this->first($ceremony['date'] ?? null, $answers['ceremony_date'] ?? null)),
                'Receptionname' => $this->text($reception['name'] ?? null),
                'Receptionpcode' => $this->text($reception['postcode'] ?? null),
                'Receptiondate' => $this->date($reception['date'] ?? null),
                'Part1firstname' => $this->first($client['forenames'], $answers['first_name'] ?? null),
                'Part1surname' => $this->first($surname, $answers['last_name'] ?? null),
                'Part1dob' => $this->first($client['dob'], $this->date($answers['date_of_birth'] ?? null)),
                'Part2firstname' => $this->first($partner['first_name'] ?? null, $answers['partner_first_name'] ?? null),
                'Part2surname' => $this->first($partner['last_name'] ?? null, $answers['partner_last_name'] ?? null),
                'Part2dob' => $this->date($partner['date_of_birth'] ?? null),
                'Gppart1' => '',
                'Gppart2' => '',
                'Type' => $this->first($ceremony['type'] ?? null, $answers['ceremony_type'] ?? null),
                'Where' => '',
                'Relationship' => $this->text($purchaser['relationship'] ?? null),
                'Country' => '',
                'Add1' => $client['addr1'],
                'Add2' => $client['addr2'],
                'Pcode' => $client['pcode'],
                'Tel3' => $client['tel'],
                'Part1email' => $client['email'],
                'Tel4' => $this->text($partner['phone'] ?? null),
                'Part2email' => $this->text($partner['email'] ?? null),
                'Guest2' => $this->first($ceremony['guests'] ?? null, $answers['guests'] ?? null),
            ],
            'WEDD' => [
                'Optselect1' => '',
                'Optselect2' => '',
                'Optselect3' => '',
                'Banding' => $this->first($cover['level'] ?? null, $answers['cover_level'] ?? null),
                'Quoteref2' => $this->quoteReference($policy),
                'Source' => '',
                'Liabilitytype' => '',
                'Marqdays' => '',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function answers(array $proposal): array
    {
        $flat = [];

        foreach ($proposal['answers'] ?? [] as $step) {
            if (is_array($step)) {
                $flat = array_merge($flat, $step);
            }
        }

        return $flat;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function group(array $proposal, string $key): array
    {
        $value = $proposal[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    private function quoteReference(InsurancePolicy $policy): string
    {
        $reference = $policy->quotation?->externalReferences
            ->first(fn ($item): bool => $item->external_type === 'quote');

        return $this->text($reference?->external_id ?: $policy->quotation?->reference);
    }

    /**
     * @param  array<string, mixed>  $marketing
     * @param  array<string, mixed>  $answers
     */
    private function consent(array $marketing, string $key, array $answers = [], ?string $answerKey = null): string
    {
        if (array_key_exists($key, $marketing)) {
            return $this->yesNo($marketing[$key]);
        }

        if ($answerKey !== null && array_key_exists($answerKey, $answers)) {
            return $this->yesNo($answers[$answerKey]);
        }

        return '';
    }

    private function yesNo(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return match (strtolower($this->text($value))) {
            'yes', 'y', 'true', '1' => 'Yes',
            'no', 'n', 'false', '0' => 'No',
            default => '',
        };
    }

    private function date(mixed $value): string
    {
        return (new BroomsXmlBuilder)->scalar($value);
    }

    private function text(mixed $value): string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return '';
        }

        return trim((string) $value);
    }

    private function first(mixed ...$values): string
    {
        foreach ($values as $value) {
            $text = $this->text($value);

            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }
}
