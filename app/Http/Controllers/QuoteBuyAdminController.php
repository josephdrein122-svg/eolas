<?php

namespace App\Http\Controllers;

use App\Enums\QuoteStatus;
use App\Models\Quotation;
use App\Support\PageSize;
use Illuminate\Http\Request;
use Illuminate\View\View;

class QuoteBuyAdminController extends Controller
{
    public function index(Request $request): View
    {
        $status = QuoteStatus::tryFrom($request->string('status')->toString());

        $quotations = Quotation::query()
            ->with(['customer', 'product', 'latestVersion.options', 'externalReferences'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(PageSize::from(request()))->withQueryString()
            ->withQueryString();

        return view('quote.admin', [
            'quotations' => $quotations,
            'counts' => [
                'incomplete' => Quotation::query()->where('status', QuoteStatus::Draft)->count(),
                'quoted' => Quotation::query()->where('status', QuoteStatus::Quoted)->count(),
                'referrals' => Quotation::query()->where('status', QuoteStatus::Referred)->count(),
                'declines' => Quotation::query()->where('status', QuoteStatus::Declined)->count(),
                'sales' => Quotation::query()->where('status', QuoteStatus::Converted)->count(),
            ],
        ]);
    }
}
