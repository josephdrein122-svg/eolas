<?php

namespace App\Integrations\OpenGi;

use App\Models\InsurerQuoteSelection;
use App\Models\OpenGiComprehensivePreview;
use App\Models\OpenGiTransfer;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Pre-payment OpenInterchange transfer.
 *
 * create-apm sends the saved risk to the broker before payment.
 * Hosted Quotes sendToBroker remains the getQuote import and is not called.
 * A transfer does not take payment, bind cover, issue a policy, or allocate
 * a simulated broker reference.
 */
class OpenGiInterchangeService
{
    public function __construct(
        private OpenGiInterchangeMessage $messages,
        private OpenGiInterchangeTransport $transport,
        private ActivityRecorder $activity,
        private OpenGiFieldRegistry $registry,
        private OpenGiExpandedMapping $expansion,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Quotation $quotation, ?string $kind = null, bool $detailed = true): array
    {
        $kind ??= $this->kind($quotation);
        $quotation->loadMissing(['product', 'customer', 'brand']);

        if (! $detailed && filled($quotation->provider_broker_reference)) {
            return $this->recordedPreview($quotation, $kind);
        }

        $message = $this->messages->build($quotation, $kind);
        $message['mapping'] = $this->registry->summary((string) ($quotation->product?->code ?? ''), (string) ($message['xml'] ?? ''));
        unset($message['envelope']);
        $transferQuery = $quotation->openGiTransfers()->latest();

        if (! $detailed) {
            $transferQuery->select([
                'id',
                'quotation_id',
                'state',
                'kind',
                'message',
                'broker_reference',
                'created_at',
            ]);
        }

        $transfers = $detailed
            ? $transferQuery->limit(15)->get()
            : collect([$transferQuery->first()])->filter();
        $latest = $transfers->first();
        $message['history'] = $detailed
            ? $transfers->map(fn (OpenGiTransfer $transfer): array => [
                'state' => $transfer->state,
                'kind' => $transfer->kind,
                'message' => $transfer->message,
                'broker_reference' => $transfer->broker_reference,
                'recorded_at' => $transfer->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                'fields' => OpenGiInterchangeResponse::fields((string) $transfer->request_xml, $transfer->response_xml),
                'request_xml' => $this->messages->redact((string) $transfer->request_xml),
                'response_xml' => $transfer->response_xml,
            ])->all()
            : [];
        $blocking = $latest instanceof OpenGiTransfer && in_array($latest->state, ['pending', 'unknown', 'confirmed'], true);
        $readiness = $this->readiness($quotation->product?->code);
        $message['can_transmit'] = $readiness['ready'] === true
            && $this->blockingGaps($message['missing']) === []
            && ! $blocking
            && ! filled($quotation->provider_broker_reference);
        $message['blockers'] = $readiness['blockers'];
        $message['transfer_state'] = $latest?->state;
        $message['broker_reference'] = $latest?->broker_reference ?: $quotation->provider_broker_reference;
        $message['policy_reference'] = $quotation->provider_policy_reference;
        $message['transfer_message'] = $latest?->message;
        $message['field_report'] = $detailed && $latest instanceof OpenGiTransfer
            ? OpenGiInterchangeResponse::fields((string) $latest->request_xml, $latest->response_xml)
            : [];
        $confirmed = $transfers->first(fn (OpenGiTransfer $transfer): bool => $transfer->state === 'confirmed');
        $recordedBranch = null;

        if ($detailed && $confirmed instanceof OpenGiTransfer && preg_match('/<branch>([^<]*)<\/branch>/', (string) $confirmed->request_xml, $matches) === 1) {
            $recordedBranch = $matches[1];
        }

        $message['recorded_branch'] = $recordedBranch;

        $viewer = auth()->user();

        if ($detailed && ($viewer?->hasPermission('quotes.create') === true || $viewer?->hasPermission('integrations.open-gi-uat') === true)) {
            $message['expansion'] = $this->expansion->assess($quotation);
            $message['field_checks'] = $quotation->openGiTransfers()
                ->with('fieldChecks')
                ->latest()
                ->limit(15)
                ->get()
                ->flatMap(fn (OpenGiTransfer $transfer) => $transfer->fieldChecks)
                ->values()
                ->all();
        }

        return $message;
    }

    /**
     * A stored prospect is not built again for the quotation frame.
     * The Open GI record still loads the full message when its tab is opened.
     *
     * @return array<string, mixed>
     */
    private function recordedPreview(Quotation $quotation, string $kind): array
    {
        $latest = $quotation->openGiTransfers()->latest()->first([
            'id',
            'quotation_id',
            'state',
            'kind',
            'message',
            'broker_reference',
            'created_at',
        ]);
        $customer = $quotation->customer;
        $name = trim(trim((string) $customer?->first_name).' '.trim((string) $customer?->last_name));

        return [
            'kind' => $kind,
            'branch' => '',
            'queue' => '',
            'customer' => $name !== '' ? $name : 'Not recorded',
            'product' => (string) ($quotation->product?->name ?? ''),
            'insurer' => null,
            'missing' => [],
            'unmapped' => [],
            'notes' => [],
            'xml' => '',
            'credentials' => [
                'licence_key' => false,
                'mars_reference' => false,
                'b_number' => false,
                'wsdl' => false,
            ],
            'mapping' => [],
            'history' => [],
            'can_transmit' => false,
            'blockers' => [],
            'transfer_state' => $latest?->state,
            'broker_reference' => $latest?->broker_reference ?: $quotation->provider_broker_reference,
            'policy_reference' => $quotation->provider_policy_reference,
            'transfer_message' => $latest?->message,
            'field_report' => [],
            'recorded_branch' => null,
        ];
    }

    /**
     * @param  list<string>  $frames
     * @param  list<string>  $paths
     * @param  list<string>  $exclude
     * @return array<string, mixed>
     */
    public function previewProbe(Quotation $quotation, array $frames, array $paths, bool $includeUnverified, array $exclude = []): array
    {
        $quotation->loadMissing('product');
        $message = $this->messages->build($quotation, $this->kind($quotation));
        $probe = $this->expansion->probe($quotation, $message, $frames, $paths, $includeUnverified, $exclude);
        $probe['envelope'] = $this->messages->redact($probe['envelope']);
        $probe['mapping_revision'] = OpenGiExpandedMapping::MAPPING_REVISION;

        return $probe;
    }

    /**
     * @param  array<string, mixed>  $probe
     */
    public function rememberPreview(Quotation $quotation, User $user, array $probe): OpenGiComprehensivePreview
    {
        $quotation->loadMissing('latestVersion');
        $selection = $this->currentSelection($quotation);

        return OpenGiComprehensivePreview::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'insurer_quote_selection_id' => $selection?->id,
            'user_id' => $user->id,
            'insurer_name' => $selection?->insurer_name,
            'selection_selected_at' => $selection?->selected_at,
            'xml' => (string) ($probe['xml'] ?? ''),
            'submitted' => array_values(is_array($probe['submitted'] ?? null) ? $probe['submitted'] : []),
            'mapping_revision' => OpenGiExpandedMapping::MAPPING_REVISION,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $sessionPreview
     * @return array{preview: OpenGiComprehensivePreview}|array{message: string}
     */
    public function findPreview(Quotation $quotation, User $user, ?string $previewId, ?array $sessionPreview): array
    {
        if (is_string($previewId) && $previewId !== '') {
            $preview = OpenGiComprehensivePreview::query()->find($previewId);

            if (! $preview instanceof OpenGiComprehensivePreview || $preview->quotation_id !== $quotation->id || $preview->user_id !== $user->id) {
                return [
                    'message' => 'This preview could not be found for this quotation. Nothing was sent, and the restricted transfer was not used. Preview the transfer again.',
                ];
            }

            $reason = $this->previewChange($quotation, $preview);

            return $reason === null ? ['preview' => $preview] : ['message' => $reason];
        }

        if (is_array($sessionPreview) && ($sessionPreview['quotation_id'] ?? null) === $quotation->id && is_string($sessionPreview['xml'] ?? null) && $sessionPreview['xml'] !== '') {
            if (($sessionPreview['mapping_revision'] ?? null) !== OpenGiExpandedMapping::MAPPING_REVISION) {
                return [
                    'message' => 'The comprehensive mappings have changed since this preview. Nothing was sent, and the restricted transfer was not used. Preview the transfer again.',
                ];
            }

            return ['preview' => $this->rememberPreview($quotation, $user, $sessionPreview)];
        }

        return [
            'message' => 'Preview the comprehensive transfer before sending. Nothing was sent, and the restricted transfer was not used.',
        ];
    }

    /**
     * @return array{outcome: string, message: string}
     */
    public function transmitStored(Quotation $quotation, User $user, OpenGiComprehensivePreview $preview): array
    {
        $reason = $this->previewChange($quotation, $preview);

        if ($reason !== null) {
            return [
                'outcome' => 'blocked',
                'message' => $reason,
            ];
        }

        if ($preview->quotation_id !== $quotation->id || $preview->user_id !== $user->id || $preview->xml === '') {
            return [
                'outcome' => 'blocked',
                'message' => 'This preview cannot be sent for this quotation. Nothing was sent, and the restricted transfer was not used.',
            ];
        }

        $quotation->loadMissing('product');
        $message = $this->messages->build($quotation, $this->kind($quotation));
        $branch = (string) $message['branch'];

        if (preg_match('/<branch>([^<]*)<\/branch>/', $preview->xml, $matches) === 1) {
            $branch = $matches[1];
        }

        $message['xml'] = $preview->xml;
        $message['branch'] = $branch;
        $message['envelope'] = $this->messages->wrap($preview->xml, $branch);
        $result = $this->dispatch($quotation, $user, 'uat_probe', $message);
        $rejections = [];
        $submitted = is_array($preview->submitted) ? $preview->submitted : [];

        if (isset($result['transfer_id'])) {
            $transfer = OpenGiTransfer::query()->find($result['transfer_id']);

            if ($transfer instanceof OpenGiTransfer) {
                if ($result['outcome'] === 'failed') {
                    $rejections = OpenGiInterchangeResponse::fieldRejections((string) $transfer->response_xml, (string) $transfer->request_xml);
                    $result['message'] = $this->rejectionDetail($result['message'], $rejections);
                    $transfer->update(['message' => $result['message']]);
                }

                if (($result['created'] ?? false) === true) {
                    $this->expansion->record($transfer, $submitted, $this->apiState($result['outcome']), $rejections);
                }
            }
        }

        unset($result['created'], $result['transfer_id']);

        return $result;
    }

    private function previewChange(Quotation $quotation, OpenGiComprehensivePreview $preview): ?string
    {
        $quotation->loadMissing('latestVersion');
        $blocked = 'Nothing was sent, and the restricted transfer was not used. Preview the transfer again.';

        if ($preview->quote_version_id !== $quotation->latestVersion?->id) {
            return 'The quotation has changed since this preview. '.$blocked;
        }

        if ($preview->mapping_revision !== OpenGiExpandedMapping::MAPPING_REVISION) {
            return 'The comprehensive mappings have changed since this preview. '.$blocked;
        }

        $selection = $this->currentSelection($quotation);
        $currentSelectedAt = $selection?->selected_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $storedSelectedAt = $preview->selection_selected_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s');

        if ($preview->insurer_quote_selection_id !== $selection?->id || $preview->insurer_name !== $selection?->insurer_name || $storedSelectedAt !== $currentSelectedAt) {
            return 'The selected insurer has changed since this preview. '.$blocked;
        }

        return null;
    }

    private function currentSelection(Quotation $quotation): ?InsurerQuoteSelection
    {
        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->latest('selected_at')
            ->first();

        return $selection instanceof InsurerQuoteSelection ? $selection : null;
    }

    /**
     * @param  list<array{path: string, frame: string, field: string, value: string, error: string}>  $rejections
     */
    private function rejectionDetail(string $message, array $rejections): string
    {
        $lines = [$message];

        foreach ($rejections as $rejection) {
            if ($rejection['path'] === '') {
                continue;
            }

            $value = $rejection['value'] !== '' ? $rejection['value'] : 'blank';
            $lines[] = $rejection['path'].' was submitted as '.$value.'.';
        }

        $lines[] = 'The restricted transfer was not sent.';

        return implode(' ', array_values(array_unique($lines)));
    }

    /**
     * @return array{outcome: string, message: string}
     */
    public function transmit(Quotation $quotation, User $user, string $kind): array
    {
        $quotation->loadMissing('product');
        $message = $this->messages->build($quotation, $kind);
        $probe = $this->expansion->probe($quotation, $message, ['PC', 'CF', 'NEGX', 'EC'], [], true, ['CF/years.ncb']);
        $preview = $this->rememberPreview($quotation, $user, $probe);
        $message['xml'] = $preview->xml;
        $message['envelope'] = $this->messages->wrap($preview->xml, (string) $message['branch']);
        $result = $this->dispatch($quotation, $user, 'uat_probe', $message);

        if (isset($result['transfer_id']) && ($result['created'] ?? false) === true) {
            $transfer = OpenGiTransfer::query()->find($result['transfer_id']);

            if ($transfer instanceof OpenGiTransfer) {
                $this->expansion->record($transfer, is_array($preview->submitted) ? $preview->submitted : [], $this->apiState($result['outcome']));
            }
        }

        unset($result['created'], $result['transfer_id']);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{outcome: string, message: string, created?: bool, transfer_id?: string}
     */
    private function dispatch(Quotation $quotation, User $user, string $kind, array $message): array
    {
        if (filled($quotation->provider_broker_reference)) {
            return [
                'outcome' => 'blocked',
                'message' => 'This quotation already has Open GI reference '.$quotation->provider_broker_reference.'. No further prospect was created.',
            ];
        }

        $gaps = $this->blockingGaps($message['missing']);

        if ($gaps !== []) {
            return [
                'outcome' => 'blocked',
                'message' => implode(' ', $gaps).' No request was sent.',
            ];
        }

        if (! $this->readiness($quotation->product?->code)['ready'] || in_array(false, $message['credentials'], true) || ($message['branch_authorised'] ?? false) !== true) {
            return [
                'outcome' => 'unauthorised',
                'message' => 'Transmission is not authorised. No Open GI request was sent.',
            ];
        }

        $prepared = DB::transaction(function () use ($quotation, $user, $kind, $message): array {
            Quotation::query()->whereKey($quotation->id)->lockForUpdate()->first();
            $existing = OpenGiTransfer::query()
                ->where('quotation_id', $quotation->id)
                ->whereIn('state', ['pending', 'unknown', 'confirmed'])
                ->lockForUpdate()
                ->latest()
                ->first();

            if ($existing instanceof OpenGiTransfer) {
                return ['transfer' => $existing, 'created' => false];
            }

            return [
                'transfer' => OpenGiTransfer::query()->create([
                    'brand_id' => $quotation->brand_id,
                    'quotation_id' => $quotation->id,
                    'quote_version_id' => $quotation->latestVersion?->id,
                    'kind' => $kind,
                    'state' => 'pending',
                    'request_xml' => $this->messages->redact($message['envelope']),
                    'initiated_by' => $user->id,
                ]),
                'created' => true,
            ];
        });

        if ($prepared['created'] !== true) {
            return $this->existing($prepared['transfer']);
        }

        try {
            $body = $this->transport->processMessage($message['envelope']);
        } catch (OpenGiInterchangeTimeout) {
            return $this->finish($prepared['transfer'], $quotation, 'unknown', null, 'Transfer outcome unknown — requires reconciliation', null, true, null, (string) $message['branch']);
        } catch (OpenGiInterchangeException $exception) {
            return $this->finish($prepared['transfer'], $quotation, 'failed', null, $exception->getMessage(), null, false, null, (string) $message['branch']);
        }

        $parsed = OpenGiInterchangeResponse::parse($body);

        return $this->finish(
            $prepared['transfer'],
            $quotation,
            $parsed->outcome,
            $parsed->outcome === 'confirmed' ? $parsed->reference : null,
            $parsed->message,
            $body,
            true,
            $parsed->outcome === 'confirmed' ? $parsed->policyReference : null,
            (string) $message['branch'],
        );
    }

    /**
     * @return array{outcome: string, message: string}
     */
    private function finish(OpenGiTransfer $transfer, Quotation $quotation, string $state, ?string $reference, string $message, ?string $response, bool $providerCalled, ?string $policyReference = null, string $branch = ''): array
    {
        if ($state === 'confirmed' && is_string($response)) {
            $financial = OpenGiInterchangeResponse::financialNote((string) $transfer->request_xml, $response);

            if ($financial !== '') {
                $message .= ' '.$financial;
            }
        }

        $transfer->update([
            'state' => $state,
            'broker_reference' => $reference,
            'response_xml' => $response === null ? null : $this->messages->redact($response),
            'message' => $message,
        ]);

        $stored = [];

        if ($state === 'confirmed' && $reference !== null && ! filled($quotation->provider_broker_reference)) {
            $stored['provider_broker_reference'] = $reference;
        }

        if ($state === 'confirmed' && $policyReference !== null && ! filled($quotation->provider_policy_reference)) {
            $stored['provider_policy_reference'] = $policyReference;
        }

        if ($stored !== []) {
            $quotation->update($stored);
        }

        $this->activity->record($quotation, 'quote.open_gi_transfer_'.$state, $message, $quotation->customer_id, [
            'transfer_id' => $transfer->id,
            'state' => $state,
            'broker_reference' => $reference,
            'policy_reference' => $policyReference,
            'provider_called' => $providerCalled,
            'payment_taken' => false,
            'cover_bound' => false,
            'branch' => $branch,
        ]);

        return [
            'outcome' => $state,
            'message' => $message,
            'created' => true,
            'transfer_id' => $transfer->id,
        ];
    }

    /**
     * @param  list<string>  $missing
     * @return list<string>
     */
    private function blockingGaps(array $missing): array
    {
        return array_values(array_filter(
            $missing,
            fn (string $item): bool => str_contains($item, 'could not be matched')
                || str_contains($item, 'not confirmed')
                || str_contains($item, 'not authorised')
                || str_contains($item, 'is not in the retrieved'),
        ));
    }

    private function apiState(string $outcome): string
    {
        return match ($outcome) {
            'confirmed' => 'accepted_response',
            'failed' => 'rejected',
            default => 'unknown',
        };
    }

    /**
     * @return array{outcome: string, message: string}
     */
    private function existing(OpenGiTransfer $transfer): array
    {
        if ($transfer->state === 'confirmed') {
            return [
                'outcome' => 'blocked',
                'message' => 'This quotation already has an Open GI broker transfer. A second request was not sent.',
            ];
        }

        return [
            'outcome' => 'unknown',
            'message' => 'Transfer outcome unknown — requires reconciliation. It was not sent again.',
        ];
    }

    private function kind(Quotation $quotation): string
    {
        $selected = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->exists();

        return $selected ? 'selected_insurer' : 'no_insurer';
    }

    /**
     * Configuration presence only. Secret values are not returned.
     *
     * @return array<string, mixed>
     */
    public function readiness(?string $productCode = null): array
    {
        $config = config('integrations.providers.open_gi_interchange');
        $wsdl = trim((string) ($config['wsdl'] ?? ''));
        $policyType = trim((string) ($config['private_car_policy_type'] ?? ''));
        $credentials = [
            'licence_key' => filled($config['licence_key'] ?? null),
            'mars_reference' => filled($config['mars_reference'] ?? null),
            'b_number' => filled($config['b_number'] ?? null),
        ];
        $blockers = [];

        if ($wsdl === '') {
            $blockers[] = 'The OpenInterchange WSDL is not configured. Set OPEN_GI_INTERCHANGE_WSDL to the HTTPS processMessage WSDL supplied by Open GI. The local fixture is not that service.';
        } elseif (! str_starts_with($wsdl, 'https://')) {
            $blockers[] = 'The configured WSDL is not an HTTPS OpenInterchange address. A production endpoint has not been guessed.';
        }

        if (in_array(false, $credentials, true)) {
            $blockers[] = 'The licence key, MARS reference, or B number is not configured in the server environment.';
        }

        $privateCarTypeConfirmed = ($config['policy_type_verified'] ?? false) === true
            && $policyType !== ''
            && strcasecmp($policyType, 'TX') !== 0;

        if ($productCode !== 'taxi' && ! $privateCarTypeConfirmed) {
            $blockers[] = 'Private Car requires the confirmed policy type PC. TX is the taxi code and is rejected.';
        }

        if (($config['enabled'] ?? false) !== true || ($config['transmit'] ?? false) !== true) {
            $blockers[] = 'Transmission is switched off. OPEN_GI_INTERCHANGE_ENABLED and OPEN_GI_INTERCHANGE_TRANSMIT stay false until the WSDL, credentials, and Private Car policy type are verified.';
        }

        return [
            'branch' => (string) ($config['branch'] ?? '1'),
            'queue' => (string) ($config['queue'] ?? '1'),
            'message_type' => 'OICXS',
            'operation' => 'processMessage',
            'action' => 'create-apm',
            'wsdl_configured' => str_starts_with($wsdl, 'https://'),
            'credentials' => $credentials,
            'policy_type_configured' => $policyType !== '' && strcasecmp($policyType, 'TX') !== 0,
            'policy_type_verified' => ($config['policy_type_verified'] ?? false) === true && $policyType !== '' && strcasecmp($policyType, 'TX') !== 0,
            'enabled' => ($config['enabled'] ?? false) === true,
            'transmit' => ($config['transmit'] ?? false) === true,
            'blockers' => $blockers,
            'ready' => $blockers === [],
            'request_sent' => false,
        ];
    }
}
