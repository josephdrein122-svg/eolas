<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SearchController extends Controller
{
    public function index(Request $request): View
    {
        $term = trim($request->string('q')->toString());
        $customers = collect();
        $quotations = collect();
        $policies = collect();

        if ($term !== '') {
            if ($request->user()->hasPermission('customers.view')) {
                $customers = Customer::query()->search($term)->orderBy('display_name')->limit(8)->get();
            }
            if ($request->user()->hasPermission('quotes.view')) {
                $quotations = Quotation::query()->with('customer')->where('reference', 'like', '%'.addcslashes($term, '%_\\').'%')->limit(8)->get();
            }
            if ($request->user()->hasPermission('policies.view')) {
                $policies = InsurancePolicy::query()->with('customer')->where('policy_number', 'like', '%'.addcslashes($term, '%_\\').'%')->limit(8)->get();
            }
        }

        return view('search.index', compact('term', 'customers', 'quotations', 'policies'));
    }
}
