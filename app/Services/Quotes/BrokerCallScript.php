<?php

namespace App\Services\Quotes;

use App\Models\BrandSetting;
use App\Models\CustomerAddress;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;

class BrokerCallScript
{
    public const SETTING = 'call_scripts';

    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return [
            'outbound' => 'Outbound call',
            'customer' => 'Customer',
            'history' => 'History',
            'ncb' => 'No-claims bonus',
            'consent' => 'Data consent',
            'credit' => 'Credit checks',
            'premium' => 'Premium delivery',
        ];
    }

    /**
     * Tokens a brokerage can place in a script. The value is filled from the quotation when an agent reads it.
     *
     * @return array<string, string>
     */
    public function tokens(): array
    {
        return [
            'customer_name' => 'Policyholder name',
            'date_of_birth' => 'Policyholder date of birth',
            'address' => 'First line of the address',
            'postcode' => 'Postcode',
            'registration' => 'Registration',
            'email' => 'Email address',
            'cover' => 'Level of cover',
            'insurer' => 'Selected insurer',
            'scheme' => 'Scheme',
            'excess' => 'Policy excess',
            'windscreen_excess' => 'Windscreen excess',
            'premium' => 'Customer price',
            'insurer_premium' => 'Insurer premium',
            'ipt' => 'Insurance premium tax on the selected price',
            'discount' => 'Discount',
            'fee' => 'Broker fee shown in Eòlas',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return [
            'outbound' => "On outbound calls, if contact has not been made in the last 30 days.\n\nWe are authorised and regulated by the Financial Conduct Authority and our phone calls are recorded for training and monitoring purposes. Details on how we hold and use your data can be found in our full terms of business. Any information not disclosed, or given incorrectly may affect your premium and may mean that all or part of any claim may not be paid or render your policy invalid.",
            'customer' => 'Before we proceed to purchase, we are required by your insurers to validate the information you have provided online.',
            'history' => "Thinking back over the last 5 years, have you had any car accidents, claims, vehicle damage, thefts, or other motoring incidents, whether they were your fault or not? Please let us know about anything you can remember, even if you're unsure whether it needs to be declared. If no: “That’s excellent to hear, most of our drivers have had a claim purely due to the mileage they do each year.”\n\nThinking back over the last 5 years, have you received any driving convictions, penalty points, fixed penalties, fines, disqualifications, or do you have any motoring prosecutions pending? Please let us know about anything you can remember, even if you're unsure whether it needs to be declared. If no: “So you haven’t had any speeding fines or other penalty points added to the licence in the past 5 years?”\n\nHad any criminal convictions or have any prosecutions pending?\n\nHad insurance declined, cancelled, voided or any special terms imposed?\n\nEver been declared bankrupt, subject to bankruptcy proceedings or had any CCJs or IVAs?",
            'ncb' => "Do you have any no claims bonus?\n\nCan you confirm if the no claims bonus is valid and earned on a {{cover}} policy and in your name?\n\nWhen was it last used on an insurance policy? To be eligible, the No Claims Bonus must have been in use within the last 2 years. If Collingwood, it must have been in use in the last 12 months. If Trident, it must be valid within the last 30 days.\n\nIntro bonuses, taxi: you must not use your no claims bonus on both a private car and a taxi policy. Is your no claims bonus less than 2 years old? A private car bonus gives an introductory discount only and is not converted to a private or public hire bonus if the policy is cancelled or expires.\n\nDo you want to protect your no claims? If yes: NCB protection does not protect the overall price of your insurance policy. The price of insurance may increase following an accident even if you were not at fault.",
            'consent' => 'Are you happy for us to contact you in the future via telephone, email or SMS to see if we are competitive on your other insurance policies? You can choose to remove consent at any time. Confirm the contact details.',
            'credit' => 'To ensure our insurers and credit providers have the necessary facts to assess your insurance risk, verify your identity, help prevent fraud and provide you with the best premium, they may obtain information from third parties. This search will appear on your credit report as a soft search and will be visible to other credit providers. We may exchange your information through various databases at quote stage. For more information you can refer to our privacy notice.',
            'premium' => "Exclusions of policy\nBenefits of policy\nLevel of cover: {{cover}}\nName of insurer: {{insurer}}\nPolicy excess: {{excess}}\nWindscreen excess: {{windscreen_excess}}\nThe total price including insurance premium tax at 12% and our administration fee or discount of {{discount}} is {{premium}}.\n\nRiviera Max only: the total price including insurance premium tax at 12% and our administration fee or discount of {{discount}} and your telematics device is {{premium}}.\n\nKinetiQ Drive only: KinetiQ Drive is an app-based solution. This policy requires you to install the app on your mobile and install the Wedge device to your vehicle. Failure to do so could result in the policy being cancelled.",
        ];
    }

    /**
     * @return array<string, string>
     */
    public function forBrand(?string $brandId = null): array
    {
        $brandId ??= Context::get('brand_id');
        $stored = [];

        if (is_string($brandId) && $brandId !== '') {
            $value = BrandSetting::query()->where('brand_id', $brandId)->where('key', self::SETTING)->value('value');
            $stored = is_array($value) ? $value : [];
        }

        $scripts = [];

        foreach ($this->defaults() as $key => $default) {
            $scripts[$key] = is_string($stored[$key] ?? null) ? $stored[$key] : $default;
        }

        return $scripts;
    }

    /**
     * @param  array<string, string>  $scripts
     */
    public function save(string $brandId, array $scripts): void
    {
        $current = $this->forBrand($brandId);
        $value = [];

        foreach (array_keys($this->defaults()) as $key) {
            $value[$key] = array_key_exists($key, $scripts)
                ? trim((string) $scripts[$key])
                : $current[$key];
        }

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => self::SETTING],
            ['value' => $value],
        );
    }

    /**
     * @param  array<string, string>  $values
     */
    public function render(string $body, array $values): string
    {
        if ($values === []) {
            return $body;
        }

        $known = $this->tokens();

        return (string) preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/', function (array $match) use ($known, $values): string {
            $key = $match[1];

            if (! array_key_exists($key, $known)) {
                return $match[0];
            }

            $value = trim((string) ($values[$key] ?? ''));

            return $value !== '' ? $value : 'Not recorded';
        }, $body);
    }

    /**
     * @param  array<string, mixed>|null  $sections
     * @return array<string, string>
     */
    public function values(Quotation $quotation, ?InsurerQuoteSelection $selection = null, ?array $sections = null): array
    {
        $quotation->loadMissing(['customer.addresses', 'latestVersion', 'product']);
        $customer = $quotation->customer;
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $motor = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $answers = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];
        $answer = function (string $section, string $name) use ($answers, $motor): string {
            $fromSection = is_array($answers[$section] ?? null) ? trim((string) ($answers[$section][$name] ?? '')) : '';

            return $fromSection !== '' ? $fromSection : trim((string) ($motor[$name] ?? ''));
        };
        $address = $customer?->addresses->first(fn (CustomerAddress $row): bool => filled($row->line_1));
        $snapshot = is_array($selection?->snapshot) ? $selection->snapshot : [];
        $adjustment = is_array($snapshot['adjustment'] ?? null) ? $snapshot['adjustment'] : [];
        $option = $selection?->option;
        $response = $option instanceof InsurerQuoteOption && is_array($option->response_data) ? $option->response_data : [];
        $shown = is_string($snapshot['customer_total'] ?? null) ? $snapshot['customer_total'] : (string) ($selection?->annual_premium ?? '');
        $insurerPremium = is_string($snapshot['total'] ?? null) ? $snapshot['total'] : (string) ($option?->total ?? $selection?->annual_premium ?? '');
        $scheme = trim((string) ($response['scheme'] ?? $snapshot['scheme'] ?? ''));
        $windscreen = trim((string) ($response['windscreen_excess'] ?? $response['windscreen'] ?? ''));

        return [
            'customer_name' => trim((string) ($customer?->display_name ?? '')),
            'date_of_birth' => $customer?->date_of_birth?->format('d/m/Y') ?? $this->date($answer('driver', 'date_of_birth') ?: $answer('about', 'date_of_birth')),
            'address' => $answer('address', 'address_line_1') ?: trim((string) ($address?->line_1 ?? '')),
            'postcode' => $answer('address', 'postcode') ?: trim((string) ($address?->postcode ?? '')),
            'registration' => $answer('vehicle', 'registration'),
            'email' => trim((string) ($customer?->email ?? '')),
            'cover' => $this->optionLabel(
                $sections,
                'cover',
                ['cover_required', 'cover_type'],
                $answer('cover', 'cover_required') ?: $answer('cover', 'cover_type') ?: trim((string) ($option?->cover_type ?? '')),
            ),
            'insurer' => trim((string) ($selection?->insurer_name ?? '')),
            'scheme' => $scheme,
            'excess' => $this->amount($selection?->excess),
            'windscreen_excess' => $this->amount($windscreen),
            'premium' => $this->amount($shown),
            'insurer_premium' => $this->amount($insurerPremium),
            'ipt' => $this->amount($option?->ipt),
            'discount' => $this->amount($adjustment['commission_discount'] ?? null),
            'fee' => $this->amount($adjustment['broker_charge'] ?? null),
        ];
    }

    /**
     * The premium card the agent reads after a quote is selected.
     *
     * @param  array<string, string>  $values
     * @return array{rows: list<array{label: string, value: string, wide: bool}>, price: string, figure: string, conditional: array{title: string, body: string}|null}
     */
    public function premiumCard(string $script, array $values, Quotation $quotation, ?InsurerQuoteSelection $selection): array
    {
        $shown = trim($values['premium'] ?? '');
        $policy = $this->policyTerms($quotation, $selection);
        $parts = $this->premiumParts($script);
        $haystack = strtolower(trim(($values['insurer'] ?? '').' '.($values['scheme'] ?? '')));
        $conditional = null;

        if (str_contains($haystack, 'kinetiq') && $parts['kinetiq'] !== '') {
            $conditional = ['title' => 'KinetiQ Drive only', 'body' => $parts['kinetiq']];
        } elseif ((str_contains($haystack, 'riviera max') || str_contains($haystack, 'rivieramax')) && $parts['riviera'] !== '') {
            $conditional = ['title' => 'Riviera Max only', 'body' => $parts['riviera']];
        }

        $price = $parts['price'];

        if ($price === '') {
            $price = 'The total price is '.($shown !== '' ? $shown : 'Not recorded').'.';
        }

        return [
            'rows' => [
                ['label' => 'Name of insurer', 'value' => $this->recorded($values['insurer'] ?? ''), 'wide' => false],
                ['label' => 'Level of cover', 'value' => $this->recorded($values['cover'] ?? ''), 'wide' => false],
                ['label' => 'Policy excess', 'value' => $this->recorded($values['excess'] ?? ''), 'wide' => false],
                ['label' => 'Windscreen excess', 'value' => $this->recorded($values['windscreen_excess'] ?? ''), 'wide' => false],
                ['label' => 'Exclusions of policy', 'value' => $policy['exclusions'], 'wide' => true],
                ['label' => 'Benefits of policy', 'value' => $policy['benefits'], 'wide' => true],
            ],
            'price' => $price,
            'figure' => $shown !== '' ? $shown : 'Not recorded',
            'conditional' => $conditional,
        ];
    }

    /**
     * @param  array<string, string>|null  $values
     * @return array{policyholder: list<array{label: string, value: string}>, third_party: list<array{label: string, value: string}>}
     */
    public function dpa(Quotation $quotation, ?array $values = null): array
    {
        $values ??= $this->values($quotation);
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $drivers = is_array($proposal['motor_risk']['additional_drivers'] ?? null) ? $proposal['motor_risk']['additional_drivers'] : [];
        $third = [];

        foreach ($drivers as $driver) {
            if (! is_array($driver)) {
                continue;
            }

            $name = trim((string) ($driver['name'] ?? trim(((string) ($driver['first_name'] ?? '')).' '.((string) ($driver['surname'] ?? '')))));
            $born = $this->date((string) ($driver['date_of_birth'] ?? ''));

            if ($name === '' && $born === '') {
                continue;
            }

            $third[] = ['label' => 'Third party full name', 'value' => $name !== '' ? $name : 'Not recorded'];
            $third[] = ['label' => 'Third party date of birth', 'value' => $born !== '' ? $born : 'Not recorded'];
        }

        if ($third === []) {
            $third = [
                ['label' => 'Third party full name', 'value' => 'Not recorded'],
                ['label' => 'Third party date of birth', 'value' => 'Not recorded'],
            ];
        }

        $address = $values['address'] !== '' ? $values['address'] : $values['postcode'];

        return [
            'policyholder' => [
                ['label' => 'Full name', 'value' => $values['customer_name'] !== '' ? $values['customer_name'] : 'Not recorded'],
                ['label' => 'Date of birth', 'value' => $values['date_of_birth'] !== '' ? $values['date_of_birth'] : 'Not recorded'],
                ['label' => 'First line of address or postcode', 'value' => $address !== '' ? $address : 'Not recorded'],
                ['label' => 'Registration number', 'value' => $values['registration'] !== '' ? $values['registration'] : 'Not recorded'],
                ['label' => 'Email address', 'value' => $values['email'] !== '' ? $values['email'] : 'Not recorded'],
            ],
            'third_party' => $third,
        ];
    }

    /**
     * Exclusions recorded on this quotation come first. Scheme benefits and the scheme's written exclusions are used when the quotation itself has none.
     *
     * @return array{exclusions: string, benefits: string}
     */
    private function policyTerms(Quotation $quotation, ?InsurerQuoteSelection $selection): array
    {
        $option = $selection?->option;
        $quoted = $option instanceof InsurerQuoteOption ? $this->listed($option->exclusions) : '';
        $entry = $this->schemeEntry($quotation, $selection);
        $benefits = trim((string) ($entry?->benefits ?? ''));
        $written = '';

        foreach (is_array($entry?->details) ? $entry->details : [] as $items) {
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $label = trim((string) ($item['label'] ?? ''));
                $value = trim((string) ($item['value'] ?? ''));

                if ($value !== '' && strcasecmp($label, 'Exclusions / extra information') === 0) {
                    $written = $value;
                }
            }
        }

        return [
            'exclusions' => $this->recorded($quoted !== '' ? $quoted : $written),
            'benefits' => $this->recorded($benefits),
        ];
    }

    private function schemeEntry(Quotation $quotation, ?InsurerQuoteSelection $selection): ?InsurerMatrixEntry
    {
        $product = $quotation->product?->code;
        $insurer = trim((string) ($selection?->insurer_name ?? ''));
        $scheme = trim((string) (is_array($selection?->snapshot) ? ($selection->snapshot['scheme'] ?? '') : ''));

        if (! is_string($product) || $product === '' || ($insurer === '' && $scheme === '')) {
            return null;
        }

        return InsurerMatrixEntry::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', $product)
            ->where(function ($query) use ($insurer, $scheme): void {
                if ($scheme !== '') {
                    $query->orWhereRaw('LOWER(scheme_label) = ?', [strtolower($scheme)])
                        ->orWhereRaw('LOWER(name) = ?', [strtolower($scheme)]);
                }

                if ($insurer !== '') {
                    $query->orWhereRaw('LOWER(insurer_label) = ?', [strtolower($insurer)])
                        ->orWhereRaw('LOWER(name) = ?', [strtolower($insurer)]);
                }
            })
            ->first();
    }

    /**
     * @return array{price: string, riviera: string, kinetiq: string}
     */
    private function premiumParts(string $script): array
    {
        $parts = preg_split('/\n\s*(?=Riviera Max only:|KinetiQ Drive only:)/i', trim($script)) ?: [];
        $main = trim((string) array_shift($parts));
        $riviera = '';
        $kinetiq = '';

        foreach ($parts as $part) {
            $part = trim((string) $part);

            if (stripos($part, 'Riviera Max only:') === 0) {
                $riviera = trim(substr($part, strlen('Riviera Max only:')));
            }

            if (stripos($part, 'KinetiQ Drive only:') === 0) {
                $kinetiq = trim(substr($part, strlen('KinetiQ Drive only:')));
            }
        }

        $kept = [];

        foreach (preg_split("/\n+/", $main) ?: [] as $line) {
            $line = trim((string) $line);

            if ($line === '' || preg_match('/^(Exclusions of policy|Benefits of policy|Level of cover:|Name of insurer:|Policy excess:|Windscreen excess:)/i', $line) === 1) {
                continue;
            }

            $kept[] = $line;
        }

        return [
            'price' => trim(implode("\n", $kept)),
            'riviera' => $riviera,
            'kinetiq' => $kinetiq,
        ];
    }

    private function listed(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (! is_array($value)) {
            return '';
        }

        $parts = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $parts[] = trim($item);
            }
        }

        return implode("\n", $parts);
    }

    private function recorded(string $value): string
    {
        $value = trim($value);

        return $value !== '' ? $value : 'Not recorded';
    }

    /**
     * @param  array<string, mixed>|null  $sections
     * @param  list<string>  $names
     */
    private function optionLabel(?array $sections, string $section, array $names, string $value): string
    {
        $fields = $sections[$section]['fields'] ?? null;

        if ($value === '' || ! is_array($fields)) {
            return $value;
        }

        foreach ($fields as $field) {
            if (! is_array($field) || ! in_array($field['name'] ?? '', $names, true)) {
                continue;
            }

            $options = $field['options'] ?? null;
            $label = is_array($options) ? ($options[$value] ?? null) : null;

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return $value;
    }

    private function date(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->format('d/m/Y');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function amount(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '';
        }

        return money(number_format((float) $value, 2, '.', ''));
    }
}
