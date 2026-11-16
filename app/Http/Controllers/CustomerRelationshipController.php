<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCustomerRelationshipRequest;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use Illuminate\Http\RedirectResponse;

class CustomerRelationshipController extends Controller
{
    public function store(StoreCustomerRelationshipRequest $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $customers->linkPeople($customer, $request->validated());

        return back()->with('status', 'Person linked to the organisation.');
    }
}
