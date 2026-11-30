<?php

namespace App\Http\Controllers;

use App\Http\Requests\Sales\DecideDiscountApprovalRequest;
use App\Http\Requests\Sales\StoreDiscountApprovalRequest;
use App\Http\Requests\Sales\StoreFeeAdjustmentRequest;
use App\Models\DiscountApproval;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Services\Sales\DiscountApprovalService;
use Illuminate\Http\RedirectResponse;

class DiscountApprovalController extends Controller
{
    public function store(StoreDiscountApprovalRequest $request, Quotation $quotation, DiscountApprovalService $approvals): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $option = InsurerQuoteOption::query()->findOrFail($request->validated('option'));
        $approval = $approvals->request($quotation, $option, $request->user(), [
            'adjustment' => $request->validated('adjustment'),
            'basis' => $request->validated('basis'),
            'value' => (string) $request->validated('value'),
            'reason' => $request->validated('reason'),
        ]);
        $message = $approval->status === 'approved'
            ? 'The adjustment is within your authority and is included in the customer price. No cover was bound.'
            : 'Manager approval required.';

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', $message);
    }

    public function fee(StoreFeeAdjustmentRequest $request, Quotation $quotation, DiscountApprovalService $approvals): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $option = InsurerQuoteOption::query()->findOrFail($request->validated('option'));
        $approval = $approvals->saveFee($quotation, $option, $request->user(), $request->validated('amount'));
        $path = is_array($approval?->funding_breakdown) ? ($approval->funding_breakdown['path'] ?? 'funded') : 'funded';
        $message = match (true) {
            $approval?->status !== 'pending' => 'Quotation saved. The insurer premium is unchanged.',
            $path === 'loss' => 'Saved — Loss-making adjustment requires approval',
            default => 'Saved — Awaiting manager approval',
        };

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', $message);
    }

    public function decide(DecideDiscountApprovalRequest $request, Quotation $quotation, DiscountApproval $approval, DiscountApprovalService $approvals): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($approval->quotation_id === $quotation->id, 404);
        $decision = $request->validated('decision');
        $approvals->decide($approval, $request->user(), $decision, $request->validated('notes'), [
            'confirm_loss' => $request->boolean('confirm_loss'),
            'confirm_remittance' => $request->boolean('confirm_remittance'),
            'acknowledge_review' => $request->boolean('acknowledge_review'),
        ]);

        $message = match ($decision) {
            'approved' => 'The adjustment was approved. The insurer premium is unchanged and no cover was bound.',
            'amend' => 'The agent has been asked to amend the reduction. Payment stays blocked.',
            'escalate' => 'The loss-making reduction has been escalated to a director. Payment stays blocked.',
            default => 'The adjustment was rejected. The customer price is unchanged.',
        };

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', $message);
    }
}
