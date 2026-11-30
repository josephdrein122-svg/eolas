<?php

namespace App\Http\Controllers;

use App\Models\SecurityAlert;
use App\Models\SecurityBlock;
use App\Models\SecurityEvent;
use App\Models\SecurityRule;
use App\Models\User;
use App\Services\Security\SecurityMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SecurityDashboardController extends Controller
{
    public function index(Request $request, SecurityMonitor $monitor): View
    {
        $this->authorize('create', User::class);
        $period = $monitor->period($request->string('period')->toString());
        $events = SecurityEvent::query()->where('created_at', '>=', $period['from']);
        $open = SecurityAlert::query()->whereIn('status', ['OPEN', 'INVESTIGATING']);

        return view('security.index', [
            'period' => $period['label'],
            'status' => $this->status(),
            'metrics' => [
                ['label' => 'Security events', 'value' => (clone $events)->count()],
                ['label' => 'Successful logins', 'value' => (clone $events)->where('action', 'LOGIN_SUCCESS')->count()],
                ['label' => 'Failed logins', 'value' => (clone $events)->where('action', 'LOGIN_FAILED')->count()],
                ['label' => 'Permission denials', 'value' => (clone $events)->where('result', 'DENIED')->where('action', '!=', 'LOGIN_FAILED')->count()],
                ['label' => 'Blocked access', 'value' => (clone $events)->where('result', 'BLOCKED')->count()],
                ['label' => 'Suspicious IPs', 'value' => (clone $events)->whereIn('action', ['LOGIN_FAILED', 'LOGIN_BLOCKED', 'LOCATION_BLOCKED'])->whereNotNull('ip_address')->distinct()->count('ip_address')],
                ['label' => 'Open alerts', 'value' => (clone $open)->count()],
                ['label' => 'High alerts', 'value' => (clone $open)->where('severity', 'HIGH')->count()],
                ['label' => 'Critical alerts', 'value' => (clone $open)->where('severity', 'CRITICAL')->count()],
            ],
            'alerts' => SecurityAlert::query()->latest()->limit(8)->get(),
            'recent' => SecurityEvent::query()->latest()->limit(8)->get(),
        ]);
    }

    public function alerts(): View
    {
        $this->authorize('create', User::class);

        return view('security.alerts', [
            'alerts' => SecurityAlert::query()->latest()->paginate(25)->withQueryString(),
        ]);
    }

    public function updateAlert(Request $request, SecurityAlert $alert): RedirectResponse
    {
        $this->authorize('create', User::class);
        $status = $request->validate([
            'status' => ['required', Rule::in(['OPEN', 'INVESTIGATING', 'RESOLVED', 'FALSE_POSITIVE'])],
        ])['status'];
        $alert->fill([
            'status' => $status,
            'resolved_at' => in_array($status, ['RESOLVED', 'FALSE_POSITIVE'], true) ? now() : null,
        ])->save();

        return back()->with('status', 'Alert marked '.$status.'.');
    }

    public function events(): View
    {
        $this->authorize('create', User::class);

        return view('security.events', [
            'events' => SecurityEvent::query()->latest()->paginate(25)->withQueryString(),
        ]);
    }

    public function blocks(): View
    {
        $this->authorize('create', User::class);

        return view('security.blocks', [
            'blocks' => SecurityBlock::query()->latest()->paginate(25)->withQueryString(),
        ]);
    }

    public function release(SecurityBlock $block): RedirectResponse
    {
        $this->authorize('create', User::class);
        $block->fill(['active' => false])->save();

        return back()->with('status', 'The block on '.$block->ip_address.' was released.');
    }

    public function rules(): View
    {
        $this->authorize('create', User::class);

        return view('security.rules', [
            'rules' => SecurityRule::query()->orderBy('title')->get(),
        ]);
    }

    public function updateRule(Request $request, SecurityRule $rule): RedirectResponse
    {
        $this->authorize('create', User::class);
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'threshold_count' => ['required', 'integer', 'min:1', 'max:10000'],
            'window_seconds' => ['required', 'integer', 'min:60', 'max:86400'],
        ]);
        $rule->fill([
            'enabled' => $request->boolean('enabled'),
            'threshold_count' => $validated['threshold_count'],
            'window_seconds' => $validated['window_seconds'],
        ])->save();

        return back()->with('status', $rule->title.' updated.');
    }

    private function status(): string
    {
        $open = SecurityAlert::query()->whereIn('status', ['OPEN', 'INVESTIGATING']);

        if ((clone $open)->where('severity', 'CRITICAL')->exists()) {
            return 'Critical';
        }

        if ((clone $open)->where('severity', 'HIGH')->exists()) {
            return 'High Risk';
        }

        if ((clone $open)->where('severity', 'MEDIUM')->exists()) {
            return 'Elevated';
        }

        return 'Normal';
    }
}
