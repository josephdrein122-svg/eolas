<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\Task;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('reports.view'), 403);

        return view('reports.index', [
            'counts' => [
                'Customers' => Customer::query()->count(),
                'Quotations' => Quotation::query()->count(),
                'Policies' => InsurancePolicy::query()->count(),
                'Open tasks' => Task::query()->whereNotIn('status', ['completed', 'cancelled'])->count(),
                'Claims and complaints' => Claim::query()->count(),
            ],
        ]);
    }
}
