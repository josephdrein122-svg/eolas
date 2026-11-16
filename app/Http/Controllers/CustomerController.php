<?php

namespace App\Http\Controllers;

use App\Enums\CustomerType;
use App\Enums\PolicyStatus;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Customer::class);

        $sortable = ['display_name' => 'display_name', 'type' => 'type', 'status' => 'status'];
        $sort = $sortable[$request->string('sort')->toString()] ?? 'display_name';
        $direction = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        $customers = Customer::query()
            ->with('addresses')
            ->when($request->string('q')->toString() !== '', fn ($query) => $query->search($request->string('q')->toString()))
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('customers.index', [
            'customers' => $customers,
            'types' => CustomerType::cases(),
        ]);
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
            'notes' => ['notes.author', 'brand'],
            'risks' => ['vehicles', 'properties', 'brand'],
            default => ['brand'],
        });

        $individuals = $tab === 'people'
            ? Customer::query()->where('type', CustomerType::Individual)->orderBy('display_name')->limit(200)->get()
            : collect();
        $size = PageSize::from(request());
        $policies = $tab === 'overview'
            ? $customer->policies()->with(['product:id,name', 'insurer:id,name'])->orderByDesc('inception_date')->get()
            : collect();
        $records = match ($tab) {
            'quotes' => $customer->quotations()->with('product')->latest()->paginate($size)->withQueryString(),
            'policies' => $customer->policies()->with(['product', 'insurer'])->latest()->paginate($size)->withQueryString(),
            'documents' => $customer->documents()->latest()->paginate($size)->withQueryString(),
            'tasks' => $customer->tasks()->with('assignee')->latest()->paginate($size)->withQueryString(),
            'activity' => $customer->activities()->with('causer')->latest('occurred_at')->paginate($size)->withQueryString(),
            default => null,
        };

        return view('customers.show', [
            'customer' => $customer,
            'individuals' => $individuals,
            'tab' => $tab,
            'records' => $records,
            'activePolicies' => $policies->where('status', PolicyStatus::Live)->values(),
            'recordedPolicies' => $policies->where('status', PolicyStatus::Pending)->values(),
            'previousPolicies' => $policies->whereIn('status', [PolicyStatus::Lapsed, PolicyStatus::Cancelled])->values(),
            'recentQuotations' => $tab === 'overview'
                ? $customer->quotations()->with('product:id,name')->latest()->limit(5)->get()
                : collect(),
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
