<?php

namespace App\Http\Controllers;

use App\Models\ExternalMarketQuote;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Support\AggregatorCatalogue;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExternalMarketQuoteController extends Controller
{
    public function __construct(
        private ActivityRecorder $activity,
        private AggregatorCatalogue $insurers,
    ) {}

    public function store(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        $validated = $this->validated($request);
        $slot = (int) $validated['slot'];
        $existing = $quotation->externalMarketQuotes()->where('slot', $slot)->first();

        if ($existing instanceof ExternalMarketQuote) {
            return $this->replace($quotation, $existing, $validated);
        }

        if ($quotation->externalMarketQuotes()->count() >= 3) {
            return back()->withErrors(['slot' => 'Three Aggregator quotations are already recorded. Replace one of them.']);
        }

        $quote = ExternalMarketQuote::query()->create($this->attributes($quotation, $validated));
        $this->activity->record($quotation, 'external_quote.recorded', 'An Aggregator quotation for '.$quote->displayInsurer().' was recorded manually. It is not an insurer API price.', $quotation->customer_id, $this->audit($quotation, $quote));

        return back()->with('status', 'Aggregator quotation recorded. It was entered manually.');
    }

    public function update(Request $request, Quotation $quotation, ExternalMarketQuote $externalQuote): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($externalQuote->quotation_id === $quotation->id, 404);

        return $this->replace($quotation, $externalQuote, $this->validated($request, $externalQuote));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function replace(Quotation $quotation, ExternalMarketQuote $quote, array $validated): RedirectResponse
    {
        $previous = $this->snapshot($quote);
        $quote->update($this->attributes($quotation, $validated, $quote));
        $this->activity->record($quotation, 'external_quote.replaced', 'The manually recorded Aggregator quotation was updated. The earlier values remain in the activity history.', $quotation->customer_id, [
            ...$this->audit($quotation, $quote->refresh()),
            'previous' => $previous,
        ]);

        return back()->with('status', 'Aggregator quotation updated. The earlier values stay in the history.');
    }

    private function guard(Quotation $quotation): void
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($quotation->product?->code === 'private_car', 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ExternalMarketQuote $existing = null): array
    {
        $validated = $request->validate([
            'slot' => [$existing === null ? 'required' : 'nullable', 'integer', 'between:1,3'],
            'insurer_name' => ['required', 'string', 'max:160'],
            'annual_premium' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'compulsory_excess' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'voluntary_excess' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'cover_type' => ['nullable', 'string', 'max:80'],
            'quote_reference' => ['nullable', 'string', 'max:80'],
            'quoted_on' => ['required', 'string', 'max:10'],
            'exclusions' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $insurer = trim((string) $validated['insurer_name']);
        $keptName = $existing !== null && strcasecmp($insurer, (string) $existing->insurer_name) === 0;

        if (! $this->insurers->contains($insurer) && ! $keptName) {
            throw ValidationException::withMessages([
                'insurer_name' => 'Choose an insurer from the list, or choose Not Listed.',
            ]);
        }

        if ($this->insurers->isNotListed($insurer)) {
            $custom = $this->insurers->customNameFromNotes($validated['notes'] ?? null);

            if ($custom === null) {
                throw ValidationException::withMessages([
                    'notes' => 'Enter the insurer name in Notes, for example: Insurer: Example Motor Insurance.',
                ]);
            }

            $validated['custom_insurer_name'] = $custom;
        } else {
            $validated['custom_insurer_name'] = null;
        }

        $validated['insurer_name'] = $keptName ? (string) $existing->insurer_name : $this->canonicalName($insurer);
        $validated['quoted_on'] = $this->quotationDate((string) $validated['quoted_on']);
        $validated['slot'] = $existing?->slot ?? (int) $validated['slot'];
        $validated['compulsory_excess'] = $this->blankToNull($validated['compulsory_excess'] ?? null);
        $validated['voluntary_excess'] = $this->blankToNull($validated['voluntary_excess'] ?? null);
        $validated['total_excess'] = Money::sum(
            $validated['compulsory_excess'] ?? '0',
            $validated['voluntary_excess'] ?? '0',
        );

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(Quotation $quotation, array $validated, ?ExternalMarketQuote $existing = null): array
    {
        return [
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'customer_id' => $quotation->customer_id,
            'slot' => (int) $validated['slot'],
            'insurer_name' => $validated['insurer_name'],
            'custom_insurer_name' => $validated['custom_insurer_name'],
            'annual_premium' => Money::of($validated['annual_premium']),
            'compulsory_excess' => Money::of($validated['compulsory_excess']),
            'voluntary_excess' => Money::of($validated['voluntary_excess']),
            'total_excess' => $validated['total_excess'],
            'cover_type' => $this->blankToNull($validated['cover_type'] ?? null),
            'quote_reference' => $this->blankToNull($validated['quote_reference'] ?? null),
            'quoted_on' => $validated['quoted_on'],
            'valid_until' => $existing?->valid_until,
            'exclusions' => $this->blankToNull($validated['exclusions'] ?? null),
            'notes' => $this->blankToNull($validated['notes'] ?? null),
            'source' => 'aggregator',
            'recorded_by' => auth()->id(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function audit(Quotation $quotation, ExternalMarketQuote $quote): array
    {
        return [
            'quotation_reference' => $quotation->reference,
            'source' => 'aggregator',
            'manually_recorded' => true,
            'slot' => $quote->slot,
            'insurer' => $quote->displayInsurer(),
            'annual_premium' => (string) $quote->annual_premium,
            'compulsory_excess' => $quote->compulsory_excess !== null ? (string) $quote->compulsory_excess : null,
            'voluntary_excess' => $quote->voluntary_excess !== null ? (string) $quote->voluntary_excess : null,
            'total_excess' => (string) $quote->total_excess,
            'quote_reference' => $quote->quote_reference,
            'quoted_on' => $quote->quoted_on?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ExternalMarketQuote $quote): array
    {
        return [
            'insurer' => $quote->displayInsurer(),
            'annual_premium' => (string) $quote->annual_premium,
            'compulsory_excess' => $quote->compulsory_excess !== null ? (string) $quote->compulsory_excess : null,
            'voluntary_excess' => $quote->voluntary_excess !== null ? (string) $quote->voluntary_excess : null,
            'total_excess' => $quote->total_excess !== null ? (string) $quote->total_excess : null,
            'cover_type' => $quote->cover_type,
            'quote_reference' => $quote->quote_reference,
            'quoted_on' => $quote->quoted_on?->toDateString(),
            'source' => (string) $quote->source,
        ];
    }

    private function canonicalName(string $name): string
    {
        foreach ($this->insurers->options() as $option) {
            if (strcasecmp($option['name'], trim($name)) === 0) {
                return $option['name'];
            }
        }

        return trim($name);
    }

    private function quotationDate(string $value): string
    {
        $value = trim($value);

        foreach (['d/m/Y', 'Y-m-d'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (\Throwable) {
                continue;
            }

            if ($parsed instanceof CarbonImmutable && $parsed->format($format) === $value) {
                return $parsed->toDateString();
            }
        }

        throw ValidationException::withMessages([
            'quoted_on' => 'Enter the quotation date as DD/MM/YYYY.',
        ]);
    }

    private function blankToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
