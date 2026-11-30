<?php

namespace App\Http\Controllers;

use App\Enums\CustomerType;
use App\Http\Requests\StoreCustomerRelationshipRequest;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use Illuminate\Http\RedirectResponse;

class CustomerRelationshipController extends Controller
{
    public function store(StoreCustomerRelationshipRequest $request, Customer $customer, CustomerService $customers): RedirectResponse
    {
        $data = $request->validated();

        if ($customer->type === CustomerType::Individual) {
            $organisation = Customer::query()->findOrFail($data['organisation_id']);
            $data['individual_id'] = $customer->id;
            $customers->linkPeople($organisation, $data);
        } else {
            $customers->linkPeople($customer, $data);
        }

        return back()->with('status', 'The records were linked.');
    }
}
