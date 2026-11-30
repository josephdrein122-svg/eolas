<?php

namespace App\Services\Underwriting;

use App\Enums\InsurerOutcome;
use App\Enums\RecordStatus;
use App\Models\Document;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records an authorised agent's confirmation of a genuine insurer quotation.
 * A stored rate, estimate or unverified price is not a confirmation.
 */
class InsurerQuoteConfirmationRecorder
{
    public function __construct(
        private QuotedCustomerPrice $prices,
        private ActivityRecorder $activity,
    ) {}

    /**
     * @return array{
     *     entries: Collection<int, InsurerMatrixEntry>,
     *     confirmation: ?InsurerQuoteConfirmation,
     *     recorded: ?array{insurer: string, premium: string},
     *     returned: ?array{option_id: string, entry_id: string, insurer_premium: string, ipt: string, insurer_fees: string, customer_total: string},
     *     documents: Collection<int, Document>
     * }
     */
    public function present(Quotation $quotation): array
    {
        $quotation->loadMissing(['currentSelection', 'insurerQuoteConfirmation.confirmedBy', 'latestVersion.options']);
        $entries = InsurerMatrixEntry::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', 'private_car')
            ->where('status', RecordStatus::Active)
            ->orderBy('name')
            ->get();
        $selection = $quotation->currentSelection;

        return [
            'entries' => $entries,
            'confirmation' => $quotation->insurerQuoteConfirmation,
            'recorded' => $selection instanceof InsurerQuoteSelection && is_numeric($selection->annual_premium)
                ? ['insurer' => (string) $selection->insurer_name, 'premium' => money((string) $selection->annual_premium)]
                : null,
            'returned' => $this->returnedPrice($quotation, $entries),
            'documents' => $quotation->documents()->latest()->limit(20)->get(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function confirm(Quotation $quotation, User $user, array $data, ?UploadedFile $file = null): InsurerQuoteConfirmation
    {
        $entry = $this->entry($quotation, (string) ($data['insurer_matrix_entry_id'] ?? ''));
        $option = $this->option($quotation, $entry, $data['insurer_quote_option_id'] ?? null);
        $document = $this->document($quotation, $user, $data['document_id'] ?? null, $file);
        $insurerPremium = $this->amount($data['insurer_premium'] ?? null, 'insurer_premium', 'Record the insurer premium from the quotation.');
        $customerPremium = $this->amount($data['customer_premium'] ?? null, 'customer_premium', 'Record the customer premium.');
        $existing = InsurerQuoteConfirmation::query()->where('quotation_id', $quotation->id)->first();

        $confirmation = DB::transaction(function () use ($quotation, $user, $data, $entry, $option, $document, $insurerPremium, $customerPremium, $existing): InsurerQuoteConfirmation {
            $attributes = [
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_matrix_entry_id' => $entry->id,
                'insurer_quote_option_id' => $option?->id,
                'insurer_name' => $entry->displayName(),
                'insurer_reference' => $this->blank($data['insurer_reference'] ?? null),
                'insurer_premium' => $insurerPremium,
                'ipt' => $this->optionalAmount($data['ipt'] ?? null),
                'insurer_fees' => $this->optionalAmount($data['insurer_fees'] ?? null),
                'customer_premium' => $customerPremium,
                'cover_start_date' => $data['cover_start_date'],
                'excess' => $this->blank($data['excess'] ?? null) === null ? null : $this->optionalAmount($data['excess']),
                'terms' => trim((string) ($data['terms'] ?? '')),
                'document_id' => $document?->id ?? $existing?->document_id,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
            ];

            if ($existing instanceof InsurerQuoteConfirmation) {
                $existing->fill($attributes)->save();

                return $existing->refresh();
            }

            return InsurerQuoteConfirmation::query()->create($attributes);
        });

        $this->activity->record(
            $quotation,
            'insurer_quote.confirmed',
            'Insurer Quote Confirmed — '.$confirmation->insurer_name.'. Customer premium GBP '.$confirmation->customer_premium.'. Cover has not been bound.',
            $quotation->customer_id,
            [
                'confirmation_id' => $confirmation->id,
                'insurer_matrix_entry_id' => $entry->id,
                'insurer_quote_option_id' => $option?->id,
            ],
        );

        return $confirmation;
    }

    /**
     * @param  Collection<int, InsurerMatrixEntry>  $entries
     * @return ?array{option_id: string, entry_id: string, insurer_premium: string, ipt: string, insurer_fees: string, customer_total: string}
     */
    private function returnedPrice(Quotation $quotation, $entries): ?array
    {
        $options = $quotation->latestVersion?->options;

        if ($options === null) {
            return null;
        }

        $option = $options
            ->filter(fn (InsurerQuoteOption $option): bool => $this->genuine($option))
            ->sortByDesc(fn (InsurerQuoteOption $option) => $option->quoted_at?->getTimestamp() ?? 0)
            ->first();

        if (! $option instanceof InsurerQuoteOption || $option->insurer_id === null) {
            return null;
        }

        $entry = $entries->first(fn (InsurerMatrixEntry $entry): bool => $entry->insurer_id === $option->insurer_id);

        if (! $entry instanceof InsurerMatrixEntry) {
            return null;
        }

        $price = $this->prices->explain($option);

        if (($price['applied'] ?? false) !== true) {
            return null;
        }

        return [
            'option_id' => $option->id,
            'entry_id' => $entry->id,
            'insurer_premium' => (string) $price['insurer_premium'],
            'ipt' => (string) $price['ipt'],
            'insurer_fees' => (string) $price['insurer_fees'],
            'customer_total' => (string) $price['customer_total'],
        ];
    }

    private function entry(Quotation $quotation, string $id): InsurerMatrixEntry
    {
        $entry = InsurerMatrixEntry::query()->find($id);

        if (
            ! $entry instanceof InsurerMatrixEntry
            || $entry->brand_id !== $quotation->brand_id
            || $entry->product_code !== 'private_car'
            || $entry->status !== RecordStatus::Active
        ) {
            throw ValidationException::withMessages([
                'insurer_matrix_entry_id' => 'Select an active All Sport Private Car insurer.',
            ]);
        }

        return $entry;
    }

    private function option(Quotation $quotation, InsurerMatrixEntry $entry, mixed $id): ?InsurerQuoteOption
    {
        if (! is_string($id) || $id === '') {
            return null;
        }

        $option = InsurerQuoteOption::query()->with('quoteVersion')->find($id);

        if (! $option instanceof InsurerQuoteOption || $option->quoteVersion?->quotation_id !== $quotation->id) {
            throw ValidationException::withMessages([
                'insurer_quote_option_id' => 'Choose a quotation returned for this quotation.',
            ]);
        }

        if (! $this->genuine($option) || $entry->insurer_id === null || $option->insurer_id !== $entry->insurer_id) {
            throw ValidationException::withMessages([
                'insurer_quote_option_id' => 'A historical, estimated or unverified price cannot be confirmed as the insurer quotation.',
            ]);
        }

        return $option;
    }

    private function genuine(InsurerQuoteOption $option): bool
    {
        return $option->outcome === InsurerOutcome::Quoted
            && in_array($option->result_source, ['uat', 'production'], true)
            && $option->gross_premium !== null
            && $option->gross_premium !== '';
    }

    private function document(Quotation $quotation, User $user, mixed $documentId, ?UploadedFile $file): ?Document
    {
        if ($file instanceof UploadedFile && is_string($documentId) && $documentId !== '') {
            throw ValidationException::withMessages([
                'confirmation_file' => 'Attach one insurer quotation confirmation.',
            ]);
        }

        if ($file instanceof UploadedFile) {
            $path = $file->store('documents/'.$quotation->brand_id, 'local');

            return Document::query()->create([
                'brand_id' => $quotation->brand_id,
                'customer_id' => $quotation->customer_id,
                'quotation_id' => $quotation->id,
                'uploaded_by' => $user->id,
                'name' => 'Insurer quotation confirmation',
                'disk' => 'local',
                'path' => $path,
                'mime' => (string) $file->getMimeType(),
                'size' => $file->getSize() ?: 0,
            ]);
        }

        if (! is_string($documentId) || $documentId === '') {
            return null;
        }

        $document = Document::query()->find($documentId);

        if (! $document instanceof Document || $document->quotation_id !== $quotation->id || $document->brand_id !== $quotation->brand_id) {
            throw ValidationException::withMessages([
                'document_id' => 'Choose a document stored on this quotation.',
            ]);
        }

        return $document;
    }

    private function amount(mixed $value, string $key, string $message): string
    {
        $amount = Money::of(is_scalar($value) ? (string) $value : null);

        if ($amount === null || (float) $amount <= 0) {
            throw ValidationException::withMessages([$key => $message]);
        }

        return $amount;
    }

    private function optionalAmount(mixed $value): string
    {
        $amount = Money::of(is_scalar($value) ? (string) $value : null);

        return $amount ?? '0.00';
    }

    private function blank(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
