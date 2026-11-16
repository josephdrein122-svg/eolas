<?php

namespace App\Http\Controllers;

use App\Models\ExternalMarketQuote;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ExternalMarketQuoteController extends Controller
{
    public function __construct(private ActivityRecorder $activity) {}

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
            return back()->withErrors(['slot' => 'Three Compare the Market quotations are already recorded. Replace one of them.']);
        }

        $quote = ExternalMarketQuote::query()->create($this->attributes($quotation, $validated));
        $this->activity->record($quotation, 'external_quote.recorded', 'A Compare the Market quotation for '.$quote->insurer_name.' was recorded manually. It is not an insurer API price.', $quotation->customer_id, [
            'source' => 'compare_the_market',
            'manually_recorded' => true,
            'slot' => $slot,
            'annual_premium' => (string) $quote->annual_premium,
        ]);

        return back()->with('status', 'Compare the Market quotation recorded. It was entered manually.');
    }

    public function update(Request $request, Quotation $quotation, ExternalMarketQuote $externalQuote): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($externalQuote->quotation_id === $quotation->id, 404);

        return $this->replace($quotation, $externalQuote, $this->validated($request, $externalQuote->slot));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function replace(Quotation $quotation, ExternalMarketQuote $quote, array $validated): RedirectResponse
    {
        $previous = [
            'insurer_name' => $quote->insurer_name,
            'annual_premium' => (string) $quote->annual_premium,
            'total_excess' => $quote->total_excess !== null ? (string) $quote->total_excess : null,
            'cover_type' => $quote->cover_type,
            'quote_reference' => $quote->quote_reference,
        ];
        $quote->update($this->attributes($quotation, $validated));
        $this->activity->record($quotation, 'external_quote.replaced', 'The manually recorded Compare the Market quotation was replaced. The earlier values remain in the activity history.', $quotation->customer_id, [
            'source' => 'compare_the_market',
            'manually_recorded' => true,
            'previous' => $previous,
        ]);

        return back()->with('status', 'Compare the Market quotation updated. The earlier values stay in the history.');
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
    private function validated(Request $request, ?int $slot = null): array
    {
        return $request->validate([
            'slot' => [$slot === null ? 'required' : 'nullable', 'integer', 'between:1,3'],
            'insurer_name' => ['required', 'string', 'max:160'],
            'annual_premium' => ['required', 'numeric', 'min:0'],
            'compulsory_excess' => ['nullable', 'numeric', 'min:0'],
            'voluntary_excess' => ['nullable', 'numeric', 'min:0'],
            'total_excess' => ['nullable', 'numeric', 'min:0'],
            'cover_type' => ['nullable', 'string', 'max:80'],
            'quote_reference' => ['nullable', 'string', 'max:80'],
            'quoted_on' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'exclusions' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]) + ['slot' => $slot ?? $request->integer('slot')];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(Quotation $quotation, array $validated): array
    {
        return [
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'customer_id' => $quotation->customer_id,
            'slot' => (int) $validated['slot'],
            'insurer_name' => $validated['insurer_name'],
            'annual_premium' => Money::of($validated['annual_premium']),
            'compulsory_excess' => Money::of($validated['compulsory_excess'] ?? null),
            'voluntary_excess' => Money::of($validated['voluntary_excess'] ?? null),
            'total_excess' => Money::of($validated['total_excess'] ?? null),
            'cover_type' => $validated['cover_type'] ?? null,
            'quote_reference' => $validated['quote_reference'] ?? null,
            'quoted_on' => $validated['quoted_on'] ?? null,
            'valid_until' => $validated['valid_until'] ?? null,
            'exclusions' => $validated['exclusions'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'source' => 'compare_the_market',
            'recorded_by' => auth()->id(),
        ];
    }
}
