<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Services\Customers\CustomerService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerPortalController extends Controller
{
    public function login(): View
    {
        return view('portal.login');
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $email = strtolower($request->string('email')->trim()->toString());
        $matches = Customer::withoutGlobalScopes()
            ->whereNotNull('portal_password')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->get();

        $customer = $matches->count() === 1 ? $matches->first() : null;

        if (! $customer instanceof Customer || ! Hash::check($request->string('password')->toString(), (string) $customer->portal_password)) {
            return back()
                ->withErrors(['email' => 'Those details were not recognised.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();
        $request->session()->put('portal_customer_id', $customer->id);

        return redirect()->route('portal.home');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget('portal_customer_id');
        $request->session()->regenerate();

        return redirect()->route('portal.login');
    }

    public function home(Request $request): View
    {
        $customer = $this->customer($request);

        return view('portal.home', [
            'customer' => $customer,
            'policies' => $this->policiesFor($customer),
        ]);
    }

    public function policies(Request $request): View
    {
        return view('portal.policies', [
            'customer' => $this->customer($request),
            'policies' => $this->policiesFor($this->customer($request)),
        ]);
    }

    public function documents(Request $request): View
    {
        $customer = $this->customer($request);

        return view('portal.documents', [
            'customer' => $customer,
            'documents' => Document::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->where('shared_on_portal', true)
                ->latest()
                ->get(),
        ]);
    }

    public function download(Request $request, string $document): StreamedResponse
    {
        $customer = $this->customer($request);
        $record = Document::withoutGlobalScopes()->find($document);

        abort_unless($record instanceof Document && $record->customer_id === $customer->id && $record->shared_on_portal, 404);
        abort_unless(Storage::disk($record->disk)->exists($record->path), 404);

        return Storage::disk($record->disk)->download($record->path, $record->name);
    }

    public function updateAddress(Request $request, CustomerService $customers): RedirectResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'line_1' => ['required', 'string', 'max:200'],
            'line_2' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:12'],
        ]);
        $address = $customer->addresses()->where('is_primary', true)->first();

        if ($address === null) {
            $customers->addAddress($customer, $data + ['type' => 'correspondence', 'is_primary' => true]);
        } else {
            $address->update($data);
        }

        return back()->with('status', 'Address saved.');
    }

    public function support(Request $request): View
    {
        return view('portal.support', [
            'customer' => $this->customer($request),
        ]);
    }

    private function customer(Request $request): Customer
    {
        $customer = $request->attributes->get('portalCustomer');

        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }

    /**
     * @return Collection<int, InsurancePolicy>
     */
    private function policiesFor(Customer $customer): Collection
    {
        return InsurancePolicy::withoutGlobalScopes()
            ->with('product')
            ->where('customer_id', $customer->id)
            ->orderByDesc('inception_date')
            ->get();
    }
}
