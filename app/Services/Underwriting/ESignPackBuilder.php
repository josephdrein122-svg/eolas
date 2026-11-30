<?php

namespace App\Services\Underwriting;

use App\Enums\ESignPackStatus;
use App\Models\CustomerAddress;
use App\Models\Document;
use App\Models\ESignPack;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteSelection;
use App\Models\InsurerSchemeDocument;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Documents\SimplePdf;
use App\Services\Organisation\BrandCorrespondence;
use App\Services\Sales\CustomerOfferGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prepares a draft client pack from stored quotation answers.
 * A saved pack is a new version. An earlier version is left unchanged.
 */
class ESignPackBuilder
{
    public function __construct(
        private UnderwriterEmailDraft $drafts,
        private InsurerDocumentSelection $selection,
        private BrandCorrespondence $correspondence,
        private SimplePdf $pdf,
        private ActivityRecorder $activity,
        private CustomerQuotationAcceptance $acceptance,
        private CustomerOfferGate $offers,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Quotation $quotation): array
    {
        $composed = $this->compose($quotation);
        $packs = ESignPack::query()
            ->where('quotation_id', $quotation->id)
            ->with('preparer')
            ->orderBy('version_number')
            ->get()
            ->map(function (ESignPack $pack) use ($composed): array {
                return [
                    'pack' => $pack,
                    'stale' => $pack->risk_hash !== $composed['risk_hash'],
                    'documents' => Document::query()->whereIn('id', $pack->document_ids ?? [])->orderBy('name')->get(),
                ];
            });

        return [
            ...$composed,
            'packs' => $packs,
            'sample_allowed' => $this->sampleAllowed(),
            'declaration' => $this->declaration(),
            'declaration_version' => $this->declarationVersion(),
            'declaration_approved' => (bool) config('underwriters.esign_declaration.approved'),
        ];
    }

    /**
     * @param  list<string>  $ipidIds
     */
    public function save(Quotation $quotation, User $user, array $ipidIds, bool $includeSample): ESignPack
    {
        $this->offers->assertSettled($quotation);

        if ($includeSample && ! $this->sampleAllowed()) {
            throw ValidationException::withMessages([
                'include_sample' => 'Sample documents are only available for local testing and must not be sent to customers.',
            ]);
        }

        $composed = $this->compose($quotation);
        $documents = [];
        $ipidSnapshots = [];
        $letter = $this->storeGenerated($quotation, $user, 'Quotation proposal letter '.$quotation->reference, $composed['letter']);
        $statement = $this->storeGenerated($quotation, $user, 'Statement of Fact '.$quotation->reference, $composed['statement']);
        $documents[] = $letter->id;
        $documents[] = $statement->id;

        foreach ($this->chosenIpids($quotation, $ipidIds) as $source) {
            $copy = $this->selection->retainCopy($source, $quotation, $user);
            $documents[] = $copy->id;
            $ipidSnapshots[] = [
                'name' => $source->name,
                'version' => $source->version,
                'document_id' => $copy->id,
                'sample' => false,
                'insurer_scheme_document_id' => $source->id,
            ];
        }

        if ($includeSample) {
            $sample = $this->storeGenerated($quotation, $user, 'SAMPLE IPID — not for customers', [
                'SAMPLE — NOT FOR CUSTOMERS.',
                'This is not an Insurance Product Information Document.',
                'Do not send this file to a customer.',
            ]);
            $documents[] = $sample->id;
            $ipidSnapshots[] = [
                'name' => 'SAMPLE IPID — not for customers',
                'version' => 'sample',
                'document_id' => $sample->id,
                'sample' => true,
                'insurer_scheme_document_id' => null,
            ];
        }

        $genuine = collect($ipidSnapshots)->contains(fn (array $ipid): bool => $ipid['sample'] === false);
        $complete = $composed['missing'] === [] && $genuine && ! $includeSample;
        $version = ((int) ESignPack::query()->where('quotation_id', $quotation->id)->max('version_number')) + 1;
        $pack = ESignPack::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'version_number' => $version,
            'reference' => $quotation->reference.'-ESIGN-'.$version,
            'status' => $complete ? ESignPackStatus::ReadyForSigning : ESignPackStatus::Draft,
            'risk_hash' => $composed['risk_hash'],
            'document_ids' => $documents,
            'created_by' => $user->id,
            'snapshot' => [
                'customer' => [
                    'name' => $composed['customer_name'],
                    'reference' => $composed['customer_reference'],
                    'email' => $composed['customer_email'],
                ],
                'quotation_reference' => $quotation->reference,
                'letter' => $composed['letter'],
                'statement' => $composed['statement'],
                'missing' => $composed['missing'],
                'answers' => $composed['answers'],
                'proposal' => $composed['proposal'],
                ...$this->declarationSnapshotFor($composed['facts']),
                'facts' => $composed['facts'],
                'ipids' => $ipidSnapshots,
                'complete' => $complete,
                'sample' => $includeSample,
            ],
        ]);

        $this->activity->record(
            $quotation,
            'esign_pack.draft_saved',
            'Draft e-sign pack '.$pack->reference.' was saved. Nothing was emailed or signed.',
            $quotation->customer_id,
            ['esign_pack_id' => $pack->id, 'version' => $pack->version_number],
        );

        return $pack;
    }

    public function currentRiskHash(Quotation $quotation): string
    {
        return (string) $this->compose($quotation)['risk_hash'];
    }

    public function sampleAllowed(): bool
    {
        return ! app()->environment('production') && app()->environment(['local', 'testing']);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestForm(Quotation $quotation, string $subject, string $body): array
    {
        $composed = $this->compose($quotation);
        $latest = ESignPack::query()
            ->where('quotation_id', $quotation->id)
            ->orderByDesc('version_number')
            ->first();
        $documents = [
            'Quotation Proposal',
            'Statement of Fact',
        ];

        if ($this->sampleAllowed()) {
            $documents[] = 'Test IPID';
        }

        foreach ($composed['ipids'] as $ipid) {
            if (is_array($ipid) && filled($ipid['name'] ?? null)) {
                $documents[] = trim($ipid['name'].' '.(string) ($ipid['version'] ?? ''));
            }
        }

        $snapshot = is_array($latest?->snapshot) ? $latest->snapshot : [];
        $facts = is_array($composed['facts'] ?? null) ? $composed['facts'] : [];
        $offer = $this->acceptance->offer($quotation);
        $acceptance = ($facts['journey'] ?? null) === 'customer_quotation_acceptance' || ($offer['selected'] ?? false) === true;
        $shown = $acceptance && ($facts['confirmed'] ?? false) !== true ? $offer : null;
        $savedSubject = trim((string) ($snapshot['email_subject'] ?? ''));
        $savedBody = trim((string) ($snapshot['email_body'] ?? ''));
        $savedRecipient = trim((string) ($snapshot['recipient_email'] ?? ''));
        $acceptanceMissing = $this->acceptanceMissing($quotation, $latest);

        return [
            'customer_name' => $composed['customer_name'],
            'customer_email' => $composed['customer_email'] === 'Not recorded' ? '' : $composed['customer_email'],
            'recipient_email' => $savedRecipient,
            'quotation_reference' => $composed['quotation_reference'],
            'address' => $composed['address'],
            'make' => (string) ($composed['answers']['Make'] ?? ''),
            'missing' => $composed['missing'],
            'documents' => $documents,
            'subject' => $savedSubject !== '' ? $savedSubject : $subject,
            'body' => $savedBody !== '' ? $savedBody : $body,
            'test_ipid' => $this->sampleAllowed(),
            'insurer' => is_array($shown) ? (string) ($shown['insurer'] ?? '') : (string) ($facts['insurer'] ?? 'not confirmed'),
            'selected_premium' => is_array($shown) && filled($shown['insurer_premium'] ?? null) ? money((string) $shown['insurer_premium']) : '',
            'customer_premium' => is_array($shown)
                ? (filled($shown['customer_premium'] ?? null) ? 'GBP '.$shown['customer_premium'] : 'Not recorded')
                : (string) ($facts['premium'] ?? 'not confirmed'),
            'excess' => is_array($shown) && filled($shown['excess'] ?? null) ? money((string) $shown['excess']) : '',
            'insurer_reference' => is_array($shown) ? (string) ($shown['insurer_reference'] ?? '') : '',
            'cover_start' => is_array($shown)
                ? (filled($shown['cover_start'] ?? null) ? (string) $shown['cover_start'] : 'Not recorded')
                : (string) ($facts['cover_start'] ?? 'not confirmed'),
            'quotation_acceptance' => is_array($shown),
            'customer_premium_required' => is_array($shown) && ($shown['genuine'] ?? false) === true && ($shown['customer_premium_missing'] ?? false) === true,
            'ready' => $acceptanceMissing === [],
            'acceptance_missing' => $acceptanceMissing,
            'downloads' => $latest instanceof ESignPack
                ? Document::query()->whereIn('id', $latest->document_ids ?? [])->orderBy('name')->get()
                : collect(),
            'pack' => $latest,
            'public_signing_url' => app(SigningLinkAddress::class)->base(),
            'public_signing_reason' => app(SigningLinkAddress::class)->reason(),
            'local_test_warning' => app(SigningLinkAddress::class)->localTestWarning(),
            'mail_send_message' => $this->mailSendNotice($quotation),
            'test_delivery_available' => app()->environment('local'),
            'test_recipient' => (string) config('underwriters.esign_email.test_recipient'),
        ];
    }

    public function prepareRequest(Quotation $quotation, User $user, string $recipient, string $subject, string $body, ?string $offeredCustomerPremium = null, ?string $proposedCoverStart = null): ESignPack
    {
        $this->offers->assertSettled($quotation);
        $composed = $this->compose($quotation, $offeredCustomerPremium, $proposedCoverStart);
        $facts = is_array($composed['facts'] ?? null) ? $composed['facts'] : [];
        $offer = $this->acceptance->offer($quotation);
        $confirmed = $quotation->insurerQuoteConfirmation instanceof InsurerQuoteConfirmation
            && $quotation->insurerQuoteConfirmation->confirmed_at !== null;

        if (! $confirmed && ($offer['selected'] ?? false) === true && ($offer['genuine'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'recipient_email' => (string) ($offer['block_reason'] ?: 'This quotation cannot be sent for customer acceptance.'),
            ]);
        }

        if (($facts['journey'] ?? null) === 'customer_quotation_acceptance' && ($facts['customer_premium_recorded'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'offered_customer_premium' => 'Record the premium offered to the customer.',
            ]);
        }
        $recorded = trim((string) $quotation->customer?->email);
        $letter = $this->storeGenerated($quotation, $user, 'Quotation Proposal '.$quotation->reference, $this->proposalLines($quotation, $composed));
        $statement = $this->storeGenerated($quotation, $user, 'Statement of Fact '.$quotation->reference, $this->statementLines($composed));
        $documents = [$letter->id, $statement->id];
        $ipids = [];
        $sample = false;

        if ($this->sampleAllowed()) {
            $testIpid = $this->storeGenerated($quotation, $user, 'Test IPID', [
                'Test IPID',
                'This is a placeholder for development.',
            ]);
            $documents[] = $testIpid->id;
            $ipids[] = [
                'name' => 'Test IPID',
                'version' => 'test',
                'document_id' => $testIpid->id,
                'sample' => true,
                'insurer_scheme_document_id' => null,
            ];
            $sample = true;
        }

        $version = ((int) ESignPack::query()->where('quotation_id', $quotation->id)->max('version_number')) + 1;
        $pack = ESignPack::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'version_number' => $version,
            'reference' => $quotation->reference.'-ESIGN-'.$version,
            'status' => ESignPackStatus::Draft,
            'risk_hash' => $composed['risk_hash'],
            'document_ids' => $documents,
            'created_by' => $user->id,
            'snapshot' => [
                'customer' => [
                    'name' => $composed['customer_name'],
                    'reference' => $composed['customer_reference'],
                    'email' => $composed['customer_email'],
                ],
                'recipient_email' => $recipient,
                'email_subject' => $subject,
                'email_body' => $body,
                'quotation_reference' => $quotation->reference,
                'letter' => $composed['letter'],
                'statement' => $composed['statement'],
                'missing' => $composed['missing'],
                'answers' => $composed['answers'],
                'proposal' => $composed['proposal'],
                ...$this->declarationSnapshotFor($composed['facts']),
                'facts' => $composed['facts'],
                'ipids' => $ipids,
                'complete' => false,
                'sample' => $sample,
            ],
        ]);

        $this->activity->record(
            $quotation,
            'esign_pack.draft_saved',
            'E-sign documents '.$pack->reference.' were prepared. Nothing was emailed or signed.',
            $quotation->customer_id,
            ['esign_pack_id' => $pack->id, 'version' => $pack->version_number, 'test_ipid' => $sample],
        );

        if ($recorded !== '' && strcasecmp($recorded, $recipient) !== 0) {
            $this->activity->record(
                $quotation,
                'esign.recipient_changed',
                'E-sign recipient changed from '.$recorded.' to '.$recipient.'.',
                $quotation->customer_id,
                ['esign_pack_id' => $pack->id, 'recorded_email' => $recorded, 'recipient_email' => $recipient],
            );
        }

        return $pack;
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(Quotation $quotation, ?string $offeredCustomerPremium = null, ?string $proposedCoverStart = null): array
    {
        $quotation->loadMissing(['customer.addresses', 'brand', 'product', 'latestVersion', 'currentSelection', 'insurerQuoteConfirmation']);
        $assessment = $this->drafts->assess($quotation);
        $lines = is_array($assessment['lines'] ?? null) ? $assessment['lines'] : [];
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $address = $this->address($quotation, $lines);
        $missing = array_values($assessment['missing'] ?? []);

        if ($address === '') {
            $missing[] = 'Customer address';
        }

        $facts = $this->facts($quotation, $offeredCustomerPremium, $proposedCoverStart);
        $customerReference = (string) ($quotation->customer?->reference ?: 'Not recorded');
        $email = (string) ($quotation->customer?->email ?: 'Not recorded');
        $letter = [
            $facts['heading'],
            'Date: '.$facts['date'],
            'Customer: '.$assessment['customer'],
            'Customer reference: '.$customerReference,
            'Quotation reference: '.$quotation->reference,
            'Email: '.$email,
        ];

        foreach (['Registration', 'Make', 'Model', 'Vehicle value (£)', 'Cover', 'Date of birth', 'Sporting profession', 'Team / club'] as $label) {
            $letter[] = $label.': '.($lines[$label] ?? 'Not recorded');
        }

        $letter[] = 'Driver: '.$assessment['customer'];
        $letter[] = 'Premium: '.$facts['premium'];
        $letter[] = 'Insurer: '.$facts['insurer'];
        $letter[] = $facts['notice'];

        foreach ($this->priceLines($quotation, $facts) as $line) {
            $letter[] = $line;
        }

        $letter[] = $quotation->brand !== null ? $this->correspondence->signature($quotation->brand) : 'All Sport Insurance';
        $footer = $this->footer($quotation);

        if ($footer !== '') {
            $letter[] = $footer;
        }

        $statement = [
            'Statement of Fact',
            'Customer: '.$assessment['customer'],
            'Customer reference: '.$customerReference,
            'Email: '.$email,
            'Address: '.($address !== '' ? $address : 'Not recorded'),
        ];

        foreach ($lines as $label => $value) {
            $statement[] = $label.': '.$value;
        }

        $statement[] = 'Named drivers: '.implode('; ', $assessment['drivers'] ?? []);

        if ($missing !== []) {
            $statement[] = 'Items to complete before this statement can be used: '.implode('; ', $missing);
        }

        $statement[] = 'Declaration';

        foreach (preg_split("/\n{2,}/", $this->wording($facts)) ?: [] as $paragraph) {
            $paragraph = trim((string) $paragraph);

            if ($paragraph !== '') {
                $statement[] = $paragraph;
            }
        }

        $statement[] = 'No signature is collected on this draft.';

        return [
            'customer_name' => (string) $assessment['customer'],
            'customer_reference' => $customerReference,
            'customer_email' => $email,
            'quotation_reference' => $quotation->reference,
            'letter' => $letter,
            'statement' => $statement,
            'missing' => $missing,
            'answers' => $lines,
            'proposal' => $proposal,
            'address' => $address,
            'facts' => $facts,
            'ipids' => $this->ipids($quotation),
            'risk_hash' => hash('sha256', json_encode([
                'customer' => $assessment['customer'],
                'email' => $email,
                'lines' => $lines,
                'drivers' => $assessment['drivers'] ?? [],
                'proposal' => $proposal,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(Quotation $quotation, ?string $offeredCustomerPremium = null, ?string $proposedCoverStart = null): array
    {
        $timezone = (string) config('eolas.display_timezone', 'Europe/London');
        $confirmation = $quotation->insurerQuoteConfirmation;
        $date = now()->timezone($timezone)->format('d F Y');

        if ($confirmation instanceof InsurerQuoteConfirmation && $confirmation->confirmed_at !== null) {
            return [
                'confirmed' => true,
                'confirmation_id' => $confirmation->id,
                'heading' => 'Quotation',
                'premium' => 'GBP '.$confirmation->customer_premium,
                'insurer' => $confirmation->insurer_name,
                'insurer_reference' => (string) ($confirmation->insurer_reference ?? ''),
                'insurer_premium' => (string) $confirmation->insurer_premium,
                'ipt' => (string) $confirmation->ipt,
                'insurer_fees' => (string) $confirmation->insurer_fees,
                'customer_premium' => (string) $confirmation->customer_premium,
                'cover_start' => $confirmation->cover_start_date?->timezone($timezone)->format('j F Y') ?? '',
                'excess' => $confirmation->excess === null ? '' : (string) $confirmation->excess,
                'terms' => $confirmation->terms,
                'date' => $confirmation->confirmed_at->timezone($timezone)->format('d F Y'),
                'notice' => 'This quotation is not a policy and does not confirm that cover is in force.',
            ];
        }

        $offer = $this->acceptance->offer($quotation);

        if (($offer['genuine'] ?? false) === true) {
            $customer = $offer['customer_premium'];
            $offered = $this->moneyAmount($offeredCustomerPremium);

            if ($customer === null && $offered !== null) {
                $customer = $offered;
            }

            $cover = $offer['cover_start'];
            $chosen = $this->coverDate($proposedCoverStart, $timezone);

            if ($cover === null && $chosen !== null) {
                $cover = $chosen;
            }

            return [
                'confirmed' => false,
                'journey' => 'customer_quotation_acceptance',
                'genuine_offer' => ($offer['genuine'] ?? false) === true,
                'blocked' => ($offer['blocked'] ?? false) === true,
                'block_reason' => $offer['block_reason'],
                'heading' => 'Quotation acceptance',
                'premium' => is_string($customer) && $customer !== '' ? 'GBP '.$customer : 'not recorded',
                'insurer' => (string) ($offer['insurer'] ?? ''),
                'insurer_reference' => (string) ($offer['insurer_reference'] ?? ''),
                'insurer_premium' => (string) ($offer['insurer_premium'] ?? ''),
                'customer_premium' => is_string($customer) ? $customer : '',
                'customer_premium_recorded' => is_string($customer) && $customer !== '',
                'customer_premium_missing' => ($offer['customer_premium_missing'] ?? false) === true && ! (is_string($customer) && $customer !== ''),
                'cover_start' => (string) ($cover ?? ''),
                'excess' => (string) ($offer['excess'] ?? ''),
                'terms' => (string) ($offer['terms'] ?? ''),
                'selection_id' => $offer['selection_id'],
                'terms_hash' => $this->acceptance->termsHash($offer),
                'date' => $date,
                'notice' => 'Signing this quotation acceptance does not put cover in force. Insurance will only start once All Sport Insurance confirms that cover has been arranged.',
            ];
        }

        return [
            'confirmed' => false,
            'heading' => 'Proposal Information — Not Confirmation of Cover',
            'premium' => 'not confirmed',
            'insurer' => 'not confirmed',
            'cover_start' => 'not confirmed',
            'date' => $date,
            'notice' => 'Pricing or insurer acceptance is not confirmed. This is not confirmation of cover.',
        ];
    }

    /**
     * @return list<string>
     */
    private function acceptanceMissing(Quotation $quotation, ?ESignPack $pack): array
    {
        $missing = [];
        $confirmation = $quotation->insurerQuoteConfirmation;
        $snapshot = is_array($pack?->snapshot) ? $pack->snapshot : [];
        $packFacts = is_array($snapshot['facts'] ?? null) ? $snapshot['facts'] : [];

        $offer = $confirmation instanceof InsurerQuoteConfirmation && $confirmation->confirmed_at !== null
            ? null
            : $this->acceptance->offer($quotation);

        if ($confirmation instanceof InsurerQuoteConfirmation && $confirmation->confirmed_at !== null) {
            if ($pack instanceof ESignPack && ! InsurerQuoteConfirmation::recordedFor($pack, $packFacts)) {
                $missing[] = 'Prepare the e-sign documents again so they include the confirmed quotation.';
            }
        } elseif (is_array($offer) && ($offer['selected'] ?? false) === true) {
            if (($offer['blocked'] ?? false) === true) {
                $missing[] = (string) $offer['block_reason'];
            } elseif (($offer['customer_premium_missing'] ?? false) === true && ($packFacts['customer_premium_recorded'] ?? false) !== true) {
                $missing[] = 'The premium offered to the customer has not been recorded.';
            }

            if (($offer['genuine'] ?? false) === true && $pack instanceof ESignPack && filled($packFacts['terms_hash'] ?? null) && $packFacts['terms_hash'] !== $this->acceptance->termsHash($offer)) {
                $missing[] = 'The selected quotation changed. Prepare a new acceptance pack.';
            }
        } else {
            $missing[] = 'A genuine insurer quotation has not been selected.';
        }

        $acceptanceDeclaration = is_array($offer) && ($offer['genuine'] ?? false) === true;

        if ($acceptanceDeclaration && config('underwriters.esign_quotation_acceptance.approved') !== true) {
            $missing[] = 'The quotation acceptance declaration has not been approved.';
        } elseif (! $acceptanceDeclaration && config('underwriters.esign_declaration.approved') !== true) {
            $missing[] = 'The declaration has not been approved.';
        }

        $ipids = is_array($snapshot['ipids'] ?? null) ? $snapshot['ipids'] : [];
        $genuineIpid = false;

        foreach ($ipids as $ipid) {
            if (is_array($ipid) && ($ipid['sample'] ?? false) !== true && filled($ipid['document_id'] ?? null)) {
                $genuineIpid = true;
            }
        }

        if (! $pack instanceof ESignPack || ($snapshot['complete'] ?? false) !== true || ($snapshot['sample'] ?? false) === true || ! $genuineIpid) {
            $missing[] = 'A genuine IPID is not on the prepared pack.';
        }

        if (config('underwriters.esign_email.authorised') !== true) {
            $missing[] = 'Live customer delivery is not configured.';
        }

        return $missing;
    }

    /**
     * @return Collection<int, array{id: string, name: string, version: ?string, insurer: string}>
     */
    private function ipids(Quotation $quotation): Collection
    {
        return $this->selection->available($quotation)
            ->flatMap(function (InsurerMatrixEntry $entry): Collection {
                return $entry->schemeDocuments
                    ->filter(fn (InsurerSchemeDocument $document): bool => $document->category === 'ipid')
                    ->map(fn (InsurerSchemeDocument $document): array => [
                        'id' => $document->id,
                        'name' => $document->name,
                        'version' => $document->version,
                        'insurer' => $entry->displayName(),
                    ]);
            })
            ->values();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, InsurerSchemeDocument>
     */
    private function chosenIpids(Quotation $quotation, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id) && $id !== '')));

        if ($ids === []) {
            return collect();
        }

        $candidates = $this->selection->available($quotation)
            ->flatMap(fn (InsurerMatrixEntry $entry) => $entry->schemeDocuments)
            ->filter(fn (InsurerSchemeDocument $document): bool => $document->category === 'ipid')
            ->keyBy('id');
        $chosen = $candidates->only($ids);

        if ($chosen->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'ipid_ids' => 'Choose an active IPID for this All Sport Private Car insurer, brand and product.',
            ]);
        }

        return collect($ids)->map(function (string $id) use ($chosen): InsurerSchemeDocument {
            $document = $chosen->get($id);

            if (! $document instanceof InsurerSchemeDocument) {
                throw ValidationException::withMessages([
                    'ipid_ids' => 'Choose an active IPID for this All Sport Private Car insurer, brand and product.',
                ]);
            }

            return $document;
        });
    }

    /**
     * @param  list<string>  $lines
     */
    private function storeGenerated(Quotation $quotation, User $user, string $name, array $lines): Document
    {
        $bytes = $this->pdf->render(
            (string) ($quotation->brand?->name ?? 'All Sport Insurance'),
            $lines,
            (string) ($quotation->brand?->primary_colour ?: '#1F4B5A'),
            'Private document',
        );
        $path = 'documents/'.$quotation->brand_id.'/'.Str::ulid().'.pdf';
        Storage::disk('local')->put($path, $bytes);

        return Document::query()->create([
            'brand_id' => $quotation->brand_id,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'uploaded_by' => $user->id,
            'name' => $name,
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => strlen($bytes),
        ]);
    }

    /**
     * @param  array<string, mixed>  $composed
     * @return list<string>
     */
    private function proposalLines(Quotation $quotation, array $composed): array
    {
        $facts = is_array($composed['facts'] ?? null) ? $composed['facts'] : [];
        $answers = is_array($composed['answers'] ?? null) ? $composed['answers'] : [];
        $vehicle = trim(implode(' ', array_filter([
            $this->recordedAnswer($answers, 'Make'),
            $this->recordedAnswer($answers, 'Model'),
        ])));
        $lines = [
            (string) ($facts['heading'] ?? 'Proposal Information — Not Confirmation of Cover'),
            'Date: '.(string) ($facts['date'] ?? ''),
            'Customer: '.(string) ($composed['customer_name'] ?? ''),
            'Email: '.(string) ($composed['customer_email'] ?? ''),
            'Address: '.((string) ($composed['address'] ?? '') !== '' ? $composed['address'] : 'Not recorded'),
            'Quotation reference: '.$quotation->reference,
            'Vehicle: '.($vehicle !== '' ? $vehicle : 'Not recorded'),
            'Registration: '.($this->recordedAnswer($answers, 'Registration') ?: 'Not recorded'),
            'Cover: '.($this->recordedAnswer($answers, 'Cover') ?: 'Not recorded'),
            'Premium: '.(string) ($facts['premium'] ?? 'not confirmed'),
            'Insurer: '.(string) ($facts['insurer'] ?? 'not confirmed'),
            (string) ($facts['notice'] ?? 'Pricing or insurer acceptance is not confirmed. This is not confirmation of cover.'),
        ];

        foreach ($this->priceLines($quotation, $facts) as $line) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    private function priceLines(Quotation $quotation, array $facts): array
    {
        if (($facts['journey'] ?? null) === 'customer_quotation_acceptance') {
            $lines = [];

            if (filled($facts['insurer_reference'] ?? null)) {
                $lines[] = 'Insurer quotation reference: '.$facts['insurer_reference'];
            }

            if (filled($facts['insurer_premium'] ?? null)) {
                $lines[] = 'Insurer premium: GBP '.$facts['insurer_premium'];
            }

            $lines[] = ($facts['customer_premium_recorded'] ?? false) === true
                ? 'Premium offered to the customer: GBP '.$facts['customer_premium']
                : 'Customer premium: not recorded';
            $lines[] = filled($facts['excess'] ?? null) ? 'Excess: GBP '.$facts['excess'] : 'Excess: not recorded';
            $lines[] = filled($facts['cover_start'] ?? null) ? 'Proposed cover start: '.$facts['cover_start'] : 'Proposed cover start: not recorded';

            if (filled($facts['terms'] ?? null)) {
                $lines[] = 'Terms: '.$facts['terms'];
            }

            $lines[] = (string) ($facts['notice'] ?? '');

            return $lines;
        }

        if (($facts['confirmed'] ?? false) === true) {
            $lines = [];

            if (filled($facts['insurer_reference'] ?? null)) {
                $lines[] = 'Insurer quotation reference: '.$facts['insurer_reference'];
            }

            $lines[] = 'Insurer premium: GBP '.(string) ($facts['insurer_premium'] ?? '');
            $lines[] = 'Insurance premium tax: GBP '.(string) ($facts['ipt'] ?? '0.00');
            $lines[] = 'Insurer fees: GBP '.(string) ($facts['insurer_fees'] ?? '0.00');
            $lines[] = 'Customer premium: '.(string) ($facts['premium'] ?? '');
            $lines[] = 'Cover start: '.(string) ($facts['cover_start'] ?? '');

            if (filled($facts['excess'] ?? null)) {
                $lines[] = 'Excess: GBP '.$facts['excess'];
            }

            if (filled($facts['terms'] ?? null)) {
                $lines[] = 'Terms: '.$facts['terms'];
            }

            return $lines;
        }

        $selection = $quotation->currentSelection;

        if ($selection instanceof InsurerQuoteSelection && is_numeric($selection->annual_premium)) {
            return [
                'Recorded price: '.money((string) $selection->annual_premium).'. This figure is stored on the quotation.',
                'Insurer acceptance is not confirmed.',
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $composed
     * @return list<string>
     */
    private function statementLines(array $composed): array
    {
        $answers = is_array($composed['answers'] ?? null) ? $composed['answers'] : [];
        $hidden = [
            'Vehicle lookup snapshot',
            'Vehicle entry',
            'Vehicle detail source',
        ];
        $groups = [
            'Customer' => ['Address line 1', 'Address line 2', 'Town or city', 'Postcode', 'Email'],
            'Vehicle' => ['Registration', 'Make', 'Model', 'Year', 'Fuel', 'Vehicle value (£)'],
            'Driver' => ['Date of birth', 'Occupation', 'Sporting profession', 'Team / club', 'Driving licence'],
            'Cover' => ['Cover', 'Policy start date', 'Voluntary excess (£)'],
            'Declarations' => [
                'Any accidents, claims or losses in the past five years?',
                'Claim details',
                'Any driving-related convictions in the past five years?',
                'Conviction details',
            ],
        ];
        $lines = [
            'Statement of Fact',
            'Customer: '.(string) ($composed['customer_name'] ?? ''),
            'Quotation reference: '.(string) ($composed['quotation_reference'] ?? ''),
            'Address: '.((string) ($composed['address'] ?? '') !== '' ? $composed['address'] : 'Not recorded'),
        ];
        $used = [];

        foreach ($groups as $heading => $labels) {
            $rows = [];

            foreach ($labels as $label) {
                $value = $this->recordedAnswer($answers, $label);

                if ($value === '') {
                    continue;
                }

                $rows[] = $label.': '.$value;
                $used[$label] = true;
            }

            if ($rows === []) {
                continue;
            }

            $lines[] = $heading;

            foreach ($rows as $row) {
                $lines[] = $row;
            }
        }

        $other = [];

        foreach ($answers as $label => $value) {
            if (! is_string($label) || isset($used[$label]) || in_array($label, $hidden, true)) {
                continue;
            }

            $text = trim((string) $value);

            if ($text === '' || $text === 'Not recorded' || str_starts_with($text, '{')) {
                continue;
            }

            $other[] = $label.': '.$text;
        }

        if ($other !== []) {
            $lines[] = 'Other recorded answers';

            foreach ($other as $row) {
                $lines[] = $row;
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function address(Quotation $quotation, array $lines = []): string
    {
        $address = $quotation->customer?->addresses
            ?->sortByDesc(fn (CustomerAddress $row): int => $row->is_primary ? 1 : 0)
            ->first(fn (CustomerAddress $row): bool => $this->customerAddress($row) !== '');

        if ($address instanceof CustomerAddress) {
            return $this->customerAddress($address);
        }

        $line1 = $this->recordedAnswer($lines, 'Address line 1');
        $postcode = $this->recordedAnswer($lines, 'Postcode');

        if ($line1 === '' || $postcode === '') {
            return '';
        }

        return implode(', ', array_filter([
            $line1,
            $this->recordedAnswer($lines, 'Address line 2'),
            $this->recordedAnswer($lines, 'Town or city'),
            $postcode,
        ], fn (string $part): bool => $part !== ''));
    }

    private function customerAddress(CustomerAddress $address): string
    {
        return implode(', ', array_filter([
            $address->line_1,
            $address->line_2,
            $address->line_3,
            $address->city,
            $address->county,
            $address->postcode,
            $address->country,
        ], fn (mixed $part): bool => is_string($part) && trim($part) !== ''));
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function recordedAnswer(array $answers, string $label): string
    {
        $value = trim((string) ($answers[$label] ?? ''));

        return $value === 'Not recorded' ? '' : $value;
    }

    private function footer(Quotation $quotation): string
    {
        $value = $quotation->brand?->settings()->where('key', 'document_footer')->first()?->value;
        $text = is_array($value) ? ($value['text'] ?? '') : $value;

        return is_string($text) ? trim($text) : '';
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function wording(array $facts): string
    {
        return ($facts['journey'] ?? null) === 'customer_quotation_acceptance'
            ? $this->acceptanceDeclaration()
            : $this->declaration();
    }

    private function declaration(): string
    {
        $wording = config('underwriters.esign_declaration.wording');

        return is_string($wording) ? trim($wording) : '';
    }

    private function acceptanceDeclaration(): string
    {
        $wording = config('underwriters.esign_quotation_acceptance.wording');

        return is_string($wording) && trim($wording) !== ''
            ? trim($wording)
            : 'I would like All Sport Insurance to proceed with arranging insurance on the terms shown. Signing does not put cover in force.';
    }

    private function declarationVersion(): string
    {
        $version = config('underwriters.esign_declaration.version');

        return is_string($version) ? trim($version) : '';
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{declaration: string, declaration_version: string, declaration_hash: string, declaration_approved: bool}
     */
    private function declarationSnapshotFor(array $facts): array
    {
        $acceptance = ($facts['journey'] ?? null) === 'customer_quotation_acceptance';
        $wording = $this->wording($facts);
        $version = $acceptance ? config('underwriters.esign_quotation_acceptance.version') : $this->declarationVersion();

        return [
            'declaration' => $wording,
            'declaration_version' => is_string($version) ? trim($version) : '',
            'declaration_hash' => hash('sha256', $wording),
            'declaration_approved' => $acceptance
                ? config('underwriters.esign_quotation_acceptance.approved') === true
                : (bool) config('underwriters.esign_declaration.approved'),
        ];
    }

    private function mailSendNotice(Quotation $quotation): ?string
    {
        $connection = MicrosoftMailboxConnection::query()->where('brand_id', $quotation->brand_id)->first();

        if (! $connection instanceof MicrosoftMailboxConnection || ! $connection->connected()) {
            return null;
        }

        if ($connection->mailSendGranted()) {
            return null;
        }

        return 'Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.';
    }

    private function moneyAmount(?string $amount): ?string
    {
        $amount = trim((string) $amount);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $amount) !== 1) {
            return null;
        }

        return number_format((float) $amount, 2, '.', '');
    }

    private function coverDate(?string $date, string $timezone): ?string
    {
        $date = trim((string) $date);

        if ($date === '') {
            return null;
        }

        try {
            return Carbon::parse($date, $timezone)->format('j F Y');
        } catch (\Throwable) {
            return null;
        }
    }
}
