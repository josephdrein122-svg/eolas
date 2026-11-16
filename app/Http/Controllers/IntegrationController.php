<?php

namespace App\Http\Controllers;

use App\Enums\IntegrationProvider;
use App\Integrations\IntegrationManager;
use App\Integrations\IntegrationReadiness;
use App\Models\IntegrationConnection;
use Illuminate\View\View;

class IntegrationController extends Controller
{
    public function index(IntegrationReadiness $readiness): View
    {
        abort_unless(auth()->user()->hasPermission('integrations.view'), 403);

        return view('integrations.index', [
            'connections' => IntegrationConnection::query()->orderBy('provider')->get(),
            'providers' => IntegrationProvider::cases(),
            'readiness' => auth()->user()->hasPermission('integrations.manage') ? $readiness->report() : null,
        ]);
    }

    public function show(string $provider, IntegrationManager $integrations): View
    {
        abort_unless(auth()->user()->hasPermission('integrations.view'), 403);
        abort_unless(IntegrationProvider::tryFrom($provider), 404);

        return view('integrations.show', [
            'result' => $integrations->demonstrate($provider),
        ]);
    }
}
