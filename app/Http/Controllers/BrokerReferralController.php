<?php

namespace App\Http\Controllers;

use App\Http\Requests\Sales\DecideBrokerReferralRequest;
use App\Http\Requests\Sales\StoreBrokerReferralRequest;
use App\Models\BrokerReferral;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Services\Sales\BrokerReferralService;
use Illuminate\Http\RedirectResponse;

class BrokerReferralController extends Controller
{
    public function store(StoreBrokerReferralRequest $request, Quotation $quotation, BrokerReferralService $referrals): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $option = InsurerQuoteOption::query()->findOrFail($request->validated('option'));
        $referrals->open($quotation, $option, $request->user(), [
            'kind' => $request->validated('kind'),
            'reason' => $request->validated('reason'),
            'evidence' => $request->validated('evidence'),
        ]);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', 'Underwriting review requested. No cover was bound.');
    }

    public function decide(DecideBrokerReferralRequest $request, Quotation $quotation, BrokerReferral $referral, BrokerReferralService $referrals): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($referral->quotation_id === $quotation->id, 404);
        $decision = $request->validated('decision');
        $referrals->decide($referral, $request->user(), $decision, $request->validated('notes'));

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', 'Referral updated. No cover was bound.');
    }
}
