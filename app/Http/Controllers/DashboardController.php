<?php

namespace App\Http\Controllers;

use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Claim;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\PolicyTransaction;
use App\Models\Quotation;
use App\Models\Renewal;
use App\Models\Task;
use App\Models\UnderwriterSubmission;
use App\Services\Intelligence\InsurerResponseMetrics;
use App\Services\Quotes\PrivateCarInterventionQueue;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, PrivateCarInterventionQueue $queue): View
    {
        $user = auth()->user();
        $shared = view()->shared('currentBrand');
        $brandId = Context::get('brand_id');
        $brand = $shared instanceof Brand ? $shared : (is_string($brandId) ? Brand::query()->find($brandId) : null);
        $cacheKey = 'dashboard.'.(is_string($brandId) && $brandId !== '' ? $brandId : 'all');
        $showManager = $user->hasPermission('reports.commercial') || $user->hasPermission('manager.command_center.view');

        return view('dashboard.index', [
            'myTasks' => $this->page(Task::query()
                ->with('customer', 'quotation')
                ->where('assigned_user_id', $user->id)
                ->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                ->orderBy('due_at'), 'tasks_page'),
            'outstandingSubmissions' => $this->page(UnderwriterSubmission::query()
                ->with(['quotation.customer', 'organisation', 'assignee'])
                ->whereIn('status', [UnderwriterSubmissionStatus::AwaitingResponse, UnderwriterSubmissionStatus::InformationRequested])
                ->where(function ($query) use ($user): void {
                    $query->where('assigned_user_id', $user->id)->orWhere('created_by', $user->id);
                })
                ->orderBy('follow_up_on'), 'followups_page'),
            'overdueTasks' => $this->page(Task::query()
                ->with('assignee')
                ->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                ->whereNotNull('due_at')
                ->where('due_at', '<', now())
                ->orderBy('due_at'), 'overdue_page'),
            'recentCustomers' => $this->page(Customer::query()->latest(), 'customers_page'),
            'recentQuotations' => $request->has('quotes_page') ? $this->recentQuotations() : null,
            'recentPolicies' => $request->has('policies_page') ? $this->recentPolicies() : null,
            'recentTransactions' => $request->has('transactions_page') ? $this->recentTransactions() : null,
            'recentActivities' => $request->has('activity_page') ? $this->recentActivities() : null,
            'upcomingRenewals' => $request->has('renewals_page') ? $this->upcomingRenewals() : null,
            'metrics' => Cache::remember($cacheKey.'.metrics', 60, fn (): array => [
                $this->metric('Quotes', 'quote', Quotation::class),
                $this->metric('Policies', 'layers', InsurancePolicy::class, 'inception_date'),
                $this->metric('Claims', 'claim', Claim::class, 'opened_on'),
                $this->metric('Customers', 'users', Customer::class),
            ]),
            'intervention' => $brand instanceof Brand && $queue->online($brand) ? $queue->counts($brand) : null,
            'today' => $this->page(Task::query()
                ->with('customer')
                ->where('assigned_user_id', $user->id)
                ->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                ->whereDate('due_at', now()->toDateString())
                ->orderBy('due_at'), 'today_page'),
            'attention' => $this->page(Quotation::query()->with('customer', 'product')->whereIn('status', [QuoteStatus::Draft, QuoteStatus::Referred])->orderBy('created_at'), 'attention_page'),
            'showManager' => $showManager,
            'manager' => null,
        ]);
    }

    public function shelf(Request $request, string $shelf, InsurerResponseMetrics $responses): View
    {
        $user = $request->user();
        $showManager = $user?->hasPermission('reports.commercial') === true || $user?->hasPermission('manager.command_center.view') === true;

        if ($shelf === 'manager') {
            abort_unless($showManager, 403);
            $brandId = Context::get('brand_id');
            $cacheKey = 'dashboard.'.(is_string($brandId) && $brandId !== '' ? $brandId : 'all');

            return view('dashboard.shelves.manager', [
                'manager' => Cache::remember($cacheKey.'.manager', 60, fn (): array => $this->manager($responses)),
            ]);
        }

        $view = match ($shelf) {
            'policies' => ['dashboard.shelves.policies', 'recentPolicies', $this->recentPolicies()],
            'quotations' => ['dashboard.shelves.quotations', 'recentQuotations', $this->recentQuotations()],
            'activity' => ['dashboard.shelves.activity', 'recentActivities', $this->recentActivities()],
            'transactions' => ['dashboard.shelves.transactions', 'recentTransactions', $this->recentTransactions()],
            'renewals' => ['dashboard.shelves.renewals', 'upcomingRenewals', $this->upcomingRenewals()],
            default => null,
        };

        abort_if($view === null, 404);

        return view($view[0], [$view[1] => $view[2]]);
    }

    /**
     * @return array{volumes: array<string, int>, conversion: float|null, premium: mixed, insurers: array<string, int>, agents: list<array{name: string, total: int}>, responses: array<string, mixed>}
     */
    private function manager(InsurerResponseMetrics $responses): array
    {
        $volumes = [];

        foreach (Quotation::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
            $volumes[(string) $row->status] = (int) $row->total;
        }
        $converted = (int) ($volumes['converted'] ?? 0);
        $completed = (int) collect($volumes)->only(['quoted', 'accepted', 'declined', 'referred', 'expired', 'converted'])->sum();
        $agents = Quotation::query()
            ->leftJoin('users', 'users.id', '=', 'quotations.created_by')
            ->selectRaw('users.name as agent_name, count(*) as total')
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn (Quotation $quotation): array => [
                'name' => filled($quotation->getAttribute('agent_name')) ? (string) $quotation->getAttribute('agent_name') : 'Not recorded',
                'total' => (int) $quotation->getAttribute('total'),
            ])
            ->all();

        return [
            'volumes' => $volumes,
            'conversion' => $completed >= 5 ? round(($converted / $completed) * 100, 1) : null,
            'premium' => (string) PolicyTransaction::query()->whereHas('policy', fn ($query) => $query->where('simulated', false))->sum('gross_premium'),
            'insurers' => InsurancePolicy::query()
                ->where('policies.simulated', false)
                ->leftJoin('insurers', 'insurers.id', '=', 'policies.insurer_id')
                ->selectRaw('coalesce(insurers.name, ?) as insurer_name, count(*) as total', ['Not recorded'])
                ->groupBy('insurers.name')
                ->orderByDesc('total')
                ->pluck('total', 'insurer_name')
                ->map(fn (mixed $total): int => (int) $total)
                ->all(),
            'agents' => array_slice($agents, 0, 5),
            'responses' => $responses->summarise(),
        ];
    }

    private function recentQuotations(): LengthAwarePaginator
    {
        return $this->page(Quotation::query()->with('customer', 'product')->latest(), 'quotes_page');
    }

    private function recentPolicies(): LengthAwarePaginator
    {
        return $this->page(InsurancePolicy::query()->with('customer', 'product')->latest(), 'policies_page');
    }

    private function recentTransactions(): LengthAwarePaginator
    {
        return $this->page(PolicyTransaction::query()
            ->with('policy.customer')
            ->whereHas('policy')
            ->latest(), 'transactions_page');
    }

    private function recentActivities(): LengthAwarePaginator
    {
        return $this->page(Activity::query()->with('customer')->latest('occurred_at'), 'activity_page');
    }

    private function upcomingRenewals(): LengthAwarePaginator
    {
        return $this->page(Renewal::query()
            ->with('policy.customer')
            ->whereDate('renewal_date', '>=', now()->toDateString())
            ->orderBy('renewal_date'), 'renewals_page');
    }

    private function page(Builder $query, string $name): LengthAwarePaginator
    {
        return $query->paginate(5, ['*'], $name)->withQueryString()->setPath(route('dashboard'));
    }

    /**
     * @param  class-string<Model>  $model
     * @return array{label: string, icon: string, count: int, recent: int, change: int|null, spark: string}
     */
    private function metric(string $label, string $icon, string $model, string $column = 'created_at'): array
    {
        if (! in_array($column, ['created_at', 'inception_date', 'opened_on'], true)) {
            $column = 'created_at';
        }

        $currentStart = now()->subDays(30);
        $previousStart = now()->subDays(60);
        $selects = [
            'count(*) as total',
            'sum(case when '.$column.' >= ? then 1 else 0 end) as current_period',
            'sum(case when '.$column.' >= ? and '.$column.' < ? then 1 else 0 end) as previous_period',
        ];
        $bindings = [$currentStart, $previousStart, $currentStart];
        $spark = [];

        for ($monthsAgo = 5; $monthsAgo >= 0; $monthsAgo--) {
            $start = now()->startOfMonth()->subMonths($monthsAgo);
            $selects[] = 'sum(case when '.$column.' >= ? and '.$column.' <= ? then 1 else 0 end) as spark_'.$monthsAgo;
            $bindings[] = $start;
            $bindings[] = $start->copy()->endOfMonth();
        }

        $row = $model::query()->selectRaw(implode(', ', $selects), $bindings)->first();

        for ($monthsAgo = 5; $monthsAgo >= 0; $monthsAgo--) {
            $spark[] = (int) ($row->{'spark_'.$monthsAgo} ?? 0);
        }

        $current = (int) ($row->current_period ?? 0);
        $previous = (int) ($row->previous_period ?? 0);

        return [
            'label' => $label,
            'icon' => $icon,
            'count' => (int) ($row->total ?? 0),
            'recent' => $current,
            'change' => $previous > 0 ? (int) round((($current - $previous) / $previous) * 100) : null,
            'spark' => $this->sparkline($spark),
        ];
    }

    /**
     * @param  list<int>  $values
     */
    private function sparkline(array $values): string
    {
        if ($values === []) {
            return '';
        }

        $max = max($values) > 0 ? max($values) : 1;
        $count = count($values);
        $points = [];

        foreach (array_values($values) as $index => $value) {
            $x = $count === 1 ? 96 : ($index / ($count - 1)) * 96;
            $y = 32 - (($value / $max) * 24);
            $points[] = round($x, 1).','.round($y, 1);
        }

        return implode(' ', $points);
    }
}
