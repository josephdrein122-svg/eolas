<?php

namespace App\Services\Ai;

use App\Enums\RuleKind;
use App\Models\Quotation;
use App\Services\Motor\MotorRiskProfile;

/**
 * Structured quotation figures for a later approval. Free text from the customer,
 * the agent, or an insurer reply is counted or omitted, never copied.
 */
class QuotationCoachingPacket
{
    /**
     * @var array<string, string>
     */
    private const COVERS = [
        'comprehensive' => 'Comprehensive',
        'third_party_fire_theft' => 'Third party, fire and theft',
        'third_party' => 'Third party only',
    ];

    /**
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return [
            'broker' => 'The selected broker’s name.',
            'product' => 'The product name.',
            'insurer' => 'A directory insurer or underwriter name. A name typed on a reply is not used.',
            'premium' => 'The stored quotation total, or “not stored”.',
            'broker_fee' => 'The stored broker fee, or “not stored”.',
            'cover_type' => 'A catalogue cover type, or “not stored”. Typed cover wording is not copied.',
            'compulsory_excess' => 'The stored compulsory excess amount, or “not stored”.',
            'voluntary_excess' => 'The stored voluntary excess amount, or “not stored”.',
            'conditions' => 'Whether conditions are stored. Their text is not included.',
            'exclusions' => 'Whether exclusions are stored. Their text is not included.',
            'discount_authority' => 'The published fee or discount kind and amount. The rule’s own wording is not included.',
            'status' => 'The quotation status.',
            'alternatives' => 'Directory insurer name, stored premium and stored excess for each saved option.',
            'objection' => 'The classified objection: a category, its label, and which stored fields to use. The customer’s words are not included.',
        ];
    }

    /**
     * @param  list<array{kind: string, amount: string}>  $authority
     * @return array<string, mixed>
     */
    public function fromQuotation(Quotation $quotation, array $authority, string $objection): array
    {
        $quotation->loadMissing([
            'brand',
            'product',
            'latestVersion.options.insurer',
            'underwriterSubmissions.responses',
            'underwriterSubmissions.organisation',
        ]);
        $version = $quotation->latestVersion;
        $proposal = is_array($version?->proposal_data) ? $version->proposal_data : [];
        $values = MotorRiskProfile::fromProposal((string) ($quotation->product?->code ?? ''), $proposal)->values;
        $responses = $quotation->underwriterSubmissions->flatMap(fn ($submission) => $submission->responses);
        $cover = $this->cover($values['cover_type'] ?? ($proposal['cover_type'] ?? null));
        $voluntary = $this->moneyOrStored($values['voluntary_excess'] ?? null);
        $compulsory = 'not stored';
        $conditions = 'not stored';
        $exclusions = 'not stored';

        foreach ($responses as $response) {
            if ($compulsory === 'not stored' && $response->compulsory_excess !== null) {
                $compulsory = $this->moneyOrStored($response->compulsory_excess);
            }

            if ($voluntary === 'not stored' && $response->voluntary_excess !== null) {
                $voluntary = $this->moneyOrStored($response->voluntary_excess);
            }

            if ($cover === 'not stored') {
                $cover = $this->cover($response->cover_type);
            }

            if (filled($response->conditions)) {
                $conditions = 'stored but not included';
            }

            if (filled($response->exclusions)) {
                $exclusions = 'stored but not included';
            }
        }

        $insurer = 'not stored';
        $alternatives = [];

        foreach ($version?->options ?? [] as $option) {
            $name = $this->directoryName($option->insurer?->name);

            if ($insurer === 'not stored' && $name !== 'not stored') {
                $insurer = $name;
            }

            $alternatives[] = [
                'insurer' => $name,
                'premium' => $this->moneyOrStored($option->total),
                'excess' => $this->moneyOrStored($option->excess),
            ];
        }

        foreach ($quotation->underwriterSubmissions as $submission) {
            $name = $this->directoryName($submission->organisation?->name);

            if ($insurer === 'not stored' && $name !== 'not stored') {
                $insurer = $name;
            }

            foreach ($submission->responses as $response) {
                $alternatives[] = [
                    'insurer' => $name,
                    'premium' => $this->moneyOrStored($response->premium),
                    'excess' => $this->moneyOrStored($response->compulsory_excess),
                ];
            }
        }

        $allowedAuthority = array_values(array_filter(
            $authority,
            fn (array $item): bool => in_array($item['kind'], array_column(RuleKind::cases(), 'value'), true),
        ));

        return [
            'personal_data' => false,
            'category' => 'real_quotation_coaching',
            'broker' => $this->directoryName($quotation->brand?->name),
            'product' => $this->directoryName($quotation->product?->name),
            'insurer' => $insurer,
            'premium' => $this->moneyOrStored($version?->total),
            'broker_fee' => $this->moneyOrStored($version?->broker_fee),
            'cover_type' => $cover,
            'compulsory_excess' => $compulsory,
            'voluntary_excess' => $voluntary,
            'conditions' => $conditions,
            'exclusions' => $exclusions,
            'discount_authority' => $allowedAuthority === [] ? ['none stored'] : $allowedAuthority,
            'status' => $quotation->status->label(),
            'alternatives' => array_slice($alternatives, 0, 5),
            'objection' => ObjectionCategory::details($objection),
        ];
    }

    private function cover(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'not stored';
        }

        $normalised = strtolower(trim($value));

        foreach (self::COVERS as $key => $label) {
            if ($normalised === $key || strtolower($label) === $normalised) {
                return $label;
            }
        }

        return 'not stored';
    }

    private function directoryName(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'not stored';
        }

        $text = trim($value);

        if ($this->looksPersonal($text)) {
            return 'not stored';
        }

        return $text;
    }

    private function looksPersonal(string $text): bool
    {
        return preg_match('/@|\b(?:\+44|0)\d{8,12}\b|\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b|\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}\b/i', $text) === 1;
    }

    private function moneyOrStored(mixed $amount): string
    {
        if ($amount === null || $amount === '' || ! is_numeric($amount)) {
            return 'not stored';
        }

        return money((string) $amount);
    }
}
