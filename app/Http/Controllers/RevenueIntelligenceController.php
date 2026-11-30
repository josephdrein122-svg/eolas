<?php

namespace App\Http\Controllers;

use App\Enums\QuoteStatus;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RevenueInsightState;
use App\Models\Team;
use App\Models\User;
use App\Services\Intelligence\RevenueInsights;
use App\Services\Intelligence\RevenueReport;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RevenueIntelligenceController extends Controller
{
    public function index(Request $request, RevenueReport $report, RevenueInsights $insights): View
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);
        $filters = $request->only(['from', 'to', 'product', 'insurer', 'scheme', 'agent', 'team', 'status']);
        $commercial = $request->user()->hasPermission('reports.commercial');

        return view('intelligence.revenue', [
            'report' => $report->summarise($filters, $commercial),
            'insights' => $insights->find($filters),
            'commercial' => $commercial,
            'products' => Product::query()->orderBy('name')->get(['id', 'name']),
            'agents' => User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id')))->orderBy('name')->get(['id', 'name']),
            'teams' => Team::query()->where('brand_id', Context::get('brand_id'))->orderBy('name')->get(['id', 'name']),
            'statuses' => QuoteStatus::cases(),
            'canAct' => $request->user()->hasPermission('tasks.manage'),
            'canPrice' => $request->user()->hasPermission('pricing.view'),
        ]);
    }

    public function export(Request $request, RevenueReport $report): StreamedResponse
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);
        $rows = $report->summarise($request->only(['from', 'to', 'product', 'insurer', 'scheme', 'agent', 'team', 'status']), false)['rows'];

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Reference', 'Status', 'Created']);

            foreach ($rows as $row) {
                fputcsv($handle, [$row['reference'], $row['status'], $row['created']]);
            }

            fclose($handle);
        }, 'revenue-quotations.csv', ['Content-Type' => 'text/csv']);
    }

    public function state(Request $request, RevenueInsights $insights): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);
        $data = $request->validate([
            'fingerprint' => ['required', 'string', 'size:64'],
            'kind' => ['required', 'string', 'max:40'],
            'insight_status' => ['required', 'in:acknowledged,dismissed'],
        ]);
        $known = collect($insights->find($request->only(['from', 'to', 'product', 'insurer', 'scheme', 'agent', 'team', 'status'])))
            ->firstWhere('fingerprint', $data['fingerprint']);

        abort_unless(is_array($known), 404);

        RevenueInsightState::query()->updateOrCreate(
            ['brand_id' => Context::get('brand_id'), 'fingerprint' => $data['fingerprint']],
            ['kind' => $known['kind'], 'status' => $data['insight_status'], 'user_id' => $request->user()->id],
        );

        return back()->with('status', 'Insight '.$data['insight_status'].'.');
    }

    public function task(Request $request, RevenueInsights $insights, TaskService $tasks): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('tasks.manage'), 403);
        $data = $request->validate([
            'fingerprint' => ['required', 'string', 'size:64'],
            'assigned_user_id' => ['nullable', 'ulid'],
        ]);
        $known = collect($insights->find($request->only(['from', 'to', 'product', 'insurer', 'scheme', 'agent', 'team', 'status'])))
            ->firstWhere('fingerprint', $data['fingerprint']);
        abort_unless(is_array($known), 404);
        $created = 0;

        foreach (array_slice($known['quotation_ids'], 0, 25) as $id) {
            $quotation = Quotation::query()->find($id);

            if (! $quotation instanceof Quotation) {
                continue;
            }

            $tasks->create([
                'quotation_id' => $quotation->id,
                'customer_id' => $quotation->customer_id,
                'assigned_user_id' => $data['assigned_user_id'] ?: $request->user()->id,
                'title' => 'Revenue follow-up '.$quotation->reference,
                'description' => $known['title'],
                'due_at' => now()->addDay(),
            ], $quotation->customer);
            $created++;
        }

        return back()->with('status', $created.' follow-up '.($created === 1 ? 'task' : 'tasks').' created.');
    }
}
