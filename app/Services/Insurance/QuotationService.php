<?php

namespace App\Services\Insurance;

use App\Enums\QuoteStatus;
use App\Models\Customer;
use App\Models\InsurerQuoteOption;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Services\Commercial\ConfigurationSnapshot;
use App\Services\ReferenceGenerator;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationService
{
    public function __construct(
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
        private ConfigurationSnapshot $configuration,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Customer $customer, array $data): Quotation
    {
        $product = Product::query()->with('versions')->findOrFail($data['product_id']);
        $brand = $customer->brand;

        if (! $brand->products()->whereKey($product->id)->wherePivot('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'product_id' => 'That product is not available for the selected brand.',
            ]);
        }

        $gross = Money::of($data['gross_premium'] ?? null);
        $ipt = Money::of($data['ipt'] ?? null) ?? '0.00';
        $fees = Money::of($data['fees'] ?? null) ?? '0.00';
        $total = $gross === null ? null : Money::sum($gross, $ipt, $fees);

        return DB::transaction(function () use ($customer, $data, $product, $brand, $gross, $ipt, $fees, $total): Quotation {
            $version = $product->currentVersion();

            $quotation = Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'product_version_id' => $version?->id,
                'reference' => $this->references->next($brand, 'quotation', 'QTE'),
                'status' => $gross === null ? QuoteStatus::Draft : QuoteStatus::Quoted,
                'source' => 'manual',
                'inception_date' => $data['inception_date'],
                'expiry_date' => $data['expiry_date'] ?? null,
                'currency' => 'GBP',
            ]);

            $quoteVersion = $quotation->versions()->create([
                'version_number' => 1,
                'status' => $quotation->status,
                'proposal_data' => [
                    'risk_summary' => $data['risk_summary'] ?? null,
                    'vehicle_registration' => $data['vehicle_registration'] ?? null,
                    'demonstration' => true,
                    'commercial_configuration' => $this->configuration->capture($quotation),
                ],
                'gross_premium' => $gross,
                'ipt' => $gross === null ? null : $ipt,
                'fees' => $gross === null ? null : $fees,
                'total' => $total,
                'created_by' => auth()->id(),
            ]);

            if (! empty($data['insurer_id']) && $gross !== null) {
                InsurerQuoteOption::query()->create([
                    'quote_version_id' => $quoteVersion->id,
                    'insurer_id' => $data['insurer_id'],
                    'scheme_id' => $data['scheme_id'] ?? null,
                    'status' => QuoteStatus::Quoted,
                    'gross_premium' => $gross,
                    'ipt' => $ipt,
                    'fees' => $fees,
                    'total' => $total,
                    'currency' => 'GBP',
                    'response_data' => [
                        'demonstration' => true,
                        'note' => 'Manually entered demonstration option. No insurer was contacted.',
                    ],
                    'quoted_at' => now(),
                ]);
            }

            $this->activity->record($quotation, 'quotation.created', 'Quotation '.$quotation->reference.' created.', $customer->id, [
                'product' => $product->code,
                'demonstration' => true,
            ]);

            return $quotation;
        });
    }
}
