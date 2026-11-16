<?php

namespace App\Http\Controllers;

use App\Models\Renewal;
use App\Support\PageSize;
use Illuminate\View\View;

class RenewalController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('renewals.view'), 403);

        return view('renewals.index', [
            'renewals' => Renewal::query()->with(['policy.customer', 'policy.product', 'assignee'])->orderBy('renewal_date')->paginate(PageSize::from(request()))->withQueryString(),
        ]);
    }
}
