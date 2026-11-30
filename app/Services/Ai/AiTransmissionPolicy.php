<?php

namespace App\Services\Ai;

use App\Models\Brand;
use App\Models\BrandSetting;
use Illuminate\Support\Facades\Context;

class AiTransmissionPolicy
{
    /**
     * Information that is never placed in a prepared packet.
     *
     * @var list<string>
     */
    public const EXCLUDED = [
        'Customer names and organisation names typed on a quotation',
        'Addresses, postcodes and dates of birth',
        'Email addresses and telephone numbers',
        'Vehicle registrations, licence numbers and other reference numbers that identify a person',
        'Quotation references and policy numbers',
        'Free-text notes, customer messages and the words of the objection',
        'Raw insurer or underwriter reply text stays out of every packet except an administrator-approved insurer response extraction. Names, contact details, addresses and the Eòlas quotation reference are still removed',
    ];

    /**
     * Categories an administrator may approve per broker. None is approved until that control is used.
     *
     * @var array<string, string>
     */
    public const PREPARED = [
        'real_quotation_coaching' => 'A de-identified quotation summary for the Sales Coach. Names, contact details, addresses and dates of birth are excluded.',
        'operational_brief' => 'Permission-scoped business counts for Ask Eòlas. Customer names and contact details are excluded.',
        'insurer_response_extraction' => 'Commercial terms from a matched insurer reply. Names, contact details, addresses and the Eòlas quotation reference are removed before anything is sent.',
        'copilot_quotation_assistance' => 'A minimised summary of the quotation open on screen. Names, contact details, addresses, payment details, references and free-text notes are excluded. Figures are the stored amounts.',
    ];

    public function keyStored(): bool
    {
        return is_string(config('eolas_ai.api_key')) && config('eolas_ai.api_key') !== '';
    }

    public function configured(): bool
    {
        return (bool) config('eolas_ai.enabled') && $this->keyStored();
    }

    public function providerApproved(): bool
    {
        return (bool) config('eolas_ai.provider_approved');
    }

    public function emergencyStopped(): bool
    {
        if ((bool) config('eolas_ai.emergency_stop')) {
            return true;
        }

        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return false;
        }

        $setting = BrandSetting::query()->where('brand_id', $brandId)->where('key', 'ai_emergency_stop')->first();

        return (bool) ($setting?->value['stopped'] ?? false);
    }

    public function allows(string $category): bool
    {
        if ($category === 'personal' || $this->mayTransmitPersonalData()) {
            return false;
        }

        if ($this->emergencyStopped() || ! $this->configured() || ! $this->providerApproved()) {
            return false;
        }

        if (! str_starts_with(strtolower((string) config('eolas_ai.base_url')), 'https://')) {
            return false;
        }

        if (! $this->brandPermitted()) {
            return false;
        }

        if ($this->categoryGranted($category)) {
            return true;
        }

        $categories = config('eolas_ai.approved_categories');

        return is_array($categories) && in_array($category, $categories, true);
    }

    public function categoryGranted(string $category): bool
    {
        if (! array_key_exists($category, self::PREPARED)) {
            return false;
        }

        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return false;
        }

        $setting = BrandSetting::query()->where('brand_id', $brandId)->where('key', 'ai_category_approvals')->first();

        return ($setting?->value[$category] ?? false) === true;
    }

    public function mayRunConnectionTest(): bool
    {
        return (string) config('eolas_ai.transmit') !== 'none' && $this->allows('connection_test');
    }

    public function mayDraftSyntheticCoaching(): bool
    {
        $transmit = (string) config('eolas_ai.transmit');

        return in_array($transmit, ['synthetic', 'aggregates'], true) && $this->allows('synthetic_coaching');
    }

    public function mayTransmitPersonalData(): bool
    {
        return false;
    }

    public function mayDraftRealQuotation(): bool
    {
        $transmit = (string) config('eolas_ai.transmit');

        return in_array($transmit, ['synthetic', 'aggregates'], true) && $this->allows('real_quotation_coaching');
    }

    public function mayExplainOperations(): bool
    {
        $transmit = (string) config('eolas_ai.transmit');

        return in_array($transmit, ['synthetic', 'aggregates'], true) && $this->allows('operational_brief');
    }

    public function mayExtractInsurerResponse(): bool
    {
        return in_array((string) config('eolas_ai.transmit'), ['synthetic', 'aggregates'], true)
            && $this->allows('insurer_response_extraction');
    }

    public function extractionRequirement(): string
    {
        return 'Insurer response extraction needs an approved Eòlas AI provider. Enable the provider, approve it, allow this broker, and approve the insurer response extraction category. No quotation figures have been created.';
    }

    public function mayCallProvider(): bool
    {
        $transmit = (string) config('eolas_ai.transmit');

        return in_array($transmit, ['synthetic', 'aggregates'], true) && $this->allows('aggregates');
    }

    public function status(): string
    {
        if ($this->emergencyStopped()) {
            return 'The emergency stop is on for this broker. No request is sent.';
        }

        if (! $this->configured()) {
            return 'No external model is configured. The figures on this page are counted from stored records.';
        }

        if ($this->mayDraftSyntheticCoaching() || $this->mayCallProvider()) {
            return 'The model may draft from a demonstration record or from aggregate counts. Real quotation coaching and operational briefings stay off until an administrator approves that category for this broker. Customer names, contact details, addresses and correspondence are not sent.';
        }

        return 'A model is configured, but no customer, email, or business record is sent to it. Approved data categories have not been recorded. The figures below are counted in Eòlas.';
    }

    private function brandPermitted(): bool
    {
        $allowed = config('eolas_ai.permitted_brands');
        $brandId = Context::get('brand_id');

        if (! is_array($allowed) || $allowed === [] || ! is_string($brandId) || $brandId === '') {
            return false;
        }

        $code = Brand::query()->whereKey($brandId)->value('code');

        return is_string($code) && in_array($code, $allowed, true);
    }
}
