<?php

namespace App\Services\Quotes;

use App\Enums\CustomerType;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Customers\CustomerService;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AggregatorIntake
{
    public function __construct(
        private CustomerService $customers,
        private InternalQuoteWriter $writer,
        private AggregatorTaxiQuestions $questions,
    ) {}

    /**
     * Store a simulated aggregator taxi quote. No insurer and no NVT call is made.
     *
     * @param  array<string, mixed>  $answers
     */
    public function receive(array $answers): Quotation
    {
        $product = $this->taxiProduct();

        if (! $product instanceof Product) {
            throw ValidationException::withMessages([
                'answers' => 'Taxi is not available, so the aggregator quote was not stored.',
            ]);
        }

        $answers['annual_mileage'] = (string) ((int) ($answers['business_mileage'] ?? 0) + (int) ($answers['private_mileage'] ?? 0));
        $result = $this->customers->create([
            'type' => CustomerType::Individual->value,
            'title' => $answers['title'] ?? null,
            'first_name' => $answers['first_name'] ?? null,
            'last_name' => $answers['last_name'] ?? null,
            'email' => $answers['email'] ?? null,
            'phone' => $answers['phone'] ?? null,
            'date_of_birth' => $answers['date_of_birth'] ?? null,
            'line_1' => $answers['address_line_1'] ?? null,
            'city' => $answers['city'] ?? null,
            'postcode' => $answers['postcode'] ?? null,
            'country' => 'GB',
            'confirm_not_duplicate' => true,
        ]);

        if (! $result->customer) {
            throw ValidationException::withMessages([
                'answers.email' => 'The customer could not be stored from this aggregator quote.',
            ]);
        }

        $quotation = $this->writer->start($result->customer, $product, listedOnBrand: false);
        $grouped = $this->grouped($answers);

        foreach (['vehicle', 'cover', 'about', 'licence', 'history'] as $section) {
            $quotation = $this->writer->save($quotation, $section, $grouped[$section] ?? []);
        }

        $aggregator = $this->record($answers, $grouped['aggregator'] ?? []);

        return DB::transaction(function () use ($quotation, $answers, $aggregator): Quotation {
            $quotation->sales_channel = 'aggregator';
            $quotation->source_website = (string) ($answers['aggregator'] ?? '');
            $quotation->save();

            $version = $quotation->latestVersion;
            abort_if($version === null, 404);
            $proposal = $version->proposal_data ?? [];
            $about = is_array($proposal['answers']['about'] ?? null) ? $proposal['answers']['about'] : [];
            $proposal['answers']['about'] = array_merge($about, array_intersect_key($answers, array_flip([
                'title', 'first_name', 'last_name', 'phone', 'email',
            ])));
            $proposal['aggregator'] = $aggregator;
            $version->proposal_data = $proposal;
            $version->save();

            return $quotation->refresh();
        });
    }

    public function taxiProduct(): ?Product
    {
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        $product = Product::query()->where('code', 'taxi')->where('status', 'active')->first();

        if (! $brand instanceof Brand || ! $product instanceof Product) {
            return null;
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, array<string, mixed>>
     */
    private function grouped(array $answers): array
    {
        $stores = ['annual_mileage' => 'cover'];

        foreach ($this->questions->sections() as $section) {
            foreach ($section['fields'] as $field) {
                $stores[$field['name']] = $field['store'];
            }
        }

        $grouped = [];

        foreach ($answers as $name => $value) {
            $store = $stores[$name] ?? 'aggregator';

            if (! in_array($store, ['vehicle', 'cover', 'about', 'licence', 'history', 'aggregator'], true)) {
                $store = 'aggregator';
            }

            $grouped[$store][$name] = $value;
        }

        return $grouped;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function record(array $answers, array $extra): array
    {
        $value = max(1, (float) ($answers['estimated_value'] ?? 1));
        $lowest = round(480 + ($value * 0.08), 2);
        $rates = [
            ['aggregator' => (string) ($answers['aggregator'] ?? 'Aggregator'), 'insurer' => 'Eridge', 'premium' => number_format($lowest, 2, '.', '')],
            ['aggregator' => 'GoCompare', 'insurer' => 'Highway', 'premium' => number_format($lowest + 47.50, 2, '.', '')],
            ['aggregator' => 'Confused.com', 'insurer' => 'Markerstudy', 'premium' => number_format($lowest + 86.00, 2, '.', '')],
        ];
        $best = collect($rates)->sortBy('premium')->first();

        foreach ($rates as $index => $rate) {
            $rates[$index]['best'] = $rate['premium'] === ($best['premium'] ?? null);
        }

        return [
            'name' => (string) ($answers['aggregator'] ?? ''),
            'reference' => (string) ($answers['aggregator_reference'] ?? ''),
            'quoted_on' => (string) ($answers['quoted_on'] ?? ''),
            'simulated' => true,
            'notice' => 'These prices are simulated so an agent can practise the call. No insurer was contacted.',
            'rates' => $rates,
            'answers' => $extra,
        ];
    }
}
