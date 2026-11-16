<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\User;
use App\Services\Customers\CustomerService;
use App\Services\Insurance\InsurancePolicyService;
use App\Services\Insurance\QuotationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use RuntimeException;

class DemoCustomerJourneySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demonstration customer journeys are only available in local development and the test suite.');
        }

        if (! config('integrations.demo_journey_seed')) {
            throw new RuntimeException('Demonstration customer journeys stay switched off until EOLAS_ALLOW_DEMO_JOURNEY_SEED is enabled on a dedicated development database.');
        }

        if (Customer::withoutGlobalScopes()->where('email', 'nora.pendle@example.com')->exists()) {
            return;
        }

        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $car = Product::query()->where('code', 'private_car')->firstOrFail();
        $cycle = Product::query()->where('code', 'cycle')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        Auth::login($alex);
        Context::add('brand_id', $harbour->id);

        $customers = app(CustomerService::class);
        $policies = app(InsurancePolicyService::class);
        $quotations = app(QuotationService::class);

        $nora = $this->person($customers, 'Nora', 'Pendle', 'nora.pendle@example.com', 'EX1 1NP');
        $this->policy($policies, $nora, $car, $insurer->id, 'live', '2026-01-15', '2027-01-14', '642.18', '77.06', '25.00', 'Demonstration record for Nora Pendle. This is not an insurer-issued policy.');

        $owen = $this->person($customers, 'Owen', 'Lapsed', 'owen.lapsed@example.com', 'EX2 2OL');
        $this->policy($policies, $owen, $car, $insurer->id, 'lapsed', '2024-03-01', '2025-02-28', '418.40', '50.21', '20.00', 'Demonstration expired record for Owen Lapsed. This is not an insurer-issued policy.');

        $priya = $this->person($customers, 'Priya', 'Multi', 'priya.multi@example.com', 'EX3 3PM');
        $this->policy($policies, $priya, $car, $insurer->id, 'live', '2026-02-01', '2027-01-31', '890.00', '106.80', '35.00', 'Demonstration private car record for Priya Multi. This is not an insurer-issued policy.');
        $this->policy($policies, $priya, $cycle, $insurer->id, 'live', '2026-04-01', '2027-03-31', '126.50', '15.18', '0.00', 'Demonstration cycle record for Priya Multi. This is not an insurer-issued policy.');

        $quinn = $this->person($customers, 'Quinn', 'Draft', 'quinn.draft@example.com', 'EX4 4QD');
        $this->policy($policies, $quinn, $car, $insurer->id, 'live', '2025-11-01', '2026-10-31', '734.22', '88.11', '25.00', 'Demonstration private car record for Quinn Draft. This is not an insurer-issued policy.');
        $quotations->create($quinn, [
            'product_id' => $cycle->id,
            'inception_date' => '2026-12-01',
            'risk_summary' => 'Demonstration draft quotation for Quinn Draft. No insurer was contacted.',
        ]);

        Auth::logout();
        Context::forget('brand_id');
    }

    private function person(CustomerService $customers, string $first, string $last, string $email, string $postcode): Customer
    {
        $result = $customers->create([
            'type' => 'individual',
            'title' => 'Mx',
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'line_1' => '1 Demonstration Lane',
            'city' => 'Exampletown',
            'postcode' => $postcode,
            'country' => 'GB',
            'confirm_not_duplicate' => true,
        ]);

        if (! $result->customer instanceof Customer) {
            throw new RuntimeException('The demonstration customer could not be created.');
        }

        return $result->customer;
    }

    private function policy(
        InsurancePolicyService $policies,
        Customer $customer,
        Product $product,
        string $insurerId,
        string $status,
        string $inception,
        string $expiry,
        string $gross,
        string $ipt,
        string $fees,
        string $note,
    ): void {
        $policies->create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurerId,
            'status' => $status,
            'inception_date' => $inception,
            'expiry_date' => $expiry,
            'gross_premium' => $gross,
            'ipt' => $ipt,
            'fees' => $fees,
            'risk_summary' => $note,
        ]);
    }
}
