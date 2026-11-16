<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Models\Brand;
use App\Models\Quotation;
use App\Services\Motor\PrivateCarWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Online Private Car quotations that an agent still needs to finish.
 * All Sport's underwriter panel is a different queue and is not included.
 */
class PrivateCarInterventionQueue
{
    public function __construct(private PrivateCarWorkflow $workflow) {}

    public function online(Brand $brand): bool
    {
        return $this->workflow->mode($brand) === 'online';
    }

    /**
     * @return array{referred: int, incomplete: int, awaiting: int, abandoned: int}
     */
    public function counts(Brand $brand): array
    {
        return [
            'referred' => $this->referred($brand)->count(),
            'incomplete' => $this->incomplete($brand)->count(),
            'awaiting' => $this->awaiting($brand)->count(),
            'abandoned' => $this->abandoned($brand)->count(),
        ];
    }

    /**
     * @return array{referred: Collection<int, Quotation>, incomplete: Collection<int, Quotation>, awaiting: Collection<int, Quotation>, abandoned: Collection<int, Quotation>}
     */
    public function groups(Brand $brand): array
    {
        return [
            'referred' => $this->referred($brand)->with(['customer', 'product'])->latest()->limit(50)->get(),
            'incomplete' => $this->incomplete($brand)->with(['customer', 'product'])->latest()->limit(50)->get(),
            'awaiting' => $this->awaiting($brand)->with(['customer', 'product'])->latest()->limit(50)->get(),
            'abandoned' => $this->abandoned($brand)->with(['customer', 'product'])->latest()->limit(50)->get(),
        ];
    }

    /**
     * @return Builder<Quotation>
     */
    private function referred(Brand $brand): Builder
    {
        return $this->base($brand)->where('status', QuoteStatus::Referred);
    }

    /**
     * @return Builder<Quotation>
     */
    private function incomplete(Brand $brand): Builder
    {
        return $this->base($brand)
            ->where('status', QuoteStatus::Draft)
            ->where(function (Builder $query): void {
                $query->whereNull('current_step')->orWhere('current_step', '!=', 'result');
            });
    }

    /**
     * @return Builder<Quotation>
     */
    private function awaiting(Brand $brand): Builder
    {
        return $this->base($brand)
            ->where('status', QuoteStatus::Draft)
            ->where('current_step', 'result');
    }

    /**
     * @return Builder<Quotation>
     */
    private function abandoned(Brand $brand): Builder
    {
        return $this->base($brand)->where('status', QuoteStatus::Expired);
    }

    /**
     * @return Builder<Quotation>
     */
    private function base(Brand $brand): Builder
    {
        return Quotation::query()
            ->where('brand_id', $brand->id)
            ->where('source', 'quote_buy')
            ->whereHas('product', fn (Builder $query) => $query->where('code', 'private_car'));
    }
}
