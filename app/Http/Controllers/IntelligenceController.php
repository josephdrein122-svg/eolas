<?php

namespace App\Http\Controllers;

use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Services\Ai\AiTransmissionPolicy;
use App\Services\Intelligence\DailyPlan;
use App\Services\Intelligence\InsurerResponseMetrics;
use App\Services\Intelligence\VerifiedUnderwriterStatistics;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IntelligenceController extends Controller
{
    public function index(
        Request $request,
        DailyPlan $plan,
        VerifiedUnderwriterStatistics $statistics,
        InsurerResponseMetrics $responses,
        AiTransmissionPolicy $transmission,
    ): View {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);

        $section = $request->string('section')->toString();
        $sections = [
            'overview' => 'Overview',
            'plan' => 'My Daily Plan',
            'development' => 'Business Development',
            'conversion' => 'Sales & Conversion',
            'underwriters' => 'Underwriter Intelligence',
            'insurers' => 'Insurer Performance',
            'coach' => 'AI Sales Coach',
            'ask' => 'Ask Eòlas',
        ];

        if (! array_key_exists($section, $sections)) {
            $section = 'overview';
        }

        $filters = $request->only(['product', 'insurer', 'underwriter', 'sporting_profession', 'vehicle_type', 'cover_type', 'location', 'from', 'to']);
        $book = $this->book();

        return view('intelligence.index', [
            'section' => $section,
            'sections' => $sections,
            'plan' => $plan->forUser($request->user()),
            'underwriters' => $statistics->summarise($filters),
            'filters' => $filters,
            'book' => $book,
            'insurers' => $this->insurers(),
            'providerResponses' => $responses->summarise(),
            'transmission' => $transmission->status(),
            'modelConfigured' => $transmission->configured(),
            'liveCoachingApproved' => $transmission->mayDraftRealQuotation(),
            'canAsk' => $request->user()->hasPermission('ai.use'),
            'canReadEvidence' => $request->user()->hasPermission('email_intelligence.view'),
            'canReviewEmail' => $request->user()->hasPermission('email_intelligence.review'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function book(): array
    {
        $quotations = Quotation::query()
            ->whereDoesntHave('versions', fn ($query) => $query->where('proposal_data->sample_record', true))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $converted = (int) ($quotations['converted'] ?? 0);
        $completed = (int) $quotations->only(['quoted', 'accepted', 'declined', 'referred', 'expired', 'converted'])->sum();

        return [
            'quotations' => (int) $quotations->sum(),
            'demonstration_quotations' => Quotation::query()
                ->whereHas('versions', fn ($query) => $query->where('proposal_data->sample_record', true))
                ->count(),
            'policies' => InsurancePolicy::query()->count(),
            'by_status' => $quotations,
            'quote_to_sale_numerator' => $converted,
            'quote_to_sale_denominator' => $completed,
            'quote_to_sale' => $completed >= 5 ? round(($converted / $completed) * 100, 1) : null,
        ];
    }

    /**
     * @return list<array{name: string, policies: int}>
     */
    private function insurers(): array
    {
        return InsurancePolicy::query()
            ->with('insurer')
            ->get()
            ->groupBy(fn (InsurancePolicy $policy): string => $policy->insurer?->name ?? 'Not recorded')
            ->map(fn ($policies, string $name): array => ['name' => $name, 'policies' => $policies->count()])
            ->sortByDesc('policies')
            ->values()
            ->all();
    }
}
