<?php

namespace App\Http\Controllers;

use App\Enums\IngestionStatus;
use App\Enums\IntegrationProvider;
use App\Enums\ReconciliationStatus;
use App\Jobs\ProcessIngestionEvent;
use App\Models\IngestionEvent;
use App\Services\Ingestion\IncomingEventReceiver;
use App\Support\PageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IngestionEventController extends Controller
{
    public function store(Request $request, string $provider, IncomingEventReceiver $receiver): JsonResponse
    {
        return $receiver->accept(
            $provider,
            $request->getContent(),
            $request->header('X-Eolas-Timestamp'),
            $request->header('X-Eolas-Signature'),
        );
    }

    public function index(Request $request): View
    {
        abort_unless(auth()->user()->hasPermission('integrations.view'), 403);

        $status = IngestionStatus::tryFrom($request->string('status')->toString());
        $reconciliation = ReconciliationStatus::tryFrom($request->string('reconciliation')->toString());
        $provider = IntegrationProvider::tryFrom($request->string('provider')->toString());

        return view('integrations.events', [
            'events' => IngestionEvent::query()
                ->with(['customer', 'quotation', 'policy'])
                ->when($status, fn ($query) => $query->where('status', $status))
                ->when($reconciliation, fn ($query) => $query->where('reconciliation_status', $reconciliation))
                ->when($provider, fn ($query) => $query->where('provider', $provider))
                ->latest()
                ->paginate(PageSize::from(request()))->withQueryString()
                ->withQueryString(),
            'statuses' => IngestionStatus::cases(),
            'reconciliations' => ReconciliationStatus::cases(),
        ]);
    }

    public function show(IngestionEvent $ingestionEvent): View
    {
        abort_unless(auth()->user()->hasPermission('integrations.view'), 403);
        $ingestionEvent->load(['customer', 'quotation.product', 'policy.product']);

        return view('integrations.event', ['event' => $ingestionEvent]);
    }

    public function replay(IngestionEvent $ingestionEvent): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('integrations.manage'), 403);

        if ($ingestionEvent->status === IngestionStatus::Failed) {
            $ingestionEvent->status = IngestionStatus::Accepted;
            $ingestionEvent->error_message = null;
            $ingestionEvent->save();
        }

        ProcessIngestionEvent::dispatch($ingestionEvent->id);

        return back()->with('status', 'The event was queued again.');
    }
}
