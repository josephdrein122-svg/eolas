<?php

namespace Database\Seeders;

use App\Enums\CommunicationChannel;
use App\Enums\IntegrationProvider;
use App\Enums\TaskPriority;
use App\Models\Brand;
use App\Models\CommunicationTemplate;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Insurer;
use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Models\Scheme;
use App\Models\Team;
use App\Models\TelephoneCall;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\Customers\CustomerService;
use App\Services\Insurance\InsurancePolicyService;
use App\Services\Insurance\QuotationService;
use App\Services\Tasks\TaskService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use RuntimeException;

class DemoOperationsSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demonstration operations are only seeded for local development and the automated test suite.');
        }

        if (Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->exists()) {
            return;
        }

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $casey = User::query()->where('email', 'casey.brooks@eolas.test')->firstOrFail();
        $sales = Team::query()->where('code', 'SALES')->where('brand_id', $riviera->id)->firstOrFail();

        Auth::login($sam);
        Context::add('brand_id', $riviera->id);

        $customers = app(CustomerService::class);
        $helen = $customers->create([
            'type' => 'individual',
            'title' => 'Ms',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.cartwright@example.com',
            'mobile' => '07700 900 123',
            'line_1' => '18 Kingsway',
            'city' => 'Brighton',
            'postcode' => 'BN1 4GH',
            'country' => 'GB',
        ])->customer;

        $taxis = $customers->create([
            'type' => 'organisation',
            'organisation_name' => 'North Quay Taxis Ltd',
            'trading_name' => 'North Quay Taxis',
            'company_number' => '99999911',
            'email' => 'office@northquay.example',
            'phone' => '01273 000 220',
            'line_1' => 'Unit 4, North Quay',
            'city' => 'Brighton',
            'postcode' => 'BN1 1QT',
            'country' => 'GB',
        ])->customer;

        $customers->linkPeople($taxis, [
            'individual_id' => $helen->id,
            'relationship_type' => 'director',
            'job_title' => 'Director',
            'is_primary_contact' => true,
        ]);
        $customers->addNote($taxis, 'Demonstration note. Helen is the primary contact for the taxi fleet. This record was not imported from a live insurer.', false);
        $customers->addVehicle($taxis, [
            'registration' => 'DE24 OLA',
            'make' => 'Skoda',
            'model' => 'Octavia',
            'year' => 2022,
            'use' => 'Private hire',
        ]);

        $tasks = app(TaskService::class);
        $tasks->create([
            'title' => 'Call North Quay about the fleet renewal',
            'description' => 'Demonstration task. No call has been placed through a telephony provider.',
            'priority' => TaskPriority::High->value,
            'due_at' => now()->subDay(),
            'assigned_user_id' => $sam->id,
            'team_id' => $sales->id,
        ], $taxis);
        $tasks->create([
            'title' => 'Send the quotation summary when communications are connected',
            'priority' => TaskPriority::Normal->value,
            'due_at' => now()->addDays(3),
            'assigned_user_id' => $sam->id,
            'team_id' => $sales->id,
        ], $helen);

        $taxi = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $scheme = Scheme::query()->where('code', 'TAXI-DEMO')->firstOrFail();

        app(QuotationService::class)->create($taxis, [
            'product_id' => $taxi->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'scheme_id' => $scheme->id,
            'gross_premium' => '1240.00',
            'ipt' => '148.80',
            'fees' => '35.00',
            'risk_summary' => 'Demonstration taxi proposal for one private hire vehicle.',
            'vehicle_registration' => 'DE24 OLA',
        ]);

        app(InsurancePolicyService::class)->create([
            'customer_id' => $taxis->id,
            'product_id' => $taxi->id,
            'insurer_id' => $insurer->id,
            'scheme_id' => $scheme->id,
            'gross_premium' => '1180.00',
            'ipt' => '141.60',
            'fees' => '35.00',
            'inception_date' => now()->subMonths(6)->toDateString(),
            'expiry_date' => now()->addMonths(6)->toDateString(),
        ]);

        $conversation = Conversation::query()->create([
            'brand_id' => $riviera->id,
            'customer_id' => $taxis->id,
            'subject' => 'Manual call log',
            'channel' => CommunicationChannel::Phone,
            'status' => 'closed',
            'assigned_user_id' => $sam->id,
        ]);
        TelephoneCall::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'to_number' => '01273 000 220',
            'outcome' => 'Logged by staff. Not placed through a telephony provider.',
            'notes' => 'Helen asked for the renewal pack to be prepared.',
            'started_at' => now()->subDays(2),
        ]);

        CommunicationTemplate::query()->create([
            'brand_id' => $riviera->id,
            'channel' => CommunicationChannel::Email,
            'name' => 'Renewal invitation draft',
            'subject' => 'Your renewal',
            'body' => 'This template is not connected to an email provider.',
            'is_active' => true,
        ]);

        Auth::login($casey);
        Context::add('brand_id', $harbour->id);
        app(CustomerService::class)->create([
            'type' => 'individual',
            'first_name' => 'Owen',
            'last_name' => 'Blake',
            'email' => 'owen.blake@example.com',
            'line_1' => '9 The Hard',
            'city' => 'Portsmouth',
            'postcode' => 'PO1 3DT',
            'country' => 'GB',
        ]);

        foreach ([$riviera, $harbour] as $brand) {
            foreach (IntegrationProvider::cases() as $provider) {
                IntegrationConnection::query()->updateOrCreate(
                    ['brand_id' => $brand->id, 'provider' => $provider->value, 'environment' => 'local'],
                    ['enabled' => false, 'status' => 'disabled', 'settings' => ['live_calls' => false]],
                );
            }
        }

        $sam->notify(new StaffNotification('Demonstration notification', 'This is sample data for the Riviera brand.', route('tasks.index')));
        Auth::logout();
    }
}
