<?php

namespace App\Services\Motor;

use App\Models\Brand;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\PrivateCarMarketAction;
use App\Models\PrivateCarSaleSelection;
use App\Models\Quotation;
use App\Models\UnderwriterSubmission;
use App\Services\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records All Sport market steps. It does not call Open GI, an aggregator, or a mailbox.
 */
class PrivateCarMarketJourney
{
    public function __construct(
        private PrivateCarOpinion $opinion,
        private ActivityRecorder $activity,
    ) {}

    public function enabled(Quotation $quotation): bool
    {
        $quotation->loadMissing(['brand', 'product']);

        if ($quotation->product?->code !== 'private_car' || ! $quotation->brand instanceof Brand) {
            return false;
        }

        $setting = $quotation->brand->settings()->where('key', 'private_car_market_journey')->first();

        return is_array($setting?->value) && ($setting->value['enabled'] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Quotation $quotation): array
    {
        $versionId = $quotation->latestVersion?->id;
        $actions = PrivateCarMarketAction::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->when($versionId, fn ($query) => $query->where('quote_version_id', $versionId))
            ->latest('occurred_at')
            ->get();
        $transfer = $actions->firstWhere('kind', 'broker_transfer');
        $confirmed = in_array($transfer?->status, ['confirmed', 'delivered'], true);
        $exception = $actions->first(fn (PrivateCarMarketAction $action): bool => $action->kind === 'opinion_exception' && $action->status === 'granted');
        $opinionOpen = $confirmed || $exception instanceof PrivateCarMarketAction;
        $sale = PrivateCarSaleSelection::query()->where('quotation_id', $quotation->id)->latest('selected_at')->first();
        $submissions = UnderwriterSubmission::query()
            ->where('quotation_id', $quotation->id)
            ->when($versionId, fn ($query) => $query->where('quote_version_id', $versionId))
            ->with('responses')
            ->get();

        return [
            'enabled' => true,
            'aggregator' => null,
            'rating' => null,
            'transfer' => $transfer,
            'transfer_confirmed' => $confirmed,
            'exception' => $exception,
            'opinion' => $opinionOpen ? $actions->firstWhere('kind', 'opinion') : null,
            'opinion_blocked' => ! $opinionOpen,
            'sale' => $sale,
            'policy_issued' => InsurancePolicy::query()->where('quotation_id', $quotation->id)->exists(),
            'contract' => $this->contract(),
            'steps' => $this->steps($quotation, $transfer, $confirmed, $exception, $actions->firstWhere('kind', 'opinion'), $opinionOpen, $submissions, $sale),
        ];
    }

    public function recordTransferUnavailable(Quotation $quotation): PrivateCarMarketAction
    {
        $this->guard($quotation);
        $brooms = IntegrationAuditEvent::query()->where('operation', 'create-brooms')->count();
        $action = $this->remember($quotation, 'broker_transfer', 'not_authorised', null, $this->contract(), 'The Open GI transfer was not sent. The transfer contract is not verified.');

        if (IntegrationAuditEvent::query()->where('operation', 'create-brooms')->count() !== $brooms) {
            throw ValidationException::withMessages([
                'market' => 'A create-brooms event was recorded. The transfer was not stored.',
            ]);
        }

        return $action;
    }

    public function recordProviderUnavailable(Quotation $quotation): PrivateCarMarketAction
    {
        $this->guard($quotation);

        return $this->remember($quotation, 'broker_transfer', 'provider_unavailable', null, [
            'confirmed' => false,
            'manual_follow_up' => true,
            'message' => 'The provider is unavailable. This is not a successful transfer. Specialist drafts can still be prepared.',
        ], 'Provider unavailable was recorded. The transfer is not confirmed.');
    }

    /**
     * @return array<string, mixed>
     */
    public function recordOpinion(Quotation $quotation): array
    {
        $this->guard($quotation);
        $panel = $this->present($quotation);

        if ($panel['opinion_blocked'] === true) {
            throw ValidationException::withMessages([
                'opinion' => 'Get Eòlas Opinion stays unavailable until Send to Broker has a verified successful acknowledgement, or a manager records an audited outage exception.',
            ]);
        }

        $assessment = $this->opinion->assess($quotation);
        $this->remember($quotation, 'opinion', 'recorded', null, $assessment, 'Eòlas Opinion was calculated from stored records. No insurer was contacted.');

        return $assessment;
    }

    /**
     * @param  array<string, mixed>  $selection
     */
    public function recordSale(Quotation $quotation, array $selection): PrivateCarSaleSelection
    {
        $this->guard($quotation);

        if (($selection['source'] ?? null) === 'open_gi') {
            $diagnostic = $quotation->latestVersion?->options()
                ->where('result_source', 'uat')
                ->get()
                ->contains(fn ($option): bool => ($option->response_data['diagnostic'] ?? false) === true);

            if ($diagnostic) {
                throw ValidationException::withMessages([
                    'source' => 'A diagnostic UAT result cannot be selected for sale.',
                ]);
            }
        }

        return DB::transaction(function () use ($quotation, $selection): PrivateCarSaleSelection {
            $sale = PrivateCarSaleSelection::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'quote_version_id' => $quotation->latestVersion?->id,
                'underwriter_response_id' => $selection['underwriter_response_id'] ?? null,
                'insurer_name' => $selection['insurer_name'],
                'scheme' => $selection['scheme'] ?? null,
                'source' => $selection['source'],
                'insurer_premium' => $selection['insurer_premium'] ?? null,
                'ipt' => $selection['ipt'] ?? null,
                'broker_fee' => $selection['broker_fee'] ?? null,
                'total_customer_premium' => $selection['total_customer_premium'] ?? null,
                'excess' => $selection['excess'] ?? null,
                'cover' => $selection['cover'] ?? null,
                'inception_date' => $selection['inception_date'] ?? null,
                'stage' => $selection['stage'] ?? 'selected',
                'payment_status' => 'not_started',
                'issuance_status' => 'not_issued',
                'insurer_policy_reference' => null,
                'selected_by' => auth()->id(),
                'selected_at' => now(),
            ]);

            $this->activity->record($quotation, 'sale.selected', 'The selected insurer was recorded. No policy was issued and no payment was taken.', $quotation->customer_id, [
                'policy_issued' => false,
                'payment_taken' => false,
                'insurer_name' => $sale->insurer_name,
            ]);

            return $sale;
        });
    }

    public function recordException(Quotation $quotation, string $reason): PrivateCarMarketAction
    {
        $this->guard($quotation);
        abort_unless(auth()->user()?->hasPermission('settings.manage') === true, 403);

        return $this->remember($quotation, 'opinion_exception', 'granted', null, [
            'confirmed_transfer' => false,
            'reason' => $reason,
        ], 'A manager recorded a transfer-outage exception. Send to Broker is not confirmed.');
    }

    public function supersede(Quotation $quotation): void
    {
        if (! $this->enabled($quotation)) {
            return;
        }

        PrivateCarMarketAction::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->update(['superseded_at' => now()]);
    }

    /**
     * @param  Collection<int, UnderwriterSubmission>  $submissions
     * @return list<array{name: string, state: string, detail: string}>
     */
    private function steps(
        Quotation $quotation,
        ?PrivateCarMarketAction $transfer,
        bool $confirmed,
        ?PrivateCarMarketAction $exception,
        ?PrivateCarMarketAction $opinion,
        bool $opinionOpen,
        Collection $submissions,
        ?PrivateCarSaleSelection $sale,
    ): array {
        $quotation->loadMissing('latestVersion');
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $counts = MotorRiskProfile::fromProposal('private_car', $proposal)->completeness(app(MotorRiskCatalogue::class));
        $risk = $counts['filled'] === 0 ? 'Not started' : ($counts['filled'] < $counts['total'] ? 'In progress' : 'Completed');
        $sent = $submissions->filter(fn (UnderwriterSubmission $submission): bool => $submission->delivery_evidence === 'agent_confirmed')->count();
        $replies = $submissions->filter(fn (UnderwriterSubmission $submission): bool => $submission->responses->isNotEmpty())->count();
        $email = $submissions->isEmpty() ? 'Not started' : ($sent === 0 ? 'In progress' : ($sent === $submissions->count() ? 'Completed' : 'In progress'));
        $response = $submissions->isEmpty() ? 'Not started' : ($replies === 0 ? 'Not started' : ($replies === $submissions->count() ? 'Completed' : 'In progress'));
        $saleState = match ($sale?->stage) {
            'accepted' => 'Completed',
            'selected' => 'In progress',
            default => 'Not started',
        };

        return [
            ['name' => 'Complete Private Car risk', 'state' => $risk, 'detail' => $counts['filled'].' of '.$counts['total'].' details recorded.'],
            ['name' => 'Get Open GI rate', 'state' => 'Unavailable', 'detail' => 'Motor getQuote is not authorised. No request is sent.'],
            ['name' => 'Check CTM', 'state' => 'Unavailable', 'detail' => 'Optional. Compare the Market is not connected, so no aggregator quotation is retrieved.'],
            ['name' => 'Send to Broker', 'state' => $this->transferState($transfer, $confirmed), 'detail' => $this->transferDetail($transfer, $confirmed)],
            ['name' => 'Get Eòlas Opinion', 'state' => $opinion instanceof PrivateCarMarketAction ? 'Completed' : ($opinionOpen ? 'Ready' : 'Not started'), 'detail' => $exception instanceof PrivateCarMarketAction ? 'A manager exception is recorded. It is not a confirmed transfer.' : 'The normal workflow waits for a confirmed transfer.'],
            ['name' => 'Email specialist insurers', 'state' => $email, 'detail' => $submissions->count().' draft'.($submissions->count() === 1 ? '' : 's').', '.$sent.' confirmed sent by an agent.'],
            ['name' => 'Record insurer responses', 'state' => $response, 'detail' => $replies.' of '.$submissions->count().' approached insurers have a stored reply.'],
            ['name' => 'Select insurer and complete the sale', 'state' => $saleState, 'detail' => 'Payment is unavailable. Policy issuance is unavailable. No active policy is created.'],
        ];
    }

    private function transferState(?PrivateCarMarketAction $transfer, bool $confirmed): string
    {
        if ($confirmed) {
            return 'Delivered';
        }

        return match ($transfer?->status) {
            null => 'Not started',
            'ready' => 'Ready',
            'in_progress' => 'In progress',
            'queued' => 'Queued',
            'failed', 'provider_unavailable' => 'Failed',
            'undeliverable' => 'Undeliverable',
            'investigation' => 'Requires investigation',
            default => 'Unavailable',
        };
    }

    private function transferDetail(?PrivateCarMarketAction $transfer, bool $confirmed): string
    {
        if ($confirmed) {
            return 'A verified delivery acknowledgement is stored. An APM policy reference is not a bound policy.';
        }

        return match ($transfer?->status) {
            'queued' => 'Open GI queued the import. Queued is not delivered.',
            'undeliverable' => 'Delivery attempts are exhausted.',
            'ready' => 'A getQuote reference is stored. No transfer has been sent.',
            default => 'No Open GI transfer has been confirmed.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function contract(): array
    {
        return [
            'verified' => false,
            'operation' => null,
            'considered' => ['sendToBroker', 'create-brooms', 'create-apm'],
            'reason' => 'Guide v29 says sendToBroker imports an existing Hosted eQuotes quote into the back office. It does not bind cover or issue a policy. The request needs RequestorID, the quote ref and seq from getQuote, and either InStream or xStream frames. The success sample returns State S and an APMPolicyReference. Queued and Failed are separate. HostedQuoteSendToBrokerRequest.xsd is named and not in the available files. All Sport has no getQuote reference yet, so no request is sent. create-brooms is a different Open Interchange job and is not used as the conversion.',
        ];
    }

    /**
     * @param  array<string, mixed>  $outcome
     */
    private function remember(Quotation $quotation, string $kind, string $status, ?string $operation, array $outcome, string $activity): PrivateCarMarketAction
    {
        $existing = PrivateCarMarketAction::query()
            ->where('quotation_id', $quotation->id)
            ->where('quote_version_id', $quotation->latestVersion?->id)
            ->where('kind', $kind)
            ->whereNull('superseded_at')
            ->latest('occurred_at')
            ->first();

        if ($existing instanceof PrivateCarMarketAction && $existing->status === 'confirmed') {
            return $existing;
        }

        $attributes = [
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'kind' => $kind,
            'status' => $status,
            'operation' => $operation,
            'outcome' => $outcome,
            'error_message' => $status === 'confirmed' ? null : ($outcome['message'] ?? $outcome['reason'] ?? null),
            'initiated_by' => auth()->id(),
            'occurred_at' => now(),
        ];

        if ($existing instanceof PrivateCarMarketAction) {
            $existing->update($attributes);
            $action = $existing->refresh();
        } else {
            $action = PrivateCarMarketAction::query()->create($attributes);
        }

        $this->activity->record($quotation, 'market.'.$kind, $activity, $quotation->customer_id, [
            'status' => $status,
            'external_call' => false,
        ]);

        return $action;
    }

    private function guard(Quotation $quotation): void
    {
        if (! $this->enabled($quotation)) {
            throw ValidationException::withMessages([
                'market' => 'This market journey is not enabled for this broker.',
            ]);
        }
    }
}
