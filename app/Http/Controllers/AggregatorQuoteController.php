<?php

namespace App\Http\Controllers;

use App\Models\Quotation;
use App\Services\Quotes\AggregatorIntake;
use App\Services\Quotes\AggregatorTaxiQuestions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AggregatorQuoteController extends Controller
{
    public function create(AggregatorTaxiQuestions $questions): View
    {
        $this->authorize('create', Quotation::class);

        return view('quotations.aggregator', [
            'sections' => $questions->sections(),
            'defaults' => $questions->defaults(),
        ]);
    }

    public function store(Request $request, AggregatorTaxiQuestions $questions, AggregatorIntake $intake): RedirectResponse
    {
        $this->authorize('create', Quotation::class);
        $validated = $request->validate($questions->rules());
        $quotation = $intake->receive($validated['answers']);

        return redirect()
            ->route('quotations.show', $quotation)
            ->with('status', 'Aggregator quote stored. The prices shown are simulated. No insurer was contacted.');
    }
}
