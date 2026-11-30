<?php

namespace App\Services\Ai;

use App\Models\AssistantKnowledge;
use App\Models\Brand;
use App\Models\BrandAssistant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;

/**
 * Broker-specific assistant settings. Enabling an assistant does not call a model.
 */
class AssistantDirectory
{
    /**
     * @return list<array{key: string, name: string, description: string, instructions: string, roles: list<string>, sources: list<string>, implemented: bool}>
     */
    public function catalogue(): array
    {
        return [
            ['key' => 'eolas', 'name' => 'Eòlas Assistant', 'description' => 'General questions about the work in front of you.', 'instructions' => 'Answer from approved broker guidance and stored counts. Do not change a quotation, price, or policy.', 'roles' => ['ai.use'], 'sources' => ['approved_guidance', 'broker_counts'], 'implemented' => true],
            ['key' => 'sales', 'name' => 'Sales Coach', 'description' => 'Objection handling from the open quotation.', 'instructions' => 'Use only facts stored on the quotation. Do not invent a discount or a premium.', 'roles' => ['intelligence.view'], 'sources' => ['quotation', 'approved_guidance'], 'implemented' => true],
            ['key' => 'underwriting', 'name' => 'Underwriting Assistant', 'description' => 'Verified underwriter replies already stored in Eòlas.', 'instructions' => 'Do not invent a decline reason, a condition, or a price.', 'roles' => ['underwriters.view', 'intelligence.view'], 'sources' => ['underwriter_replies', 'approved_guidance'], 'implemented' => true],
            ['key' => 'renewals', 'name' => 'Renewals Assistant', 'description' => 'Renewal work stays on the renewal list.', 'instructions' => 'Do not generate a renewal narrative or a price.', 'roles' => ['renewals.view'], 'sources' => ['renewals', 'approved_guidance'], 'implemented' => false],
            ['key' => 'intelligence', 'name' => 'Business Intelligence', 'description' => 'Broker figures counted in Eòlas.', 'instructions' => 'Do not estimate a missing figure. An insurer quotation is not a sale.', 'roles' => ['intelligence.view'], 'sources' => ['broker_counts'], 'implemented' => true],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forBrand(Brand $brand): array
    {
        return Cache::remember(
            'assistants.v2.'.$brand->id,
            now()->addSeconds(60),
            fn (): array => $this->storedAssistants($brand),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedAssistants(Brand $brand): array
    {
        $stored = BrandAssistant::query()->where('brand_id', $brand->id)->get()->keyBy('key');
        $assistants = [];

        foreach ($this->catalogue() as $assistant) {
            $row = $stored->get($assistant['key']);
            $assistants[] = [
                'key' => $assistant['key'],
                'name' => $row->name ?? $assistant['name'],
                'description' => $row->description ?? $assistant['description'],
                'instructions' => $row->instructions ?? $assistant['instructions'],
                'roles' => $row->roles ?? $assistant['roles'],
                'sources' => $row->sources ?? $assistant['sources'],
                'enabled' => $row->enabled ?? true,
                'status' => $row->status ?? 'published',
                'version' => $row->version ?? 1,
                'history' => $row->history ?? [],
                'implemented' => $assistant['implemented'],
                'id' => $row->id ?? null,
            ];
        }

        return $assistants;
    }

    public function forget(Brand $brand): void
    {
        Cache::forget('assistants.v2.'.$brand->id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function availableTo(User $user): array
    {
        $shared = view()->shared('currentBrand');
        $brandId = Context::get('brand_id');
        $brand = $shared instanceof Brand ? $shared : (is_string($brandId) ? Brand::query()->find($brandId) : null);

        if (! $brand instanceof Brand) {
            return [];
        }

        return array_values(array_filter($this->forBrand($brand), function (array $assistant) use ($user): bool {
            if ($assistant['enabled'] !== true || $assistant['status'] === 'withdrawn') {
                return false;
            }

            foreach ($assistant['roles'] as $permission) {
                if ($user->hasPermission((string) $permission)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * @return list<AssistantKnowledge>
     */
    public function publishedGuidance(string $assistantKey, string $prompt): array
    {
        $today = now()->toDateString();

        return AssistantKnowledge::query()
            ->where('status', 'published')
            ->where(function ($query) use ($assistantKey): void {
                $query->whereNull('assistant_key')->orWhere('assistant_key', $assistantKey);
            })
            ->where(function ($query) use ($today): void {
                $query->whereNull('effective_from')->orWhere('effective_from', '<=', $today);
            })
            ->where(function ($query) use ($today): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', $today);
            })
            ->orderBy('title')
            ->get()
            ->filter(fn (AssistantKnowledge $article): bool => $this->relevant($article, $prompt))
            ->values()
            ->all();
    }

    private function relevant(AssistantKnowledge $article, string $prompt): bool
    {
        $haystack = strtolower($article->title.' '.$article->body);

        foreach (preg_split('/\W+/', strtolower($prompt)) ?: [] as $word) {
            if (strlen($word) >= 4 && str_contains($haystack, $word)) {
                return true;
            }
        }

        return false;
    }
}
