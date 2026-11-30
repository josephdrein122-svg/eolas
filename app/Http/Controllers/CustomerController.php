<?php

namespace App\Http\Controllers;

use App\Enums\CustomerType;
use App\Enums\PolicyStatus;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Integrations\OpenGi\OpenGiProspectLookup;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\PolicyDocumentRequirement;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Customers\CustomerService;
use App\Services\Quotes\InternalQuoteWriter;
use App\Support\NoteListing;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Customer::class);

        $sortable = ['display_name' => 'display_name', 'type' => 'type', 'status' => 'status'];
        $sort = $sortable[$request->string('sort')->toString()] ?? 'display_name';
        $direction = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        $live = [PolicyStatus::Live, PolicyStatus::Simulated];
        $file = $request->string('file')->toString();
        $openGiAllowed = $this->openGiBrandAllowed();
        $source = $request->string('source')->toString() === 'open-gi' && $openGiAllowed ? 'open-gi' : 'eolas';

        $customers = Customer::query()
            ->with('addresses')
            ->withCount([
                'policies as live_policies_count' => fn ($query) => $query->whereIn('status', $live),
                'quotations',
            ])
            ->when($source === 'open-gi', fn ($query) => $query->whereKey([]))
            ->when($source !== 'open-gi' && $request->string('q')->toString() !== '', fn ($query) => $query->search($request->string('q')->toString()))
            ->when($source !== 'open-gi' && $request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->when($source !== 'open-gi' && $file === 'live', fn ($query) => $query->whereHas('policies', fn ($policies) => $policies->whereIn('status', $live)))
            ->when($source !== 'open-gi' && $file === 'quotes', fn ($query) => $query
                ->whereHas('quotations')
                ->whereDoesntHave('policies', fn ($policies) => $policies->whereIn('status', $live)))
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('customers.index', [
            'customers' => $customers,
            'types' => CustomerType::cases(),
            'searchSource' => $source,
            'openGiAllowed' => $openGiAllowed,
            'openGiResult' => $source === 'open-gi' ? session('open_gi_lookup') : null,
        ]);
    }

    public function openGiLookup(Request $request, OpenGiProspectLookup $lookup): RedirectResponse
    {
        $this->authorize('viewAny', Customer::class);
        abort_unless($this->openGiBrandAllowed(), 403);

        $data = $request->validate([
            'reference' => ['required', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'string', 'max:40'],
            'file' => ['nullable', 'string', 'max:20'],
        ]);

        $query = [
            'source' => 'open-gi',
            'q' => $data['reference'],
        ];

        $references = $lookup->references($data['reference']);

        if ($references === null) {
            return $this->rememberOpenGi($query, [
                'ok' => false,
                'message' => 'Open GI lookup accepts an exact prospect reference only.',
            ]);
        }

        if (config('integrations.providers.open_gi_lookup.enabled') !== true) {
            return $this->rememberOpenGi($query, [
                'ok' => false,
                'message' => 'Open GI lookup is switched off.',
                'reference' => $references['broker'],
            ]);
        }

        $result = $lookup->lookup($references['broker'], $references['policy']);
        unset($result['raw']);

        return $this->rememberOpenGi($query, $result);
    }

    public function openGiQuote(Request $request, CustomerService $customers, InternalQuoteWriter $writer): RedirectResponse
    {
        $this->authorize('create', Customer::class);
        $this->authorize('create', Quotation::class);
        abort_unless($this->openGiBrandAllowed(), 403);

        $data = $request->validate([
            'reference' => ['required', 'string', 'max:40'],
        ]);
        $reference = strtoupper(trim($data['reference']));
        $stored = session('open_gi_lookup');
        $back = ['source' => 'open-gi', 'q' => $reference];

        if (! is_array($stored) || ($stored['ok'] ?? false) !== true || strtoupper((string) ($stored['reference'] ?? '')) !== $reference) {
            return redirect()->route('customers.index', $back)->with('status', 'Look up the prospect again before starting a quotation.');
        }

        $productCode = strtoupper((string) ($stored['product_code'] ?? ''));

        if ($productCode !== '' && $productCode !== 'PC') {
            return redirect()->route('customers.index', $back)->with('status', 'This Open GI prospect is not a private car, so a quotation was not started.');
        }

        $product = Product::query()->where('code', 'private_car')->first();
        $brand = Brand::query()->find(Context::get('brand_id'));

        if (! $product instanceof Product || ! $brand instanceof Brand || ! $brand->products()->whereKey($product->id)->wherePivot('is_active', true)->exists()) {
            return redirect()->route('customers.index', $back)->with('status', 'Private Car is not available for this broker, so a quotation was not started.');
        }

        $profile = is_array($stored['profile'] ?? null) ? $stored['profile'] : [];
        $firstName = trim((string) ($profile['first_name'] ?? ''));
        $lastName = trim((string) ($profile['last_name'] ?? ''));

        if ($firstName === '' && $lastName === '') {
            $firstName = 'Open GI';
            $lastName = $reference;
        }

        $created = $customers->create([
            'type' => CustomerType::Individual->value,
            'title' => $this->openGiText($profile['title'] ?? null, 40),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $this->openGiText($profile['email'] ?? null, 255),
            'phone' => $this->openGiText($profile['phone'] ?? null, 255),
            'mobile' => $this->openGiText($profile['mobile'] ?? null, 255),
            'date_of_birth' => $this->openGiText($profile['date_of_birth'] ?? null, 10),
            'line_1' => $this->openGiText($profile['line_1'] ?? null, 255),
            'line_2' => $this->openGiText($profile['line_2'] ?? null, 255),
            'city' => $this->openGiText($profile['city'] ?? null, 255),
            'county' => $this->openGiText($profile['county'] ?? null, 255),
            'postcode' => $this->openGiText($profile['postcode'] ?? null, 16),
            'confirm_not_duplicate' => true,
        ]);
        $customer = $created->customer;

        if (! $customer instanceof Customer) {
            return redirect()->route('customers.index', $back)->with('status', 'The customer could not be created from this Open GI prospect.');
        }

        $quotation = $writer->start($customer, $product);
        $this->seedOpenGiRisk($writer, $quotation, $profile);
        $customers->addNote($customer, 'Opened from Open GI prospect '.$reference.'.');
        session()->forget('open_gi_lookup');

        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'customer',
        ])->with('status', 'Quotation started from the Open GI prospect. No insurer was contacted.');
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, string>  $query
     */
    private function rememberOpenGi(array $query, array $result): RedirectResponse
    {
        session()->put('open_gi_lookup', $result);

        return redirect()->route('customers.index', $query);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function seedOpenGiRisk(InternalQuoteWriter $writer, Quotation $quotation, array $profile): void
    {
        $registration = strtoupper(preg_replace('/\s+/', '', (string) ($profile['registration'] ?? '')) ?? '');
        $sections = [
            'vehicle' => array_filter([
                'registration' => strlen($registration) <= 12 ? $registration : '',
                'private_mileage' => $this->openGiWholeNumber($profile['private_mileage'] ?? null, 200000),
            ], fn (mixed $value): bool => $value !== '' && $value !== null),
            'address' => array_filter([
                'postcode' => $this->openGiText($profile['postcode'] ?? null, 12),
                'address_line_1' => $this->openGiText($profile['line_1'] ?? null, 120),
                'address_line_2' => $this->openGiText($profile['line_2'] ?? null, 120),
                'city' => $this->openGiText($profile['city'] ?? null, 80),
            ], fn (mixed $value): bool => is_string($value) && $value !== ''),
            'driver' => array_filter([
                'date_of_birth' => $this->openGiText($profile['date_of_birth'] ?? null, 10),
                'ncb_years' => $this->openGiWholeNumber($profile['ncb_years'] ?? null, 30),
            ], fn (mixed $value): bool => $value !== '' && $value !== null),
            'cover' => array_filter([
                'inception_date' => $this->openGiText($profile['inception_date'] ?? null, 10),
            ], fn (mixed $value): bool => is_string($value) && $value !== ''),
        ];

        foreach ($sections as $section => $values) {
            if ($values === []) {
                continue;
            }

            try {
                $quotation = $writer->save($quotation, $section, $values);
            } catch (ValidationException $exception) {
                report($exception);
            }
        }
    }

    private function openGiText(mixed $value, int $max): ?string
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $max);
    }

    private function openGiWholeNumber(mixed $value, int $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (int) $value;

        if ($number < 0 || $number > $max) {
            return null;
        }

        return $number;
    }

    private function openGiBrandAllowed(): bool
    {
        $brand = Brand::query()->find(Context::get('brand_id'));
        $allowed = config('integrations.providers.open_gi_lookup.brands', []);

        return $brand instanceof Brand && is_array($allowed) && in_array($brand->code, $allowed, true);
    }

    public function create(): View
    {
        $this->authorize('create', Customer::class);

        return view('customers.create', ['customer' => new Customer]);
    }

    public function store(StoreCustomerRequest $request, CustomerService $customers): RedirectResponse
    {
        $result = $customers->create($request->validated());

        if ($result->needsConfirmation) {
            return back()->withInput()->with('duplicate_matches', $result->matches->map(fn (array $match): array => [
                'id' => $match['customer']->id,
                'name' => $match['customer']->display_name,
                'reference' => $match['customer']->reference,
                'score' => $match['score'],
                'reasons' => $match['reasons'],
            ])->all());
        }

        return redirect()
            ->route('customers.show', $result->customer)
            ->with('status', 'Customer created. Possible duplicates were left as separate records.');
    }

    public function show(Customer $customer): View
    {
        $this->authorize('view', $customer);

        $tabs = ['overview', 'quotes', 'policies', 'documents', 'communications', 'activity', 'addresses', 'people', 'notes', 'tasks', 'risks'];
        $tab = request()->string('tab')->toString();
        $tab = in_array($tab, $tabs, true) ? $tab : 'overview';

        $customer->load(match ($tab) {
            'addresses' => ['addresses', 'brand'],
            'people' => ['organisationLinks.individual', 'individualLinks.organisation', 'brand'],
            'notes' => ['brand'],
            'risks' => ['vehicles', 'properties', 'brand'],
            default => ['brand'],
        });

        $individuals = $tab === 'people' && $customer->type === CustomerType::Organisation
            ? Customer::query()->where('type', CustomerType::Individual)->orderBy('display_name')->limit(200)->get()
            : collect();
        $organisations = $tab === 'people' && $customer->type === CustomerType::Individual
            ? Customer::query()->where('type', CustomerType::Organisation)->orderBy('display_name')->limit(200)->get()
            : collect();
        $noteListing = app(NoteListing::class);
        $size = PageSize::from(request());
        $quoteStatus = QuoteStatus::tryFrom(request()->string('status')->toString());
        $policyStatus = PolicyStatus::tryFrom(request()->string('status')->toString());
        $policies = $tab === 'overview'
            ? $customer->policies()->with(['product:id,name', 'insurer:id,name'])->orderByDesc('inception_date')->get()
            : collect();
        $records = match ($tab) {
            'quotes' => $customer->quotations()->with('product')->withExists('policy')
                ->when(request()->string('q')->toString() !== '', fn ($query) => $query->where('reference', 'like', '%'.request()->string('q')->toString().'%'))
                ->when($quoteStatus !== null, fn ($query) => $query->where('status', $quoteStatus))
                ->latest()->paginate($size)->withQueryString(),
            'policies' => $customer->policies()->with(['product', 'insurer'])
                ->when($policyStatus !== null, fn ($query) => $query->where('status', $policyStatus))
                ->latest()->paginate($size)->withQueryString(),
            'documents' => $customer->documents()->with('uploader')->latest()->get(),
            'tasks' => $customer->tasks()->with('assignee')->latest()->paginate($size)->withQueryString(),
            'activity' => $customer->activities()->with('causer')->latest('occurred_at')->paginate($size)->withQueryString(),
            default => null,
        };

        return view('customers.show', [
            'customer' => $customer,
            'individuals' => $individuals,
            'organisations' => $organisations,
            'tab' => $tab,
            'records' => $records,
            'activePolicies' => $policies->whereIn('status', [PolicyStatus::Live, PolicyStatus::Simulated])->values(),
            'recordedPolicies' => $policies->where('status', PolicyStatus::Pending)->values(),
            'previousPolicies' => $policies->whereIn('status', [PolicyStatus::Lapsed, PolicyStatus::Cancelled])->values(),
            'recentQuotations' => $tab === 'overview'
                ? $customer->quotations()->with('product:id,name')->latest('updated_at')->limit(5)->get()
                : collect(),
            'documentRequirements' => $tab === 'documents'
                ? PolicyDocumentRequirement::query()->where('customer_id', $customer->id)->with(['document.uploader'])->orderBy('label')->get()
                : collect(),
            'quotationCount' => $tab === 'overview' ? $customer->quotations()->count() : 0,
            'openTaskCount' => $tab === 'overview'
                ? $customer->tasks()->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])->count()
                : 0,
            'recentActivity' => $tab === 'overview'
                ? $customer->activities()->latest('occurred_at')->limit(5)->get()
                : collect(),
            'customerNotes' => $tab === 'notes' ? $noteListing->page($customer->notes(), request()) : null,
            'noteAuthors' => $tab === 'notes' ? $noteListing->authors($customer->notes()) : collect(),
            'recentNotes' => $tab === 'overview'
                ? $customer->notes()->with('author')->latest()->limit(3)->get()
                : collect(),
            'previewQuotation' => $tab === 'quotes' && request()->filled('preview')
                ? $customer->quotations()->with(['product', 'latestVersion'])->find(request()->string('preview')->toString())
                : null,
            'brokerReferences' => $customer->quotations()
                ->where(function ($query): void {
                    $query->whereNotNull('purchased_broker_reference')
                        ->orWhereNotNull('simulated_broker_reference')
                        ->orWhereNotNull('provider_broker_reference');
                })
                ->latest()
                ->limit(3)
                ->get(),
        ]);
    }

    public function edit(Customer $customer): View
    {
        $this->authorize('update', $customer);

        return view('customers.edit', ['customer' => $customer]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $customers->update($customer, $request->validated());

        return redirect()->route('customers.show', $customer)->with('status', 'Customer updated.');
    }

    public function storeVehicle(Request $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $this->authorize('update', $customer);

        $data = $request->validate([
            'registration' => ['nullable', 'string', 'max:20'],
            'make' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'use' => ['nullable', 'string', 'max:80'],
            'value' => ['nullable', 'numeric', 'min:0'],
        ]);

        $customers->addVehicle($customer, $data);

        return back()->with('status', 'Vehicle added.');
    }

    public function storeProperty(Request $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $this->authorize('update', $customer);

        $data = $request->validate([
            'line_1' => ['required', 'string', 'max:200'],
            'line_2' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:12'],
            'property_type' => ['nullable', 'string', 'max:80'],
            'rebuild_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        $customers->addProperty($customer, $data);

        return back()->with('status', 'Property added.');
    }
}
