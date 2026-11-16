<?php

namespace App\Http\Controllers;

use App\Models\Quotation;
use App\Models\UnderwriterResponse;
use App\Services\Motor\PrivateCarMarketJourney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PrivateCarMarketController extends Controller
{
    public function __construct(private PrivateCarMarketJourney $journey) {}

    public function aggregator(Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);

        return $this->back('Compare the Market integration is not connected.');
    }

    public function rating(Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);

        return $this->back('Open GI Motor getQuote is not authorised. No request was sent.');
    }

    public function transfer(Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        $action = $this->journey->recordTransferUnavailable($quotation);

        return $this->back($action->label().'. No Open GI request was sent.');
    }

    public function exception(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('settings.manage') === true, 403);
        abort_unless($this->journey->enabled($quotation), 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:20', 'max:1000'],
        ]);

        $this->journey->recordException($quotation, $validated['reason']);

        return $this->back('Manager exception recorded. The Open GI transfer remains unconfirmed.');
    }

    public function opinion(Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        $this->journey->recordOpinion($quotation);

        return $this->back('Eòlas Opinion was calculated from stored records. Historical averages are not live quotes.');
    }

    public function sale(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);

        $validated = $request->validate([
            'insurer_name' => ['required', 'string', 'max:160'],
            'scheme' => ['nullable', 'string', 'max:160'],
            'source' => ['required', 'in:manual,open_gi,aggregator'],
            'stage' => ['required', 'in:selected,accepted'],
            'underwriter_response_id' => ['nullable', 'ulid'],
            'insurer_premium' => ['nullable', 'numeric', 'min:0'],
            'ipt' => ['nullable', 'numeric', 'min:0'],
            'broker_fee' => ['nullable', 'numeric', 'min:0'],
            'total_customer_premium' => ['nullable', 'numeric', 'min:0'],
            'excess' => ['nullable', 'string', 'max:80'],
            'cover' => ['nullable', 'string', 'max:80'],
            'inception_date' => ['nullable', 'date'],
        ]);

        if (filled($validated['underwriter_response_id'] ?? null)) {
            $response = UnderwriterResponse::query()->find($validated['underwriter_response_id']);
            abort_unless($response?->submission?->quotation_id === $quotation->id, 404);
        }

        $this->journey->recordSale($quotation, $validated);

        return $this->back('The selected insurer was recorded. No policy was issued and no payment was taken.');
    }

    private function guard(Quotation $quotation): void
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($this->journey->enabled($quotation), 404);
    }

    private function back(string $status): RedirectResponse
    {
        return back()->with('status', $status);
    }
}
