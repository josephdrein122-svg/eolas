<?php

namespace App\Services\Sales;

use App\Models\BrokerReferral;
use App\Models\DiscountApproval;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Support\Collection;

class SalesDesk
{
    public function __construct(private SalesAuthorityResolver $authority) {}

    /**
     * @return array<string, mixed>
     */
    public function for(?User $user, Quotation $quotation): array
    {
        if (! $user instanceof User) {
            return $this->empty();
        }

        $key = 'sales-desk.'.$user->id.'.'.$quotation->id;
        $cached = request()->attributes->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $brandId = (string) $quotation->brand_id;
        $profile = $this->authority->for($user, $brandId);
        $product = (string) $quotation->product?->code;
        $built = [
            'can_authorise' => (! $profile->configured || $profile->authoriseQuotes) && $profile->sells($product),
            'can_request_review' => $profile->requestOverrides || $user->hasPermission('products.configure', $brandId),
            'view_commission' => $this->authority->canViewCommission($user, $brandId),
            'can_decide' => $this->authority->canApprove($user, $brandId),
            'manual_quotes' => ! $profile->configured || $profile->manualQuotes,
            'approvals' => DiscountApproval::query()
                ->where('quotation_id', $quotation->id)
                ->latest()
                ->get()
                ->groupBy('insurer_quote_option_id'),
            'referrals' => BrokerReferral::query()
                ->with('events.user')
                ->where('quotation_id', $quotation->id)
                ->latest()
                ->get()
                ->groupBy('insurer_quote_option_id'),
        ];
        request()->attributes->set($key, $built);

        return $built;
    }

    /**
     * @return array<string, mixed>
     */
    private function empty(): array
    {
        return [
            'can_authorise' => false,
            'can_request_review' => false,
            'view_commission' => false,
            'can_decide' => false,
            'manual_quotes' => false,
            'approvals' => new Collection,
            'referrals' => new Collection,
        ];
    }
}
