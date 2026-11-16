<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCustomerAddressRequest;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use Illuminate\Http\RedirectResponse;

class CustomerAddressController extends Controller
{
    public function store(StoreCustomerAddressRequest $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $customers->addAddress($customer, $request->validated());

        return back()->with('status', 'Address added.');
    }
}
