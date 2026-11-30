<?php

namespace App\Services\Ai;

use App\Models\AssistantKnowledge;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\InsurerInstruction;
use App\Models\Quotation;
use App\Models\UnderwriterResponse;
use App\Models\User;
use App\Services\Commercial\RuleContext;
use App\Services\Commercial\RuleResolver;
use App\Services\Documents\InsurerDocumentLibrary;

class SalesCoach
{
    public function __construct(
        private AiTransmissionPolicy $transmission,
        private RuleResolver $rules,
        private AiChatClient $client,
        private QuotationCoachingPacket $packets,
        private AssistantDirectory $assistants,
        private InsurerDocumentLibrary $insurerDocuments,
    ) {}

    /**
     * @return array{
     *     model_backed: bool,
     *     headline: string,
     *     suggested_response: ?string,
     *     sayable: ?string,
     *     facts: list<string>,
     *     alternatives: list<string>,
     *     authority: list<string>,
     *     guidance: list<string>,
     *     question: string,
     *     warnings: list<string>,
     *     sources: list<array{label: string, href: string}>,
     *     knowledge: list<array{title: string, body: string, source: string, version: int}>,
     *     transmission_preview: ?array<string, mixed>,
     *     transmission_category: ?string
     * }
     */
    public function prepare(string $objection, ?Quotation $quotation, ?InsurancePolicy $policy, ?Customer $customer, ?User $actor = null): array
    {
        $facts = [];
        $alternatives = [];
        $sources = [];
        $warnings = [
            'A model has not written this reply. Do not present it as an insurer quotation or as a price you can change.',
            'Do not offer a discount, a fee reduction, or a cover benefit that is not listed below.',
        ];

        if ($quotation instanceof Quotation) {
            $this->quotationFacts($quotation, $facts, $alternatives, $sources, $warnings);
        } elseif ($policy instanceof InsurancePolicy) {
            $this->policyFacts($policy, $facts, $sources, $warnings);
        } elseif ($customer instanceof Customer) {
            $facts[] = 'This customer page has no quotation open. Open a quotation before discussing a price.';
            $sources[] = ['label' => $customer->reference, 'href' => route('customers.show', $customer)];
        } else {
            $facts[] = 'No customer, quotation, or policy is attached. Open that record before using a figure.';
        }

        $authority = $this->authority($quotation, $policy);
        $guidance = $this->guidance($quotation);
        $knowledge = $this->approvedKnowledge($objection, $quotation, $actor);

        foreach ($knowledge as $article) {
            $guidance[] = $article['title'].': '.$article['body'];
            $sources[] = [
                'label' => $article['title'].' · '.$article['source'].' · version '.$article['version'],
                'href' => route('ai.hub'),
            ];
        }

        if ($guidance === []) {
            $guidance[] = 'No approved insurer wording is stored for this product. If the answer depends on a policy wording, say that it has not been supplied.';
        }

        $warnings[] = ObjectionCategory::caution(ObjectionCategory::classify($objection));

        $result = [
            'model_backed' => false,
            'headline' => 'Prepared from the stored record. A model has not rewritten it.',
            'suggested_response' => null,
            'sayable' => $this->sayable($quotation, $facts, ObjectionCategory::classify($objection)),
            'facts' => $facts,
            'alternatives' => $alternatives,
            'authority' => $authority,
            'guidance' => $guidance,
            'knowledge' => $knowledge,
            'question' => ObjectionCategory::question(ObjectionCategory::classify($objection)),
            'objection_label' => ObjectionCategory::label(ObjectionCategory::classify($objection)),
            'warnings' => $warnings,
            'sources' => $sources,
            'transmission_preview' => null,
            'transmission_category' => null,
        ];

        foreach ($facts as $fact) {
            if (str_starts_with($fact, 'Stored risk:')) {
                $result['sayable'] = trim((string) $result['sayable'].' '.$fact);
            }
        }

        $parking = $this->parkingConsideration($quotation, ObjectionCategory::classify($objection));

        if ($parking !== null) {
            $result['facts'][] = $parking;
            $result['sayable'] = trim((string) $result['sayable'].' '.$parking);
        }

        if ($quotation instanceof Quotation) {
            $result['warnings'][] = 'Do not suggest changing an accurate risk answer in order to obtain a cheaper price.';
        }

        if ($knowledge !== []) {
            $used = collect($knowledge)
                ->map(fn (array $article): string => $article['body'].' Source: '.$article['source'].'. Version '.$article['version'].'.')
                ->implode(' ');
            $result['sayable'] = trim((string) $result['sayable'].' '.$used);
        }

        return $this->draft($result, $objection, $quotation, $policy, $customer, $actor);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function draft(array $result, string $objection, ?Quotation $quotation, ?InsurancePolicy $policy, ?Customer $customer, ?User $actor): array
    {
        if (! $actor instanceof User) {
            return $result;
        }

        $fictional = $quotation instanceof Quotation
            && ($quotation->latestVersion?->proposal_data['sample_record'] ?? false) === true;

        if ($quotation instanceof Quotation && ! $this->isSynthetic($quotation, $policy, $customer)) {
            return $this->draftQuotation($result, $objection, $quotation, $policy, $actor, false);
        }

        if ($fictional && $quotation instanceof Quotation) {
            return $this->draftQuotation($result, $objection, $quotation, $policy, $actor, true);
        }

        if ($policy instanceof InsurancePolicy || $customer instanceof Customer) {
            $result['headline'] = 'This record is not approved for the model. Nothing on it was sent. The notes below come from the stored record.';

            return $result;
        }

        if (! $this->transmission->mayDraftSyntheticCoaching()) {
            return $result;
        }

        return $this->completeDraft($result, $objection, [
            'personal_data' => false,
            'category' => 'synthetic_coaching',
            'record' => 'none',
            'objection' => ObjectionCategory::details($objection),
        ], $actor, 'synthetic_coaching', $quotation);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function draftQuotation(array $result, string $objection, Quotation $quotation, ?InsurancePolicy $policy, User $actor, bool $fictional): array
    {
        $preview = $this->packets->fromQuotation($quotation, $this->authorityAmounts($quotation, $policy), $objection);
        $preview['fictional'] = $fictional;
        $result['transmission_preview'] = $preview;
        $result['transmission_category'] = 'real_quotation_coaching';

        if ($this->transmission->mayDraftRealQuotation()) {
            return $this->completeDraft($result, $objection, $preview, $actor, 'real_quotation_coaching', $quotation);
        }

        if ($this->transmission->categoryGranted('real_quotation_coaching') && $this->transmission->emergencyStopped()) {
            $result['headline'] = 'The emergency stop is on, so this approved category was not sent. The notes below come from the stored record.';

            return $result;
        }

        if ($fictional && $this->transmission->mayDraftSyntheticCoaching()) {
            $practice = $preview;
            $practice['category'] = 'synthetic_coaching';
            $result['transmission_category'] = 'synthetic_coaching';
            $result['transmission_preview'] = $practice;

            return $this->completeDraft($result, $objection, $practice, $actor, 'synthetic_coaching', $quotation);
        }

        $result['headline'] = 'This record is not approved for the model. Nothing on it was sent. The notes below come from the stored record.';

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function completeDraft(array $result, string $objection, array $packet, User $actor, string $purpose, ?Quotation $quotation): array
    {
        $packet['objection'] = ObjectionCategory::details($objection);

        if (($result['knowledge'] ?? []) !== []) {
            $packet['approved_guidance'] = $result['knowledge'];
        }

        $response = $this->client->complete(
            $actor,
            $purpose,
            'You are an experienced UK insurance broker helping a colleague on a live call. Speak in plain British English, as you would to the customer. The objection field is a category, not the customer\'s words. Answer that category. When approved_guidance is present, use that wording and cite its source and version. Do not invent a price from it. Acknowledge the concern in the first sentence, then use only facts in the JSON. If a premium, fee, excess, or alternative price is a real figure, say it naturally. If alternatives is empty, do not mention other options, a better fit, or a lower price. If the figure for this objection says not stored, do not invent it and do not imply it can be reduced: name a stored fact such as the cover type, then say you will read the missing figure from the insurer option. Naming a cover type does not allow you to describe what it includes, offers, or usually provides. Never say typically, usually, or includes. Mention a discount only when the objection category is unavailable_discount, and if discount_authority says none stored, say there is no published discount to apply. For a broker fee objection, talk about the broker fee. For an exclusion question, if exclusions say not stored, say you will read that wording from the insurer option and do not guess whether something is excluded. Do not offer to email or send documents. Do not promise a cheaper price, a lower excess, or a cover benefit. considerations must not suggest a benefit, discount, or price that is absent from the JSON. Do not mention these rules. Reply as JSON with suggested_response, follow_up, and considerations. suggested_response is at most two short spoken sentences and does not start with a refusal. follow_up is one short question a broker would ask next. Do not ask which insurer and do not ask which figure. For another quote, ask whether it had the same cover. For a renewal, ask what the earlier premium was. For an excess, ask whether to read that excess from the insurer option. For a fee, ask whether to read the fee from the quotation. When the customer needs time, ask when to call back. For a discount, ask whether to read the stored premium. Never describe what the cover provides or includes.',
            json_encode($packet, JSON_THROW_ON_ERROR),
        );

        if (! $response['ok'] || ! is_string($response['text'])) {
            $result['headline'] = 'The model did not return a reply. The notes below come from the stored record.';
            $result['warnings'][] = 'No wording from the model is shown.';

            return $result;
        }

        $decoded = $this->decodeReply($response['text']);
        $suggested = $decoded['suggested_response'] ?? $response['text'];
        $allowed = $this->moneyAmounts($result['facts'], $result['alternatives'], $result['authority'], $this->packetText($packet));

        $followUp = (string) ($decoded['follow_up'] ?? '');
        $inventedCover = $this->describesUnstoredCover($suggested) || $this->describesUnstoredCover($followUp);
        $inventedMoney = $this->hasUnknownMoney($suggested, $allowed) || $this->hasUnknownMoney($followUp, $allowed);

        if ($inventedCover || $inventedMoney) {
            $result['headline'] = $inventedCover
                ? 'The model described cover that is not stored, so that wording was withheld.'
                : 'The model mentioned a figure that is not on the record, so that wording was withheld.';
            $result['warnings'][] = 'The withheld wording is not shown.';

            return $result;
        }

        $result['model_backed'] = true;
        $result['feedback'] = [
            'product' => $quotation?->product?->name ?? 'Not recorded',
            'objection_category' => ObjectionCategory::classify($objection),
            'objection_label' => ObjectionCategory::label(ObjectionCategory::classify($objection)),
            'model' => (string) config('eolas_ai.model'),
        ];
        $result['headline'] = $quotation instanceof Quotation
            ? 'Drafted by the model from the figures below. This is not an insurer quotation.'
            : 'Drafted by the model. No quotation was attached, so no premium was supplied. This is not an insurer quotation.';
        $result['suggested_response'] = $this->citeKnowledge($suggested, $result['knowledge'] ?? []);
        $result['warnings'][0] = 'This draft is for the agent to consider. It is not an insurer quotation and it does not change the price.';

        if (is_string($decoded['follow_up'] ?? null) && trim($decoded['follow_up']) !== '') {
            $result['question'] = trim($decoded['follow_up']);
        }

        if (is_string($decoded['considerations'] ?? null) && trim($decoded['considerations']) !== '' && ! $this->describesUnstoredCover($decoded['considerations'])) {
            $result['warnings'][] = trim($decoded['considerations']);
        }

        return $result;
    }

    /**
     * The spoken draft keeps the approved wording even when the model leaves it out.
     *
     * @param  list<array{title: string, body: string, source: string, version: int}>|array<int, mixed>  $knowledge
     */
    private function citeKnowledge(string $suggested, array $knowledge): string
    {
        $extra = [];

        foreach ($knowledge as $article) {
            if (! is_array($article)) {
                continue;
            }

            $source = (string) ($article['source'] ?? '');
            $version = (string) ($article['version'] ?? '');

            if ($source !== '' && str_contains($suggested, $source) && str_contains($suggested, 'Version '.$version)) {
                continue;
            }

            $extra[] = trim((string) ($article['body'] ?? '')).' Source: '.$source.'. Version '.$version.'.';
        }

        if ($extra === []) {
            return $suggested;
        }

        return trim($suggested.' '.implode(' ', $extra));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return list<string>
     */
    private function packetText(array $packet): array
    {
        $lines = [];
        $walk = function (mixed $value) use (&$lines, &$walk): void {
            if (is_string($value)) {
                $lines[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }
            }
        };
        $walk($packet);

        return $lines;
    }

    private function isSynthetic(?Quotation $quotation, ?InsurancePolicy $policy, ?Customer $customer): bool
    {
        if ($policy instanceof InsurancePolicy || $customer instanceof Customer) {
            return false;
        }

        if (! $quotation instanceof Quotation) {
            return true;
        }

        return ($quotation->latestVersion?->proposal_data['sample_record'] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeReply(string $text): array
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text) ?? $text;
        $decoded = json_decode($text, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $recovered = [];

        foreach (['suggested_response', 'follow_up', 'considerations'] as $key) {
            if (preg_match('/"'.preg_quote($key, '/').'"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/', $text, $match) !== 1) {
                continue;
            }

            $value = json_decode('"'.$match[1].'"');

            if (is_string($value) && trim($value) !== '') {
                $recovered[$key] = trim($value);
            }
        }

        return $recovered;
    }

    /**
     * @param  list<string>  ...$groups
     * @return list<string>
     */
    private function moneyAmounts(array ...$groups): array
    {
        $amounts = [];
        $sources = [];

        foreach ($groups as $group) {
            array_push($sources, ...$group);
        }

        foreach ($sources as $source) {
            preg_match_all('/£\s*([0-9][0-9,]*(?:\.\d{2})?)/', $source, $matches);

            foreach ($matches[1] as $amount) {
                $amounts[] = number_format((float) str_replace(',', '', $amount), 2, '.', '');
            }
        }

        return $amounts;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function hasUnknownMoney(string $text, array $allowed): bool
    {
        preg_match_all('/£\s*([0-9][0-9,]*(?:\.\d{2})?)/', $text, $matches);

        foreach ($matches[1] as $amount) {
            $normal = number_format((float) str_replace(',', '', $amount), 2, '.', '');

            if (! in_array($normal, $allowed, true)) {
                return true;
            }
        }

        return false;
    }

    private function describesUnstoredCover(string $text): bool
    {
        return preg_match('/\b(typically|usually)\b|\brange of\b|\bwide range\b|\bprovides a\b|\bincludes a\b/i', $text) === 1;
    }

    /**
     * @param  list<string>  $facts
     * @param  list<string>  $alternatives
     * @param  list<array{label: string, href: string}>  $sources
     * @param  list<string>  $warnings
     */
    private function quotationFacts(Quotation $quotation, array &$facts, array &$alternatives, array &$sources, array &$warnings): void
    {
        $quotation->loadMissing(['product', 'latestVersion.options.insurer', 'underwriterSubmissions.responses', 'underwriterSubmissions.organisation']);
        $version = $quotation->latestVersion;
        $proposal = $version?->proposal_data ?? [];
        $sources[] = ['label' => $quotation->reference, 'href' => route('quotations.show', $quotation)];

        if (($proposal['sample_record'] ?? false) === true || ($proposal['demonstration'] ?? false) === true) {
            $warnings[] = $quotation->reference.' is a sample record. Do not describe its total as an insurer price.';
        }

        if ($version?->total !== null) {
            $facts[] = 'Stored total on '.$quotation->reference.': '.money((string) $version->total).'.';
        } else {
            $facts[] = 'No total is stored on '.$quotation->reference.'.';
        }

        if ($version?->broker_fee !== null) {
            $facts[] = 'Stored broker fee: '.money((string) $version->broker_fee).'.';
        }

        foreach ($version?->options ?? [] as $option) {
            $name = $option->insurer?->name ?? 'Insurer not named';
            $alternatives[] = $name.': stored total '.money($option->total !== null ? (string) $option->total : null).($option->excess !== null ? ', excess '.money((string) $option->excess) : '').'.';
        }

        foreach (is_array($proposal['insurer_results'] ?? null) ? $proposal['insurer_results'] : [] as $result) {
            if (! is_array($result)) {
                continue;
            }

            $name = is_string($result['insurer'] ?? null) ? $result['insurer'] : 'Insurer not named';
            $premium = is_numeric($result['premium'] ?? null) ? money((string) $result['premium']) : 'no premium stored';
            $status = is_string($result['status'] ?? null) ? $result['status'] : 'status not stored';
            $alternatives[] = $name.': '.$status.', '.$premium.'.';
        }

        foreach ($quotation->underwriterSubmissions as $submission) {
            foreach ($submission->responses as $response) {
                $alternatives[] = $this->responseLine($submission->organisation?->name, $response);
                if (filled($response->conditions) || filled($response->exclusions)) {
                    $warnings[] = 'Conditions or exclusions are stored for '.($submission->organisation?->name ?? 'the underwriter').'. Read them on the quotation. Do not describe an exclusion that is not written there.';
                }
            }
        }

        if ($alternatives === []) {
            $alternatives[] = 'No other stored insurer or underwriter price is attached to this quotation.';
        }

        $facts[] = 'Product: '.($quotation->product?->name ?? 'Not recorded').'. Status: '.$quotation->status->label().'.';
        $quotation->loadMissing('customer');
        $risk = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $storedRisk = [];

        if ($quotation->customer?->date_of_birth !== null) {
            $storedRisk[] = 'date of birth '.$quotation->customer->date_of_birth->format('j F Y').' (age '.$quotation->customer->date_of_birth->age.')';
        }

        foreach ([
            'owner' => 'registered owner',
            'daytime_parking' => 'daytime location',
            'overnight_parking' => 'overnight location',
        ] as $key => $label) {
            $value = $risk[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $storedRisk[] = $label.' '.$this->riskLabel($key, $value);
            }
        }

        if ($storedRisk !== []) {
            $facts[] = 'Stored risk: '.implode('; ', $storedRisk).'. These are the saved answers. A higher premium is not inferred from them.';
        }
    }

    private function parkingConsideration(?Quotation $quotation, string $category): ?string
    {
        if (! $quotation instanceof Quotation || ! in_array($category, ['premium_too_expensive', 'cheaper_competitor'], true)) {
            return null;
        }

        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $risk = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $places = [];

        if (($risk['daytime_parking'] ?? null) === 'car_park') {
            $places[] = 'during the day in a car park';
        }

        if (($risk['overnight_parking'] ?? null) === 'car_park') {
            $places[] = 'overnight in a car park';
        }

        if ($places === []) {
            return null;
        }

        return 'The vehicle is recorded as being kept '.implode(' and ', $places).'. Parking location can be relevant to underwriting. It may be worth checking whether the customer entered the same parking information on their other quotation. This is not evidence that the parking caused a higher premium.';
    }

    private function riskLabel(string $field, string $value): string
    {
        $labels = [
            'owner' => [
                'policyholder' => 'policyholder',
                'spouse' => 'spouse or partner',
                'employer' => 'employer',
                'leasing' => 'leasing company',
                'other' => 'another party',
            ],
            'daytime_parking' => [
                'driveway' => 'driveway',
                'garage' => 'garage',
                'street' => 'street',
                'car_park' => 'car park',
                'other' => 'other',
            ],
            'overnight_parking' => [
                'driveway' => 'driveway',
                'garage' => 'garage',
                'street' => 'street',
                'car_park' => 'car park',
                'other' => 'other',
            ],
        ];

        return $labels[$field][$value] ?? $value;
    }

    /**
     * @param  list<string>  $facts
     * @param  list<array{label: string, href: string}>  $sources
     * @param  list<string>  $warnings
     */
    private function policyFacts(InsurancePolicy $policy, array &$facts, array &$sources, array &$warnings): void
    {
        $policy->loadMissing(['product', 'insurer', 'versions', 'quotation']);
        $version = $policy->versions->first();
        $sources[] = ['label' => $policy->policy_number, 'href' => route('policies.show', $policy)];
        $facts[] = 'Policy '.$policy->policy_number.' with '.($policy->insurer?->name ?? 'the insurer not recorded').'. Renewal date '.uk_date($policy->renewal_date).'.';

        if ($version?->total !== null) {
            $facts[] = 'Latest stored policy total: '.money((string) $version->total).'.';
        } else {
            $facts[] = 'No premium is stored on the latest policy version.';
        }

        $warnings[] = 'A renewal increase is not explained unless an earlier premium is stored. None is inferred here.';

        if ($policy->quotation) {
            $sources[] = ['label' => $policy->quotation->reference, 'href' => route('quotations.show', $policy->quotation)];
        }
    }

    private function responseLine(?string $organisation, UnderwriterResponse $response): string
    {
        $premium = $response->premium !== null ? money((string) $response->premium) : 'no premium stored';
        $line = ($organisation ?? 'Underwriter').' reply '.$response->sequence.': '.$premium;

        if ($response->compulsory_excess !== null) {
            $line .= ', compulsory excess '.money((string) $response->compulsory_excess);
        }

        if ($response->voluntary_excess !== null) {
            $line .= ', voluntary excess '.money((string) $response->voluntary_excess);
        }

        return $line.'.';
    }

    /**
     * @return list<array{kind: string, amount: string}>
     */
    private function authorityAmounts(?Quotation $quotation, ?InsurancePolicy $policy): array
    {
        $resolved = $this->resolvedAuthority($quotation, $policy);
        $amounts = [];

        foreach ($resolved['fees'] ?? [] as $fee) {
            if (! is_array($fee) || ! is_string($fee['kind'] ?? null)) {
                continue;
            }

            $amounts[] = [
                'kind' => $fee['kind'],
                'amount' => money(is_string($fee['amount'] ?? null) ? $fee['amount'] : null),
            ];
        }

        if (is_array($resolved['discount'] ?? null) && is_string($resolved['discount']['kind'] ?? null)) {
            $amounts[] = [
                'kind' => $resolved['discount']['kind'],
                'amount' => money(is_string($resolved['discount']['amount'] ?? null) ? $resolved['discount']['amount'] : null),
            ];
        }

        return $amounts;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedAuthority(?Quotation $quotation, ?InsurancePolicy $policy): array
    {
        $brandId = $quotation?->brand_id ?? $policy?->brand_id;
        $productId = $quotation?->product_id ?? $policy?->product_id;

        if (! is_string($brandId) || $brandId === '') {
            return [];
        }

        try {
            $resolved = $this->rules->resolve(new RuleContext($brandId, $productId));
        } catch (\Throwable) {
            return ['unreadable' => true];
        }

        return is_array($resolved) ? $resolved : ['unreadable' => true];
    }

    /**
     * @return list<string>
     */
    private function authority(?Quotation $quotation, ?InsurancePolicy $policy): array
    {
        $resolved = $this->resolvedAuthority($quotation, $policy);

        if ($resolved === []) {
            return ['No product is open, so no fee or discount authority is shown. Do not offer a reduction.'];
        }

        if (($resolved['unreadable'] ?? false) === true) {
            return ['Fee and discount authority could not be read. Do not offer a reduction.'];
        }
        $lines = [];

        foreach ($resolved['fees'] ?? [] as $fee) {
            if (! is_array($fee)) {
                continue;
            }

            $lines[] = 'Published '.$fee['kind'].' "'.$fee['name'].'" version '.$fee['version'].': '.money(is_string($fee['amount'] ?? null) ? $fee['amount'] : null).'. It is not applied from this screen and it does not change an insurer premium.';
        }

        if (is_array($resolved['discount'] ?? null)) {
            $discount = $resolved['discount'];
            $lines[] = 'Published discount "'.$discount['name'].'" version '.$discount['version'].': '.money(is_string($discount['amount'] ?? null) ? $discount['amount'] : null).'. Offering it still needs the authority already recorded on that rule. This screen does not apply it.';
        }

        if ($lines === []) {
            $lines[] = 'No published discount or fee is stored for this product. Do not offer a reduction.';
        }

        return $lines;
    }

    /**
     * Approved Hub articles for the Sales Coach, limited to this broker and this assistant.
     *
     * @return list<array{title: string, body: string, source: string, version: int}>
     */
    private function approvedKnowledge(string $objection, ?Quotation $quotation, ?User $actor): array
    {
        if (! $actor instanceof User) {
            return [];
        }

        $assistant = collect($this->assistants->availableTo($actor))->firstWhere('key', 'sales');

        if (! is_array($assistant) || ! in_array('approved_guidance', $assistant['sources'] ?? [], true)) {
            return [];
        }

        return array_values(array_map(
            fn (AssistantKnowledge $article): array => [
                'title' => $article->title,
                'body' => $article->body,
                'source' => $article->source !== null && $article->source !== '' ? $article->source : 'Approved guidance',
                'version' => $article->version,
            ],
            array_values(array_filter(
                $this->assistants->publishedGuidance('sales', $objection),
                fn (AssistantKnowledge $article): bool => $this->productMatches($article, $quotation),
            )),
        ));
    }

    private function productMatches(AssistantKnowledge $article, ?Quotation $quotation): bool
    {
        $code = strtolower(trim((string) $article->product_code));

        if ($code === '' || ! $quotation instanceof Quotation) {
            return true;
        }

        $product = $quotation->product;
        $stored = strtolower((string) ($product?->code ?? ''));
        $name = strtolower((string) ($product?->name ?? ''));

        return $stored === $code
            || ($stored !== '' && (str_contains($stored, $code) || str_contains($code, $stored)))
            || ($name !== '' && str_contains($name, $code));
    }

    /**
     * @return list<string>
     */
    private function guidance(?Quotation $quotation): array
    {
        if (! $quotation instanceof Quotation) {
            return [];
        }

        $lines = InsurerInstruction::query()
            ->where('product_id', $quotation->product_id)
            ->visible()
            ->orderByDesc('pinned')
            ->limit(3)
            ->get()
            ->map(fn (InsurerInstruction $instruction): string => $instruction->title.': '.$instruction->body)
            ->all();

        return [...$lines, ...$this->insurerDocuments->guidanceFor($quotation)];
    }

    /**
     * Spoken wording prepared from stored figures. Warnings stay outside this text.
     *
     * @param  list<string>  $facts
     */
    private function sayable(?Quotation $quotation, array $facts, string $category): ?string
    {
        $stored = $this->storedFigures($quotation, $facts);
        $total = $stored['total'];
        $fee = $stored['broker_fee'];
        $compulsory = $stored['compulsory_excess'];
        $voluntary = $stored['voluntary_excess'];
        $hasAlternative = $stored['alternatives'] > 1;

        $totalClause = $total !== null ? ' The total we have is '.$total.'.' : '';
        $alternativeClause = $hasAlternative
            ? ' There is another stored price we can set beside it.'
            : '';

        return match ($category) {
            'premium_too_expensive' => 'I can hear that the price feels high.'.$totalClause.$alternativeClause.' We can look at what is already on the quotation, and I will not put forward a figure that is not stored.',
            'cheaper_competitor' => 'It is worth comparing that properly.'.$totalClause.$alternativeClause.' If you have the other insurer and the cover, we can set it against what is already here.',
            'renewal_increase' => 'An increase is frustrating, and it deserves a proper explanation.'.$totalClause.' We can compare it with an earlier premium only when that earlier figure is stored.',
            'high_compulsory_excess' => $compulsory !== null
                ? 'I understand that excess feels steep. The compulsory excess stored here is '.$compulsory.'.'.$totalClause.' If another stored option changes that excess, we can look at it.'
                : 'I understand the compulsory excess feels high.'.$totalClause.' That excess is not on this screen yet, so the next step is to read it from the insurer option before we decide.',
            'high_voluntary_excess' => $voluntary !== null
                ? 'I can see why that voluntary excess stands out. The amount stored here is '.$voluntary.'.'.$totalClause.' We can talk that through against the total.'
                : 'I can see the voluntary excess is a concern.'.$totalClause.' It is not stored on this screen yet, so I will read it from the insurer option rather than guess.',
            'high_excess' => 'The excess is often the part that worries people.'.$totalClause.' We should separate the compulsory excess from the voluntary excess and use only the amounts that are stored.',
            'broker_fee' => $fee !== null
                ? 'I can separate that out for you. The broker fee stored here is '.$fee.'.'.$totalClause.' It stays as published unless a rule already on the product allows a change.'
                : 'Happy to separate the fee from the premium.'.$totalClause.' The broker fee is not stored on this screen yet, so I will read it from the quotation before we talk about it.',
            'cover_differences' => 'Let us compare like with like. I can talk through the cover stored on this quotation, and I will not add a benefit that is not listed.'.$totalClause,
            'needs_time' => 'That is completely reasonable.'.$totalClause.' I will leave the quotation as it stands and pick it up when you are ready.',
            'questions_exclusion' => 'That is a fair question. I will only talk about an exclusion that is written on this quotation, and if the wording is not here I will get it from the insurer option.'.$totalClause,
            'unavailable_discount' => $hasAlternative
                ? 'I would rather be straight about a reduction.'.$totalClause.' There is no discount to offer unless one is already published, and another stored option can still be compared.'
                : 'I would rather be straight about a reduction.'.$totalClause.' There is no published discount on this quotation, so the next step is to read the premium from the insurer option.',
            default => $total !== null
                ? 'Let me stay with what we have. The figure stored here is '.$total.', and we can decide the next step from that.'
                : 'Let me stay with what is stored on this quotation, and we can take the next step from there.',
        };
    }

    /**
     * @param  list<string>  $facts
     * @return array{total: ?string, broker_fee: ?string, compulsory_excess: ?string, voluntary_excess: ?string, alternatives: int}
     */
    private function storedFigures(?Quotation $quotation, array $facts): array
    {
        $total = null;
        $fee = null;
        $compulsory = null;
        $voluntary = null;
        $alternatives = 0;

        if ($quotation instanceof Quotation) {
            $quotation->loadMissing(['latestVersion.options', 'underwriterSubmissions.responses']);
            $version = $quotation->latestVersion;
            $total = $version?->total !== null ? money((string) $version->total) : null;
            $fee = $version?->broker_fee !== null ? money((string) $version->broker_fee) : null;
            $proposal = is_array($version?->proposal_data) ? $version->proposal_data : [];
            $values = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];

            if (is_numeric($values['voluntary_excess'] ?? null)) {
                $voluntary = money((string) $values['voluntary_excess']);
            }

            foreach ($quotation->underwriterSubmissions as $submission) {
                foreach ($submission->responses as $response) {
                    $alternatives++;

                    if ($compulsory === null && $response->compulsory_excess !== null) {
                        $compulsory = money((string) $response->compulsory_excess);
                    }

                    if ($voluntary === null && $response->voluntary_excess !== null) {
                        $voluntary = money((string) $response->voluntary_excess);
                    }
                }
            }

            $alternatives += $version?->options?->count() ?? 0;
        }

        if ($total === null) {
            foreach ($facts as $fact) {
                if (preg_match('/£\s*[0-9][0-9,]*(?:\.\d{2})?/', $fact, $match) === 1) {
                    $total = $match[0];
                    break;
                }
            }
        }

        return [
            'total' => $total,
            'broker_fee' => $fee,
            'compulsory_excess' => $compulsory,
            'voluntary_excess' => $voluntary,
            'alternatives' => $alternatives,
        ];
    }
}
