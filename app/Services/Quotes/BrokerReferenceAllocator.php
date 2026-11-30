<?php

namespace App\Services\Quotes;

use App\Models\Brand;
use App\Models\Quotation;
use App\Services\ReferenceGenerator;
use App\Support\BrokerReferenceStem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Allocates simulated broker references from locked per-brand sequences.
 *
 * The next number is never derived by counting quotations. A number that has
 * been issued is not reused after a failed payment or a deleted test record.
 */
class BrokerReferenceAllocator
{
    public function __construct(private ReferenceGenerator $references) {}

    public function allocate(Quotation $quotation, string $kind): string
    {
        if (! in_array($kind, ['handoff', 'purchase'], true)) {
            throw ValidationException::withMessages([
                'reference' => 'That broker reference sequence is not available.',
            ]);
        }

        return DB::transaction(function () use ($quotation, $kind): string {
            $locked = Quotation::query()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $column = $kind === 'purchase' ? 'purchased_broker_reference' : 'simulated_broker_reference';
            $existing = $locked->getAttribute($column);

            if (is_string($existing) && $existing !== '') {
                $quotation->setAttribute($column, $existing);

                return $existing;
            }

            $locked->loadMissing(['customer', 'product', 'brand']);
            $brand = $locked->brand;

            if (! $brand instanceof Brand) {
                throw ValidationException::withMessages([
                    'reference' => 'The quotation has no brand, so a broker reference was not allocated.',
                ]);
            }

            $suffix = null;

            if ($kind === 'purchase') {
                $configured = config('broker_references.suffixes.'.$locked->product?->code);
                if (! is_string($configured) || preg_match('/^[A-Z0-9]{2,8}$/', $configured) !== 1) {
                    throw ValidationException::withMessages([
                        'purchase' => 'No purchase reference suffix is configured for this product.',
                    ]);
                }
                $suffix = $configured;
            }

            $reference = $this->unused(
                $locked,
                $brand,
                $kind === 'purchase' ? 'broker_purchase' : 'broker_handoff',
                BrokerReferenceStem::from($locked->customer),
                $kind === 'purchase' ? 2 : 3,
                $suffix,
            );
            $locked->update([$column => $reference]);
            $quotation->setAttribute($column, $reference);

            return $reference;
        });
    }

    private function unused(Quotation $quotation, Brand $brand, string $type, string $stem, int $width, ?string $suffix): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $number = $this->references->nextInteger($brand, $type);
            $reference = $stem.str_pad((string) $number, $width, '0', STR_PAD_LEFT);

            if ($suffix !== null) {
                $reference .= ' '.$suffix;
            }

            $taken = Quotation::withTrashed()
                ->where('brand_id', $quotation->brand_id)
                ->where(function ($query) use ($reference): void {
                    $query->where('simulated_broker_reference', $reference)
                        ->orWhere('purchased_broker_reference', $reference)
                        ->orWhere('provider_broker_reference', $reference);
                })
                ->exists();

            if (! $taken) {
                return $reference;
            }
        }

        throw ValidationException::withMessages([
            'reference' => 'A unique broker reference could not be allocated.',
        ]);
    }
}
