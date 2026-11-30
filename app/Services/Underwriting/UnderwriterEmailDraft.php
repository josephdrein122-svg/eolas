<?php

namespace App\Services\Underwriting;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\HostedQuoteValue;
use App\Models\InsurerMatrixEntry;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Organisation\BrandCorrespondence;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * Builds a draft from recorded quotation details. Missing values stay blank.
 * Provider codes are written only when a stored list supplies a description.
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
        $selections = is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [];
        $lines = [];
        $missing = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $raw = $profile->values[$field['name']] ?? null;
            $stored = is_scalar($raw) ? trim((string) $raw) : '';
            $shown = $profile->display($field['name'], $this->catalogue);

            if ($stored !== '' && $shown === $stored && $this->coded($field, $stored)) {
                $resolved = $this->resolved($quotation, $selections, $field, $stored);
                $shown = $resolved ?? 'Needs review';

                if ($resolved === null) {
                    $missing[] = $field['label'].' needs a stored description';
                }
            }

            if ($field['name'] === 'make') {
                $friendly = $this->friendlyMake($proposal, $selections, $stored);

                if ($friendly !== null) {
                    $shown = $friendly;
                }
            }

            $lines[$field['label']] = $this->present($field, $shown);
        }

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

            $born = $this->date($driver['date_of_birth']);
            $drivers[] = $born !== '' ? $name.' (born '.$born.')' : $name;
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
    public function compose(Quotation $quotation, UnderwriterOrganisation $organisation, ?UnderwriterContact $contact = null): array
    {
        $quotation->loadMissing(['brand', 'customer']);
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

        $body[] = 'Dear '.($contact?->name ?: 'Underwriter').',';
        $body[] = '';
        $body[] = 'Please consider the following private car risk.';
        $body[] = '';
        $body[] = 'Eòlas quotation reference: '.$quotation->reference;
        $body[] = '';
        $this->section($body, 'Customer', [
            'Name' => $assessment['customer'],
            'Address' => $this->address($lines),
            'Postcode' => $lines['Postcode'] ?? 'Not recorded',
            'Email' => $quotation->customer?->email ?: 'Not recorded',
            'Telephone' => $quotation->customer?->phone ?: ($quotation->customer?->mobile ?: 'Not recorded'),
        ]);
        $this->section($body, 'Vehicle', [
            'Registration' => $lines['Registration'] ?? 'Not recorded',
            'Make' => $lines['Make'] ?? 'Not recorded',
            'Model' => $lines['Model'] ?? 'Not recorded',
            'Year' => $lines['Year'] ?? 'Not recorded',
            'Fuel' => $lines['Fuel'] ?? 'Not recorded',
            'Value' => $lines['Vehicle value (£)'] ?? 'Not recorded',
        ]);
        $this->section($body, 'Driver', [
            'Drivers' => implode('; ', $assessment['drivers']),
            'Occupation' => $lines['Occupation'] ?? 'Not recorded',
            'Employment' => $lines['Employment status'] ?? 'Not recorded',
            'Driving licence' => $lines['Driving licence'] ?? 'Not recorded',
            'Licence held from' => $lines['Licence held from'] ?? 'Not recorded',
            'No claims bonus' => $lines['No claims bonus (years)'] ?? 'Not recorded',
        ]);
        $this->section($body, 'Usage and mileage', [
            'Usage' => $lines['Vehicle usage'] ?? 'Not recorded',
            'Daytime parking' => $lines['Where is the vehicle kept during the day?'] ?? 'Not recorded',
            'Overnight parking' => $lines['Overnight parking'] ?? 'Not recorded',
            'Annual mileage' => $lines['Annual mileage'] ?? 'Not recorded',
            'Private mileage' => $lines['Private mileage'] ?? 'Not recorded',
            'Business mileage' => $lines['Business mileage'] ?? 'Not recorded',
        ]);
        $this->section($body, 'Claims and convictions', [
            'Driving convictions' => $lines['Any driving-related convictions in the past five years?'] ?? ($lines['Driving convictions'] ?? 'Not recorded'),
            'Conviction details' => $lines['Conviction details'] ?? 'Not recorded',
            'Claims' => $lines['Any accidents, claims or losses in the past five years?'] ?? ($lines['Claims'] ?? 'Not recorded'),
            'Claim details' => $lines['Claim details'] ?? 'Not recorded',
        ]);
        $this->section($body, 'Cover required', [
            'Cover' => $lines['Cover'] ?? 'Not recorded',
            'Voluntary excess' => $lines['Voluntary excess (£)'] ?? 'Not recorded',
            'Cover start date' => $lines['Policy start date'] ?? 'Not recorded',
        ]);
        $this->section($body, 'Additional underwriting information', [
            'Sporting profession' => $lines['Sporting profession'] ?? 'Not recorded',
            ...($quotation->brand?->code === 'HBR' ? ['Team / club' => $lines['Team / club'] ?? 'Not recorded'] : []),
            'Employer\'s business' => $lines['Employer\'s business'] ?? ($lines['Industry'] ?? 'Not recorded'),
            'Disclosures' => $lines['Underwriting disclosures'] ?? 'Not recorded',
        ]);
        $body[] = 'Please reply with the insurer premium, IPT where it applies, insurer fees, excesses, cover, conditions, exclusions, the date the terms remain valid, and your reference. A broker fee is recorded separately and is not part of the insurer price.';

        if (is_string($method) && $method !== '') {
            $body[] = 'The preferred submission method recorded for Private Car is '.$method.'. This draft has not been submitted.';
        }

        $body[] = '';
        $body[] = $this->correspondence->signature($quotation->brand);

        return [
            'subject' => $this->enquirySubject($quotation, $organisation),
            'body' => implode("\n", $body),
            'missing' => $assessment['missing'],
            'presentation' => ['format' => 'headed'] + $lines,
            'sample' => $assessment['sample'],
        ];
    }

    public function quotationSubject(Quotation $quotation, ?InsurerMatrixEntry $entry = null): string
    {
        $code = strtoupper(trim((string) $entry?->email_code));

        if (preg_match('/^[A-Z]{3}$/', $code) === 1) {
            return $this->codedSubject($quotation, $code);
        }

        $quotation->loadMissing(['customer', 'latestVersion']);
        $assessment = $this->assess($quotation);
        $customer = $assessment['customer'] === 'Not recorded' ? null : $assessment['customer'];
        $registration = $this->recorded($assessment['lines'], 'Registration');

        return implode(' — ', array_values(array_filter([
            'Motor Insurance Quotation Request',
            $customer,
            $registration,
        ])));
    }

    /**
     * Standard All Sport underwriter email. Missing facts are left out of the narrative.
     * The full risk section reuses the assessed quotation lines.
     *
     * @return array{subject: string, body: string, risk_hash: string, missing: list<string>}
     */
    public function allSport(Quotation $quotation, User $agent, ?InsurerMatrixEntry $entry = null): array
    {
        $quotation->loadMissing(['customer', 'latestVersion']);
        $assessment = $this->assess($quotation);
        $lines = $assessment['lines'];
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $profile = MotorRiskProfile::fromProposal('private_car', $proposal);
        $customer = $assessment['customer'] === 'Not recorded' ? null : $assessment['customer'];
        $registration = $this->recorded($lines, 'Registration');
        $subject = $this->quotationSubject($quotation, $entry);
        $profession = $this->recorded($lines, 'Sporting profession');
        $team = $this->recorded($lines, 'Team / club');
        $licence = $this->recorded($lines, 'Driving licence');
        $make = $this->recorded($lines, 'Make');
        $model = $this->recorded($lines, 'Model');
        $value = $this->recorded($lines, 'Vehicle value (£)');
        $vehicle = trim(implode(' ', array_filter([$make, $model])));
        $person = $this->personSentence(
            $this->yearsSince($profile->values['date_of_birth'] ?? null),
            $profession,
            $team,
            $licence,
            $this->licenceYears($profile, $lines),
        );
        $history = $this->historySentence(
            $this->historyPhrase($lines, 'Any accidents, claims or losses in the past five years?', 'Claim details', 'no claims in the past five years', 'claims in the past five years'),
            $this->historyPhrase($lines, 'Any driving-related convictions in the past five years?', 'Conviction details', 'no convictions in the past five years', 'convictions in the past five years'),
            $vehicle !== '' ? $vehicle : null,
            $value,
        );
        $details = [];

        foreach ($lines as $label => $valueLine) {
            $details[] = $label.': '.$valueLine;
        }

        $body = array_filter([
            'Hi,',
            '',
            'Hope you are well.',
            '',
            $person,
            $person !== null && $history !== null ? '' : null,
            $history,
            '',
            'Full Risk Details:',
            '',
            implode("\n", $details),
            '',
            'Thanks,',
            '',
            trim($agent->name) !== '' ? trim($agent->name) : null,
        ], fn (?string $line): bool => $line !== null);

        return [
            'subject' => $subject,
            'body' => implode("\n", $body),
            'risk_hash' => hash('sha256', (string) json_encode([$customer, $lines], JSON_THROW_ON_ERROR)),
            'missing' => $assessment['missing'],
        ];
    }

    public function refresh(UnderwriterSubmission $submission): void
    {
        if ($submission->status !== UnderwriterSubmissionStatus::Draft || $submission->submitted_on !== null) {
            return;
        }

        $organisation = $submission->organisation;
        $quotation = $submission->quotation;

        if ($organisation === null || $quotation === null) {
            return;
        }

        $subject = $this->enquirySubject($quotation, $organisation);
        $plain = 'Private Car Quotation Request — '.$quotation->reference;

        if ($submission->subject === $plain && $subject !== $plain) {
            $submission->subject = $subject;
            $submission->save();
        }

        if (str_contains((string) $submission->body, "\nCustomer\n")) {
            return;
        }

        $composed = $this->compose($quotation, $organisation, $submission->contact);
        $submission->update([
            'subject' => $composed['subject'],
            'body' => $composed['body'],
            'missing' => $composed['missing'],
            'presentation' => $composed['presentation'],
        ]);
    }

    private function enquirySubject(Quotation $quotation, UnderwriterOrganisation $organisation): string
    {
        $code = $this->emailCode($quotation, $organisation);

        if ($code !== null) {
            return $this->codedSubject($quotation, $code);
        }

        return 'Private Car Quotation Request — '.$quotation->reference;
    }

    private function codedSubject(Quotation $quotation, string $code): string
    {
        return 'Private Car Quotation Request - '.$code.' - '.$quotation->reference;
    }

    private function emailCode(Quotation $quotation, UnderwriterOrganisation $organisation): ?string
    {
        $name = strtolower(trim($organisation->name));

        if ($name === '') {
            return null;
        }

        $entries = InsurerMatrixEntry::withoutGlobalScopes()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', 'private_car')
            ->whereNotNull('email_code')
            ->get(['name', 'insurer_label', 'scheme_label', 'email_code']);

        foreach ($entries as $entry) {
            $names = array_values(array_unique(array_filter(array_map(
                fn (string $label): string => strtolower(trim($label)),
                [$entry->name, (string) $entry->insurer_label, $entry->displayName()],
            ))));

            if (! in_array($name, $names, true)) {
                continue;
            }

            $code = strtoupper(trim((string) $entry->email_code));

            return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function recorded(array $lines, string $label): ?string
    {
        $value = trim((string) ($lines[$label] ?? ''));

        if ($value === '' || $value === 'Not recorded' || $value === 'Needs review') {
            return null;
        }

        return $value;
    }

    private function yearsSince(mixed $value): ?int
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        try {
            $date = Carbon::parse($raw)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        if ($date->isFuture()) {
            return null;
        }

        return $date->age;
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function licenceYears(MotorRiskProfile $profile, array $lines): ?int
    {
        $unit = strtolower((string) ($this->recorded($lines, 'Licence duration unit') ?? ''));
        $held = $profile->values['licence_held'] ?? null;

        if (is_numeric($held) && str_contains($unit, 'year')) {
            return (int) $held;
        }

        return $this->yearsSince($profile->values['licence_date'] ?? null);
    }

    private function personSentence(?int $age, ?string $profession, ?string $team, ?string $licence, ?int $licenceYears): ?string
    {
        $person = '';

        if ($age !== null && $profession !== null) {
            $person = 'a '.$age.'-year-old '.$profession;
        } elseif ($age !== null) {
            $person = 'a '.$age.'-year-old';
        } elseif ($profession !== null) {
            $person = 'a '.$profession;
        }

        if ($person !== '' && $team !== null) {
            $person .= ' playing for '.$team;
        } elseif ($person === '' && $team !== null) {
            $person = 'a proposer playing for '.$team;
        }

        if ($person === '') {
            return null;
        }

        if ($licence !== null && $licenceYears !== null) {
            $person .= ', who has held a '.$licence.' licence for '.$licenceYears.' '.($licenceYears === 1 ? 'year' : 'years');
        } elseif ($licence !== null) {
            $person .= ', who holds a '.$licence.' licence';
        } elseif ($licenceYears !== null) {
            $person .= ', who has held a licence for '.$licenceYears.' '.($licenceYears === 1 ? 'year' : 'years');
        }

        return 'We have '.$person.'.';
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function historyPhrase(array $lines, string $question, string $detailLabel, string $none, string $some): ?string
    {
        $answer = strtolower((string) ($this->recorded($lines, $question) ?? ''));

        if ($answer === '') {
            return null;
        }

        if ($answer === 'no') {
            return $none;
        }

        $detail = $this->recorded($lines, $detailLabel);

        if ($answer === 'yes' && $detail !== null) {
            return $detail;
        }

        if ($answer === 'yes') {
            return $some;
        }

        return null;
    }

    private function historySentence(?string $claims, ?string $convictions, ?string $vehicle, ?string $value): ?string
    {
        $facts = array_values(array_filter([$claims, $convictions]));
        $cover = null;

        if ($vehicle !== null && $value !== null) {
            $cover = 'are looking for cover on a '.$vehicle.', valued at '.$value;
        } elseif ($vehicle !== null) {
            $cover = 'are looking for cover on a '.$vehicle;
        } elseif ($value !== null) {
            $cover = 'are looking for cover on a vehicle valued at '.$value;
        }

        if ($facts === [] && $cover === null) {
            return null;
        }

        if ($facts !== []) {
            $listed = count($facts) === 2 ? $facts[0].' and '.$facts[1] : $facts[0];

            return $cover === null
                ? 'They have '.$listed.'.'
                : 'They have '.$listed.', and '.$cover.'.';
        }

        return 'They '.$cover.'.';
    }

    /**
     * @param  list<string>  $body
     * @param  array<string, string>  $rows
     */
    private function section(array &$body, string $heading, array $rows): void
    {
        $body[] = $heading;

        foreach ($rows as $label => $value) {
            $body[] = $label.': '.$value;
        }

        $body[] = '';
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function coded(array $field, string $value): bool
    {
        if (isset($field['options'][$value])) {
            return false;
        }

        $listed = ($field['type'] ?? '') === 'select' || isset($field['options']) || filled($field['ogi_list'] ?? null);

        return $listed && preg_match('/^(?:\d+|[A-Z])$/', $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $field
     */
    private function resolved(Quotation $quotation, array $selections, array $field, string $value): ?string
    {
        $selection = $selections[$field['name']] ?? null;

        if (is_array($selection)) {
            foreach (['vt_description', 'abi_description', 'label'] as $key) {
                $label = trim((string) ($selection[$key] ?? ''));

                if ($label !== '' && strcasecmp($label, $value) !== 0) {
                    return $label;
                }
            }
        }

        $list = $field['ogi_list'] ?? null;

        if (! is_string($list) || $list === '' || $quotation->brand_id === null) {
            return null;
        }

        $matches = HostedQuoteValue::query()
            ->whereHas('list', fn ($query) => $query
                ->where('brand_id', $quotation->brand_id)
                ->where('ogi_product', 'Motor')
                ->where('list_name', $list))
            ->where(function ($query) use ($value): void {
                $query->where('vt_code', $value)->orWhere('abi_code', $value);
            })
            ->limit(2)
            ->get();

        if ($matches->count() !== 1) {
            return null;
        }

        $description = trim((string) ($matches->first()->vt_description ?: $matches->first()->abi_description));

        return $description !== '' && strcasecmp($description, $value) !== 0 ? $description : null;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $selections
     */
    private function friendlyMake(array $proposal, array $selections, string $stored): ?string
    {
        $values = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $source = (string) ($values['vehicle_details_source'] ?? '');

        if (in_array($source, ['manual', 'corrected'], true) && $stored !== '' && ! $this->shortCode($stored)) {
            return null;
        }

        $names = [];
        $selection = $selections['make'] ?? null;

        if (is_array($selection)) {
            foreach (['label', 'vt_description', 'abi_description'] as $key) {
                $names[] = trim((string) ($selection[$key] ?? ''));
            }
        }

        $snapshot = json_decode((string) ($values['vehicle_lookup_snapshot'] ?? ''), true);

        if (is_array($snapshot)) {
            $names[] = trim((string) ($snapshot['make'] ?? ''));
        }

        $nvt = is_array($proposal['nvt_vehicle'] ?? null) ? $proposal['nvt_vehicle'] : [];
        $names[] = trim((string) ($nvt['make'] ?? ''));

        foreach ($names as $name) {
            if ($name === '' || $this->shortCode($name) || strcasecmp($name, $stored) === 0) {
                continue;
            }

            if ($this->shortCode($stored) || $stored === '') {
                return $name;
            }
        }

        return null;
    }

    private function shortCode(string $value): bool
    {
        return preg_match('/^[A-Z0-9]{1,4}$/', $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function present(array $field, string $value): string
    {
        if ($value === 'Not recorded' || $value === 'Needs review') {
            return $value;
        }

        $dated = $this->date($value);

        if ($dated !== '' && ($field['type'] ?? '') === 'date') {
            return $dated;
        }

        $label = (string) ($field['label'] ?? '');

        if (str_contains(strtolower($label), 'mileage') && preg_match('/^\d+$/', $value) === 1) {
            return number_format((int) $value).' miles';
        }

        if (str_contains($label, '(£)') && is_numeric($value)) {
            return '£'.number_format((float) $value, 2);
        }

        return $value;
    }

    private function date(string $value): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed instanceof DateTimeImmutable ? $parsed->format('d/m/Y') : '';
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
