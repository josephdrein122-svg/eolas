<?php

namespace App\Http\Controllers;

use App\Models\PolicyTransaction;
use App\Support\PageSize;
use Illuminate\View\View;

class FinanceController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('finance.view'), 403);

        return view('finance.index', [
            'transactions' => PolicyTransaction::query()->with('policy.customer')->whereHas('policy')->latest()->paginate(PageSize::from(request()))->withQueryString(),
        ]);
    }
}
