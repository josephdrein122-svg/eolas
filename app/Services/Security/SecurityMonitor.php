<?php

namespace App\Services\Security;

use App\Models\SecurityAlert;
use App\Models\SecurityBlock;
use App\Models\SecurityEvent;
use App\Models\SecurityRule;
use App\Models\User;
use Illuminate\Http\Request;

class SecurityMonitor
{
    public function __construct(private ClientAddress $addresses) {}

    public function record(
        Request $request,
        string $action,
        string $result,
        ?User $user,
        ?string $email,
        string $severity = 'INFO',
        ?string $reason = null,
    ): SecurityEvent {
        $event = SecurityEvent::query()->create([
            'action' => $action,
            'result' => $result,
            'severity' => $severity,
            'user_id' => $user?->id,
            'email' => $email,
            'ip_address' => $this->addresses->from($request),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
            'endpoint' => substr($request->path(), 0, 512),
            'reason' => $reason,
        ]);

        if ($action === 'LOGIN_FAILED') {
            $this->evaluateFailedLogin($event);
        }

        return $event;
    }

    public function blocked(string $ip): ?SecurityBlock
    {
        if ($ip === '') {
            return null;
        }

        return SecurityBlock::query()->current()->where('ip_address', $ip)->first();
    }

    /**
     * @return array{from: \Illuminate\Support\Carbon, label: string}
     */
    public function period(string $period): array
    {
        $start = match ($period) {
            '1h' => now()->subHour(),
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };

        return ['from' => $start, 'label' => $period === '1h' || $period === '7d' || $period === '30d' ? $period : '24h'];
    }

    private function evaluateFailedLogin(SecurityEvent $event): void
    {
        $this->repeatedAddress($event);
        $this->passwordAttack($event);
    }

    private function repeatedAddress(SecurityEvent $event): void
    {
        $rule = SecurityRule::query()->where('rule_key', 'failed_login_ip')->where('enabled', true)->first();

        if (! $rule instanceof SecurityRule || $event->ip_address === null || $event->ip_address === '') {
            return;
        }

        $since = now()->subSeconds($rule->window_seconds);
        $count = SecurityEvent::query()
            ->where('action', 'LOGIN_FAILED')
            ->where('ip_address', $event->ip_address)
            ->where('created_at', '>=', $since)
            ->count();

        if ($count < $rule->threshold_count) {
            return;
        }

        $this->openAlert($rule, $event, $count, $event->ip_address);

        if ($rule->automated_action !== 'TEMPORARY_BLOCK') {
            return;
        }

        $existing = SecurityBlock::query()->current()->where('ip_address', $event->ip_address)->exists();

        if ($existing) {
            return;
        }

        SecurityBlock::query()->create([
            'ip_address' => $event->ip_address,
            'user_id' => $event->user_id,
            'reason' => $rule->title,
            'blocked_until' => now()->addMinutes(30),
            'active' => true,
            'blocked_by' => 'automatic',
        ]);
    }

    private function passwordAttack(SecurityEvent $event): void
    {
        $rule = SecurityRule::query()->where('rule_key', 'account_password_attack')->where('enabled', true)->first();

        if (! $rule instanceof SecurityRule || $event->email === null || $event->email === '') {
            return;
        }

        $since = now()->subSeconds($rule->window_seconds);
        $attempts = SecurityEvent::query()
            ->where('action', 'LOGIN_FAILED')
            ->where('email', $event->email)
            ->where('created_at', '>=', $since);
        $count = (clone $attempts)->count();
        $addresses = (clone $attempts)->whereNotNull('ip_address')->distinct()->count('ip_address');
        $needed = $rule->threshold_secondary ?? 1;

        if ($count < $rule->threshold_count || $addresses < $needed) {
            return;
        }

        $this->openAlert($rule, $event, $count, null);
    }

    private function openAlert(SecurityRule $rule, SecurityEvent $event, int $count, ?string $ip): void
    {
        $existing = SecurityAlert::query()
            ->where('alert_type', $rule->rule_key)
            ->where('status', 'OPEN')
            ->when($ip !== null, fn ($query) => $query->where('ip_address', $ip))
            ->when($ip === null, fn ($query) => $query->where('email', $event->email))
            ->where('created_at', '>=', now()->subSeconds($rule->window_seconds))
            ->first();

        if ($existing instanceof SecurityAlert) {
            $existing->forceFill(['matching_event_count' => $count])->save();

            return;
        }

        SecurityAlert::query()->create([
            'alert_type' => $rule->rule_key,
            'severity' => $rule->severity,
            'title' => $rule->title,
            'description' => $rule->description,
            'status' => 'OPEN',
            'user_id' => $event->user_id,
            'email' => $event->email,
            'ip_address' => $ip ?? $event->ip_address,
            'matching_event_count' => $count,
        ]);
    }
}
