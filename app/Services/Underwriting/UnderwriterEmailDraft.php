<?php

namespace App\Services\Underwriting;

use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Organisation\BrandCorrespondence;

/**
 * Builds a draft from recorded quotation details. Missing values stay blank.
 */
class UnderwriterEmailDraft
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private BrandCorrespondence $correspondence,
    ) {}

    /**
     * @return array{missing: list<string>, sample: bool, lines: array<string, string>, drivers: list<string>, customer: string}
     */
    public function assess(Quotation $quotation): array
    {
        $quotation->loadMissing(['customer', 'latestVersion']);
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $profile = MotorRiskProfile::fromProposal('private_car', $proposal);
        $lines = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $lines[$field['label']] = $profile->display($field['name'], $this->catalogue);
        }

        $missing = [];

        foreach (['Registration', 'Make', 'Model', 'Cover', 'Policy start date', 'Postcode'] as $label) {
            if (($lines[$label] ?? 'Not recorded') === 'Not recorded') {
                $missing[] = $label;
            }
        }

        $convictions = $lines['Any driving-related convictions in the past five years?'] ?? ($lines['Driving convictions'] ?? 'Not recorded');
        $claims = $lines['Any accidents, claims or losses in the past five years?'] ?? ($lines['Claims'] ?? 'Not recorded');

        if ($convictions === 'Not recorded') {
            $missing[] = 'Driving convictions';
        }

        if ($claims === 'Not recorded') {
            $missing[] = 'Claims';
        }

        if (($lines['Occupation'] ?? 'Not recorded') === 'Not recorded' && ($lines['Sporting profession'] ?? 'Not recorded') === 'Not recorded') {
            $missing[] = 'Occupation or sporting profession';
        }

        if (($profile->values['convictions'] ?? '') === 'yes' && ($lines['Conviction details'] ?? 'Not recorded') === 'Not recorded') {
            $missing[] = 'Conviction details';
        }

        if (($profile->values['claims'] ?? '') === 'yes' && ($lines['Claim details'] ?? 'Not recorded') === 'Not recorded') {
            $missing[] = 'Claim details';
        }

        $customer = trim((string) ($quotation->customer?->display_name ?? ''));

        if ($customer === '') {
            $missing[] = 'Customer name';
            $customer = 'Not recorded';
        }

        $drivers = [$customer];

        foreach ($profile->additionalDrivers as $driver) {
            $name = trim($driver['name']);

            if ($name === '') {
                continue;
            }

            $drivers[] = $driver['date_of_birth'] !== '' ? $name.' (born '.$driver['date_of_birth'].')' : $name;
        }

        return [
            'missing' => $missing,
            'sample' => (bool) ($proposal['sample_record'] ?? false),
            'lines' => $lines,
            'drivers' => $drivers,
            'customer' => $customer,
        ];
    }

    /**
     * @return array{subject: string, body: string, missing: list<string>, presentation: array<string, string>, sample: bool}
     */
    public function compose(Quotation $quotation, UnderwriterOrganisation $organisation, UnderwriterContact $contact): array
    {
        $quotation->loadMissing('brand');
        $assessment = $this->assess($quotation);
        $lines = $assessment['lines'];
        $appetite = $organisation->appetites()
            ->whereHas('product', fn ($query) => $query->where('code', 'private_car'))
            ->first();
        $method = $appetite?->preferred_submission_method;

        $body = [];

        if ($assessment['sample']) {
            $body[] = 'Demonstration record. This quotation was created while checking the workspace and must not be sent to an underwriter.';
            $body[] = '';
        }

        if ($assessment['missing'] !== []) {
            $body[] = 'This presentation is incomplete. The missing items are listed below and have not been guessed.';

            foreach ($assessment['missing'] as $item) {
                $body[] = '- '.$item;
            }

            $body[] = '';
        }

        $body[] = 'Dear '.$contact->name.',';
        $body[] = '';
        $body[] = 'Please consider the following private car risk.';
        $body[] = '';
        $body[] = 'Eòlas quotation reference: '.$quotation->reference;
        $body[] = 'Customer: '.$assessment['customer'];
        $body[] = 'Drivers: '.implode('; ', $assessment['drivers']);
        $body[] = 'Vehicle: '.($lines['Make'] ?? 'Not recorded').' '.($lines['Model'] ?? 'Not recorded');
        $body[] = 'Registration: '.($lines['Registration'] ?? 'Not recorded');
        $body[] = 'Year: '.($lines['Year'] ?? 'Not recorded');
        $body[] = 'Fuel: '.($lines['Fuel'] ?? 'Not recorded');
        $body[] = 'Vehicle value: '.($lines['Vehicle value (£)'] ?? 'Not recorded');
        $body[] = 'Usage: '.($lines['Vehicle usage'] ?? 'Not recorded');
        $body[] = 'Where kept during the day: '.($lines['Where is the vehicle kept during the day?'] ?? 'Not recorded');
        $body[] = 'Overnight parking: '.($lines['Overnight parking'] ?? 'Not recorded');
        $body[] = 'Annual mileage: '.($lines['Annual mileage'] ?? 'Not recorded');
        $body[] = 'Occupation: '.($lines['Occupation'] ?? 'Not recorded');
        $body[] = 'Employer\'s business: '.($lines['Employer\'s business'] ?? ($lines['Industry'] ?? 'Not recorded'));
        $body[] = 'Sporting profession: '.($lines['Sporting profession'] ?? 'Not recorded');
        $body[] = 'Driving licence: '.($lines['Driving licence'] ?? 'Not recorded');
        $body[] = 'Licence held from: '.($lines['Licence held from'] ?? 'Not recorded');
        $body[] = 'No claims bonus (years): '.($lines['No claims bonus (years)'] ?? 'Not recorded');
        $body[] = 'Driving convictions: '.($lines['Any driving-related convictions in the past five years?'] ?? ($lines['Driving convictions'] ?? 'Not recorded'));
        $body[] = 'Conviction details: '.($lines['Conviction details'] ?? 'Not recorded');
        $body[] = 'Claims: '.($lines['Any accidents, claims or losses in the past five years?'] ?? ($lines['Claims'] ?? 'Not recorded'));
        $body[] = 'Claim details: '.($lines['Claim details'] ?? 'Not recorded');
        $body[] = 'Postcode: '.($lines['Postcode'] ?? 'Not recorded');
        $body[] = 'Address: '.$this->address($lines);
        $body[] = 'Cover required: '.($lines['Cover'] ?? 'Not recorded');
        $body[] = 'Voluntary excess requested: '.($lines['Voluntary excess (£)'] ?? 'Not recorded');
        $body[] = 'Requested inception: '.($lines['Policy start date'] ?? 'Not recorded');
        $body[] = 'Disclosures: '.($lines['Underwriting disclosures'] ?? 'Not recorded');
        $body[] = '';
        $body[] = 'Please reply with the insurer premium, IPT where it applies, insurer fees, excesses, cover, conditions, exclusions, the date the terms remain valid, and your reference. A broker fee is recorded separately and is not part of the insurer price.';

        if (is_string($method) && $method !== '') {
            $body[] = 'The preferred submission method recorded for Private Car is '.$method.'. This draft has not been submitted.';
        }

        $body[] = '';
        $body[] = $this->correspondence->signature($quotation->brand);

        return [
            'subject' => 'Private Car Quotation Request — '.$quotation->reference,
            'body' => implode("\n", $body),
            'missing' => $assessment['missing'],
            'presentation' => $lines,
            'sample' => $assessment['sample'],
        ];
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function address(array $lines): string
    {
        $parts = array_values(array_filter([
            $lines['Address line 1'] ?? '',
            $lines['Address line 2'] ?? '',
            $lines['Town or city'] ?? '',
        ], fn (string $part): bool => $part !== '' && $part !== 'Not recorded'));

        return $parts === [] ? 'Not recorded' : implode(', ', $parts);
    }
}
