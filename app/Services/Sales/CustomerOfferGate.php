<?php

namespace App\Services\Sales;

use App\Models\DiscountApproval;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * Blocks payment, checkout, signature and policy issue while a negative fee is not an approved offer.
 */
class CustomerOfferGate
{
    public function __construct(private QuotedCustomerPrice $prices) {}

    public function assertSettled(Quotation $quotation): void
    {
        $message = $this->denial($quotation);

        if ($message !== null) {
            throw ValidationException::withMessages([
                'price' => $message,
            ]);
        }
    }

    public function denial(Quotation $quotation): ?string
    {
        $option = $this->option($quotation);

        if (! $option instanceof InsurerQuoteOption || ! $this->unresolved($option)) {
            return null;
        }

        return 'Manager approval is required before this reduced price can be paid or accepted.';
    }

    public function unresolved(InsurerQuoteOption $option): bool
    {
        $fee = Money::of($option->agent_fee_adjustment);

        if ($fee === null || ! BigDecimal::of($fee)->isNegative()) {
            return false;
        }

        $reduction = (string) BigDecimal::of($fee)->abs()->toScale(2);
        $approved = DiscountApproval::query()
            ->where('insurer_quote_option_id', $option->id)
            ->where('adjustment', 'fee')
            ->where('status', 'approved')
            ->latest()
            ->first();
        $insurerTotal = Money::of($option->total) ?? (string) $option->total;

        if (! $approved instanceof DiscountApproval || (string) $approved->adjustment_amount !== $reduction || (string) $approved->insurer_total !== $insurerTotal) {
            return true;
        }

        $price = $this->prices->explain($option);

        return (string) $approved->existing_price !== (string) ($price['standard_total'] ?? '');
    }

    private function option(Quotation $quotation): ?InsurerQuoteOption
    {
        $quotation->loadMissing('currentSelection.option', 'latestVersion.options');
        $selected = $quotation->currentSelection?->option;

        if ($selected instanceof InsurerQuoteOption) {
            return $selected;
        }

        $proposal = $quotation->latestVersion?->proposal_data['selection'] ?? null;
        $insurer = is_array($proposal) ? strtolower(trim((string) ($proposal['insurer'] ?? ''))) : '';

        if ($insurer === '') {
            return null;
        }

        return $quotation->latestVersion?->options?->first(function (InsurerQuoteOption $option) use ($insurer): bool {
            $name = strtolower(trim((string) ($option->response_data['insurer_name'] ?? '')));

            return $name !== '' && str_contains($insurer, $name);
        });
    }
}
