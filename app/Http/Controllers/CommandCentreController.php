<?php

namespace App\Http\Controllers;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Product;
use App\Models\UnderwriterSubmission;
use App\Services\Commercial\CommandCentre;
use App\Services\Commercial\CommercialIntelligence;
use App\Services\Underwriting\SubmissionEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class CommandCentreController extends Controller
{
    public function index(Request $request, CommandCentre $centre, CommercialIntelligence $intelligence, SubmissionEvidence $evidence): View
    {
        abort_unless($request->user()?->hasPermission('manager.command_center.view'), 403);

        $period = $request->string('period')->toString();

        if (! in_array($period, ['today', 'week', 'month', 'year'], true)) {
            $period = (string) $request->session()->get('command-centre.period', 'month');
        }

        $productId = $request->string('product')->toString();
        $brandProducts = Product::query()
            ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
            ->pluck('id');

        if ($productId !== '' && ! $brandProducts->contains($productId)) {
            abort(404);
        }

        if ($productId === '') {
            $productId = null;
        }

        $request->session()->put('command-centre.period', $period);

        return view('command-centre.index', [
            'report' => $centre->present($period, $productId, (bool) $request->user()?->hasPermission('finance.view')),
            'periods' => ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'Year to date'],
            'insights' => $intelligence->review($productId),
            'evidence' => $evidence->recorded(),
            'overdueSubmissions' => UnderwriterSubmission::query()
                ->with(['quotation.customer', 'organisation', 'assignee'])
                ->whereIn('status', [UnderwriterSubmissionStatus::AwaitingResponse, UnderwriterSubmissionStatus::InformationRequested])
                ->whereNotNull('follow_up_on')
                ->whereDate('follow_up_on', '<', now()->toDateString())
                ->orderBy('follow_up_on')
                ->limit(8)
                ->get(),
        ]);
    }
}
