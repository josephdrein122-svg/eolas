<?php

namespace App\Http\Controllers;

use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Services\Documents\CoverComparison;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CoverComparisonController extends Controller
{
    public function show(Request $request, Quotation $quotation, CoverComparison $comparison): View
    {
        abort_unless($request->user()->hasPermission('quotes.view'), 403);
        $options = InsurerQuoteOption::query()
            ->where('quote_version_id', $quotation->latestVersion?->id)
            ->get();
        $selected = array_values(array_filter((array) $request->input('options', [])));

        return view('quotations.cover-comparison', [
            'quotation' => $quotation,
            'options' => $options,
            'columns' => count($selected) >= 2 ? $comparison->compare($quotation, $selected) : [],
            'selected' => $selected,
        ]);
    }
}
