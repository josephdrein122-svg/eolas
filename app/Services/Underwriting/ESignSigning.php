<?php

namespace App\Services\Underwriting;

use App\Communications\NullSmsProvider;
use App\Communications\SmsProvider;
use App\Enums\ESignPackStatus;
use App\Models\Document;
use App\Models\ESignAccessToken;
use App\Models\ESignPack;
use App\Models\InsurerQuoteConfirmation;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Documents\SimplePdf;
use App\Services\Sales\CustomerOfferGate;
use GdImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Issues one secure signing link for a pack and records a drawn signature against that version.
 * Opening the link admits the customer to the documents. It is not independent proof of legal identity.
 */
class ESignSigning
{
    public function __construct(
        private SimplePdf $pdf,
        private ActivityRecorder $activity,
        private ESignStaffAlerts $alerts,
        private CustomerOfferGate $offers,
    ) {}

    public function testVerificationAvailable(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public function independentChannelReady(): bool
    {
        return config('underwriters.esign_verification.authorised') === true
            && config('underwriters.esign_verification.channel') === 'sms'
            && ! app(SmsProvider::class) instanceof NullSmsProvider;
    }

    public function customerCanOpen(?ESignAccessToken $token): bool
    {
        if (! $token instanceof ESignAccessToken || ! $token->open()) {
            return false;
        }

        $pack = ESignPack::query()->withoutGlobalScopes()->find($token->esign_pack_id);

        return $pack instanceof ESignPack
            && $pack->status === ESignPackStatus::AwaitingSignature
            && ! $this->superseded($pack);
    }

    public function unavailableReason(?ESignAccessToken $token): string
    {
        if (! $token instanceof ESignAccessToken) {
            return 'closed';
        }

        $pack = ESignPack::query()->withoutGlobalScopes()->find($token->esign_pack_id);

        if ($pack instanceof ESignPack && $this->superseded($pack)) {
            return 'superseded';
        }

        return 'closed';
    }

    /**
     * @return array{url: string, code: string}
     */
    public function issue(ESignPack $pack, User $user): array
    {
        $quotation = $this->quotation($pack);

        if ($quotation instanceof Quotation) {
            $this->offers->assertSettled($quotation);
        }

        $issued = $this->open($pack, $user, 'email_link');
        $this->activity->record(
            $this->quotation($pack),
            'esign_link.issued',
            'A secure signing link was created for '.$pack->reference.'. Nothing was emailed.',
            $pack->customer_id,
            ['esign_pack_id' => $pack->id, 'version' => $pack->version_number],
        );

        return [
            'url' => $issued['url'],
            'code' => $issued['code'],
        ];
    }

    /**
     * @return array{url: string, code: string, channel: string}
     */
    public function open(ESignPack $pack, User $user, string $channel): array
    {
        if ($channel !== 'email_link') {
            throw ValidationException::withMessages([
                'send' => 'The verification channel is not available.',
            ]);
        }

        if (! $this->canIssue($pack)) {
            throw ValidationException::withMessages([
                'link' => 'A signing link can be issued for a complete pack that is still open for signature.',
            ]);
        }

        $plain = Str::random(48);
        $secret = Str::random(32);
        $minutes = max(5, (int) config('underwriters.esign_link_minutes', 10080));

        DB::transaction(function () use ($pack, $user, $plain, $secret, $minutes): void {
            ESignAccessToken::query()
                ->where('esign_pack_id', $pack->id)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            ESignAccessToken::query()->create([
                'brand_id' => $pack->brand_id,
                'esign_pack_id' => $pack->id,
                'token_hash' => hash('sha256', $plain),
                'code_hash' => hash('sha256', $secret),
                'verification_channel' => 'email_link',
                'document_hashes' => $this->hashes($pack),
                'expires_at' => now()->addMinutes($minutes),
                'code_expires_at' => now()->addMinutes($minutes),
                'created_by' => $user->id,
            ]);

            $pack->status = ESignPackStatus::AwaitingSignature;
            $pack->save();
        });

        if (! $this->testVerificationAvailable()) {
            URL::forceScheme('https');
        }

        return [
            'url' => route('esign.review', ['token' => $plain]),
            'code' => '',
            'channel' => 'email_link',
        ];
    }

    public function admit(ESignAccessToken $token, string $ip, string $userAgent): void
    {
        if ($token->verified_at !== null) {
            return;
        }

        $token->forceFill(['verified_at' => now()])->save();
        $pack = ESignPack::query()->withoutGlobalScopes()->find($token->esign_pack_id);

        if (! $pack instanceof ESignPack) {
            return;
        }

        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $this->activity->record(
            $this->quotation($pack),
            'esign_link.opened',
            'The customer opened the secure email signing link for '.$pack->reference.'. Opening the link is not independent proof of the signer\'s legal identity.',
            $pack->customer_id,
            [
                'acceptance_method' => 'secure_email_link',
                'recipient_email' => (string) ($snapshot['recipient_email'] ?? ''),
                'pack_version' => $pack->version_number,
                'esign_pack_id' => $pack->id,
                'ip_hash' => $this->ipHash($ip),
                'user_agent' => Str::limit($userAgent, 300, ''),
            ],
        );
    }

    public function revoke(ESignPack $pack, User $user): void
    {
        if ($pack->status !== ESignPackStatus::AwaitingSignature) {
            throw ValidationException::withMessages([
                'link' => 'Only a pack that is awaiting signature can be revoked.',
            ]);
        }

        DB::transaction(function () use ($pack): void {
            ESignAccessToken::query()
                ->where('esign_pack_id', $pack->id)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $pack->status = ESignPackStatus::Revoked;
            $pack->save();
        });

        $this->activity->record(
            $this->quotation($pack),
            'esign_link.revoked',
            'The signing link for '.$pack->reference.' was revoked.',
            $pack->customer_id,
            ['esign_pack_id' => $pack->id, 'actor_id' => $user->id],
        );
    }

    public function locate(string $plain): ?ESignAccessToken
    {
        $token = ESignAccessToken::query()->where('token_hash', hash('sha256', $plain))->first();

        if (! $token instanceof ESignAccessToken) {
            return null;
        }

        $this->expireIfNeeded($token);
        $token->refresh();

        return $token->open() ? $token : null;
    }

    public function verify(ESignAccessToken $token, string $code, string $ip): bool
    {
        if (! $token->open() || ! $this->customerCanOpen($token)) {
            return false;
        }

        if ($token->code_expires_at !== null && $token->code_expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => 'The verification code has expired. Ask your adviser for a new signing request.',
            ]);
        }

        $normalised = preg_replace('/\D/', '', $code) ?? '';
        $matches = $normalised !== '' && hash_equals($token->code_hash, hash('sha256', $normalised));
        $pack = $this->pack($token);

        if (! $matches) {
            $token->failed_attempts++;

            if ($token->failed_attempts >= 5) {
                $token->revoked_at = now();
                $pack->status = ESignPackStatus::Revoked;
                $pack->save();
            }

            $token->save();
            $this->activity->record(
                $this->quotation($pack),
                'esign_verification.failed',
                'A signing verification attempt failed for '.$pack->reference.'.',
                $pack->customer_id,
                ['esign_pack_id' => $pack->id, 'ip_hash' => $this->ipHash($ip)],
            );

            return false;
        }

        $token->verified_at = now();
        $token->save();
        $this->activity->record(
            $this->quotation($pack),
            'esign_verification.passed',
            $token->verification_channel === 'sms'
                ? 'The SMS verification code was accepted for '.$pack->reference.'.'
                : 'The test verification code was accepted for '.$pack->reference.'.',
            $pack->customer_id,
            ['esign_pack_id' => $pack->id, 'ip_hash' => $this->ipHash($ip)],
        );

        return true;
    }

    /**
     * @param  array<string, bool>  $consent
     */
    public function sign(ESignAccessToken $token, string $name, string $signature, array $consent, string $ip): ESignPack
    {
        $pack = ESignPack::query()->withoutGlobalScopes()->find($token->esign_pack_id);
        $quotation = $pack instanceof ESignPack ? $this->quotation($pack) : null;

        if ($quotation instanceof Quotation) {
            $this->offers->assertSettled($quotation);
        }

        if (! $this->customerCanOpen($token)) {
            throw ValidationException::withMessages([
                'signature' => 'This signing link is not available.',
            ]);
        }

        $image = $this->signatureImage($signature);
        $name = trim($name);

        return DB::transaction(function () use ($token, $name, $image, $consent, $ip): ESignPack {
            $locked = ESignAccessToken::query()->whereKey($token->id)->lockForUpdate()->first();
            $pack = ESignPack::query()->withoutGlobalScopes()->whereKey($token->esign_pack_id)->lockForUpdate()->first();

            if (! $locked instanceof ESignAccessToken || ! $pack instanceof ESignPack || ! $locked->open() || $locked->verified_at === null || $pack->status !== ESignPackStatus::AwaitingSignature || $this->superseded($pack)) {
                throw ValidationException::withMessages([
                    'signature' => 'This signing link is not available.',
                ]);
            }

            $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
            $required = ['reviewed_proposal', 'reviewed_statement', 'declaration_accepted'];

            if (is_array($snapshot['ipids'] ?? null) && $snapshot['ipids'] !== []) {
                $required[] = 'reviewed_ipid';
            }

            foreach ($required as $field) {
                if (($consent[$field] ?? false) !== true) {
                    throw ValidationException::withMessages([
                        'signature' => 'Review each document and accept the declaration before signing.',
                    ]);
                }
            }

            if (! $this->testVerificationAvailable() && ! $this->productionAcceptanceReady($pack)) {
                throw ValidationException::withMessages([
                    'signature' => 'This proposal cannot be accepted. Production acceptance needs an approved declaration, a genuine selected quotation and customer premium, and a genuine IPID.',
                ]);
            }

            $hashes = $this->hashes($pack);

            if ($hashes !== ($locked->document_hashes ?? [])) {
                throw ValidationException::withMessages([
                    'signature' => 'The documents in this pack have changed. Signing has stopped.',
                ]);
            }

            $quotation = $this->quotation($pack);
            $pack->setRelation('quotation', $quotation);
            $signatureDocument = $this->storeFile($pack, 'Signature '.$pack->reference, $image['png'], 'image/png');
            $signed = $this->signedPdf($pack, $name, $image, $hashes);
            $signedDocument = $this->storeFile($pack, 'Signed Insurance Proposal Acceptance', $signed, 'application/pdf');

            $pack->fill([
                'status' => ESignPackStatus::Signed,
                'signed_at' => now(),
                'signatory_name' => $name,
                'signature_document_id' => $signatureDocument->id,
                'signed_document_id' => $signedDocument->id,
                'evidence' => [
                    'signatory_name' => $name,
                    'signed_at' => now()->toIso8601String(),
                    'verification_method' => 'secure_email_link',
                    'acceptance_method' => 'Secure email link',
                    'recipient_email' => (string) ($snapshot['recipient_email'] ?? ''),
                    'pack_version' => $pack->version_number,
                    'verification_note' => ($snapshot['test_delivery'] ?? false) === true
                        ? 'TEST ONLY. The customer opened the secure email link. This is not a genuine acceptance and opening the link is not independent proof of the signer\'s legal identity.'
                        : 'The customer opened the secure email link. Opening the link is not independent proof of the signer\'s legal identity. This is a drawn electronic signature, not a qualified digital signature. Signing does not confirm that cover has been accepted or started.',
                    'declaration' => (string) ($snapshot['declaration'] ?? ''),
                    'declaration_version' => (string) ($snapshot['declaration_version'] ?? ''),
                    'declaration_hash' => (string) ($snapshot['declaration_hash'] ?? ''),
                    'declaration_checkbox' => ($consent['declaration_accepted'] ?? false) === true,
                    'local_test_acceptance' => ! $this->productionAcceptanceReady($pack),
                    'test_delivery' => ($snapshot['test_delivery'] ?? false) === true,
                    'document_hashes' => $hashes,
                    'consent' => $consent,
                    'signature_document_id' => $signatureDocument->id,
                    'signed_document_id' => $signedDocument->id,
                    'ip_hash' => $this->ipHash($ip),
                ],
            ])->save();

            $locked->used_at = now();
            $locked->save();

            return $pack;
        });
    }

    public function correct(ESignAccessToken $token, string $reason, string $ip): ESignPack
    {
        if (! in_array($reason, ['details_incorrect', 'assisted_signature'], true)) {
            throw ValidationException::withMessages([
                'reason' => 'Choose why signing should stop.',
            ]);
        }

        $pack = DB::transaction(function () use ($token, $reason, $ip): ESignPack {
            $locked = ESignAccessToken::query()->whereKey($token->id)->lockForUpdate()->first();
            $pack = ESignPack::query()->withoutGlobalScopes()->whereKey($token->esign_pack_id)->lockForUpdate()->first();

            if (! $locked instanceof ESignAccessToken || ! $pack instanceof ESignPack || ! $locked->open() || $locked->verified_at === null || $pack->status === ESignPackStatus::Signed) {
                throw ValidationException::withMessages([
                    'reason' => 'This signing link is not available.',
                ]);
            }

            $locked->revoked_at = now();
            $locked->save();
            $evidence = is_array($pack->evidence) ? $pack->evidence : [];
            $evidence['correction_ip_hash'] = $this->ipHash($ip);
            $pack->status = ESignPackStatus::NeedsCorrection;
            $pack->correction_reason = $reason;
            $pack->evidence = $evidence;
            $pack->save();

            return $pack;
        });

        $this->alerts->needsCorrection($pack);

        return $pack;
    }

    public function recordCompletion(ESignPack $pack, string $ip): void
    {
        $evidence = is_array($pack->evidence) ? $pack->evidence : [];

        if (! isset($evidence['completion_ip_hash'])) {
            $evidence['completion_ip_hash'] = $this->ipHash($ip);
            $pack->evidence = $evidence;
            $pack->save();
        }

        $this->alerts->completed($pack);
    }

    public function pack(ESignAccessToken $token): ESignPack
    {
        $pack = ESignPack::query()->withoutGlobalScopes()->whereKey($token->esign_pack_id)->first();

        if (! $pack instanceof ESignPack) {
            throw ValidationException::withMessages([
                'link' => 'This signing link is not available.',
            ]);
        }

        $pack->setRelation('quotation', $this->quotation($pack));

        return $pack;
    }

    private function quotation(ESignPack $pack): Quotation
    {
        $quotation = Quotation::query()->withoutGlobalScopes()->with(['brand', 'customer'])->find($pack->quotation_id);

        if (! $quotation instanceof Quotation) {
            throw ValidationException::withMessages([
                'link' => 'This signing link is not available.',
            ]);
        }

        return $quotation;
    }

    public function document(ESignAccessToken $token, string $documentId): Document
    {
        $pack = $this->pack($token);
        $allowed = array_merge(
            $pack->document_ids ?? [],
            array_filter([$pack->signature_document_id, $pack->signed_document_id]),
        );

        if (! in_array($documentId, $allowed, true) || ! $token->open()) {
            throw ValidationException::withMessages([
                'document' => 'This document is not available.',
            ]);
        }

        $document = Document::query()->withoutGlobalScopes()->whereKey($documentId)->where('brand_id', $pack->brand_id)->first();

        if (! $document instanceof Document || $document->disk !== 'local' || str_contains($document->path, '..')) {
            throw ValidationException::withMessages([
                'document' => 'This document is not available.',
            ]);
        }

        return $document;
    }

    public function productionAcceptanceReady(ESignPack $pack): bool
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $facts = is_array($snapshot['facts'] ?? null) ? $snapshot['facts'] : [];
        $ipids = is_array($snapshot['ipids'] ?? null) ? $snapshot['ipids'] : [];
        $genuineIpid = false;

        foreach ($ipids as $ipid) {
            if (is_array($ipid) && ($ipid['sample'] ?? false) !== true && filled($ipid['document_id'] ?? null)) {
                $genuineIpid = true;
            }
        }

        $acceptance = ($facts['journey'] ?? null) === 'customer_quotation_acceptance'
            && ($facts['genuine_offer'] ?? false) === true
            && ($facts['customer_premium_recorded'] ?? false) === true
            && config('underwriters.esign_quotation_acceptance.approved') === true;
        $historic = InsurerQuoteConfirmation::recordedFor($pack, $facts);
        $declarationApproved = $acceptance
            ? config('underwriters.esign_quotation_acceptance.approved') === true
            : config('underwriters.esign_declaration.approved') === true;

        return ($snapshot['test_delivery'] ?? false) !== true
            && $declarationApproved
            && ($snapshot['declaration_approved'] ?? false) === true
            && ($snapshot['complete'] ?? false) === true
            && ($snapshot['sample'] ?? false) !== true
            && ($acceptance || $historic)
            && $genuineIpid
            && filled($snapshot['declaration'] ?? null)
            && filled($snapshot['declaration_hash'] ?? null)
            && filled($snapshot['declaration_version'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function customerReview(ESignPack $pack, string $token): array
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $facts = is_array($snapshot['facts'] ?? null) ? $snapshot['facts'] : [];
        $confirmed = ($facts['confirmed'] ?? false) === true;
        $acceptance = ($facts['journey'] ?? null) === 'customer_quotation_acceptance';
        $firstName = trim((string) ($pack->quotation?->customer?->first_name ?? ''));

        if ($firstName === '') {
            $recorded = trim((string) ($snapshot['customer']['name'] ?? ''));
            $firstName = trim(strtok($recorded, ' ') ?: '');
        }

        return [
            'first_name' => $firstName,
            'quotation_reference' => (string) ($snapshot['quotation_reference'] ?? $pack->quotation?->reference ?? ''),
            'confirmed' => $confirmed,
            'quotation_acceptance' => $acceptance,
            'insurer' => $confirmed || $acceptance ? trim((string) ($facts['insurer'] ?? '')) : '',
            'premium' => $confirmed || ($acceptance && ($facts['customer_premium_recorded'] ?? false) === true) ? trim((string) ($facts['premium'] ?? '')) : '',
            'selected_premium' => $acceptance ? trim((string) ($facts['insurer_premium'] ?? '')) : '',
            'excess' => $acceptance ? trim((string) ($facts['excess'] ?? '')) : '',
            'cover_start' => $acceptance ? trim((string) ($facts['cover_start'] ?? '')) : '',
            'insurer_reference' => $acceptance ? trim((string) ($facts['insurer_reference'] ?? '')) : '',
            'local_test' => ! $this->productionAcceptanceReady($pack),
            'test_delivery' => ($snapshot['test_delivery'] ?? false) === true,
            'declaration' => (string) ($snapshot['declaration'] ?? ''),
            'declaration_version' => (string) ($snapshot['declaration_version'] ?? ''),
            'cards' => $this->reviewCards($pack, $token),
        ];
    }

    private function canIssue(ESignPack $pack): bool
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $open = in_array($pack->status, [
            ESignPackStatus::Draft,
            ESignPackStatus::ReadyForSigning,
            ESignPackStatus::AwaitingSignature,
            ESignPackStatus::Expired,
            ESignPackStatus::Revoked,
        ], true);

        if (! $open || ! filled($snapshot['declaration'] ?? null)) {
            return false;
        }

        $completeGenuine = ($snapshot['complete'] ?? false) === true && ($snapshot['sample'] ?? false) !== true;

        if ($completeGenuine) {
            return true;
        }

        return $this->testVerificationAvailable()
            && ($snapshot['sample'] ?? false) === true
            && $this->hasSavedIpid($snapshot);
    }

    private function superseded(ESignPack $pack): bool
    {
        return ESignPack::query()
            ->withoutGlobalScopes()
            ->where('quotation_id', $pack->quotation_id)
            ->where('version_number', '>', $pack->version_number)
            ->exists();
    }

    private function expireIfNeeded(ESignAccessToken $token): void
    {
        if ($token->used_at !== null || $token->revoked_at !== null || $token->expires_at->isFuture()) {
            return;
        }

        $pack = ESignPack::query()->withoutGlobalScopes()->whereKey($token->esign_pack_id)->first();

        if ($pack instanceof ESignPack && $pack->status === ESignPackStatus::AwaitingSignature) {
            $pack->status = ESignPackStatus::Expired;
            $pack->save();
        }
    }

    /**
     * @return array<string, string>
     */
    private function hashes(ESignPack $pack): array
    {
        $hashes = [];

        foreach ($pack->document_ids ?? [] as $id) {
            $document = Document::query()->withoutGlobalScopes()->whereKey($id)->first();

            if (! $document instanceof Document || ! Storage::disk($document->disk)->exists($document->path)) {
                throw ValidationException::withMessages([
                    'link' => 'A document in this pack is missing. Signing has stopped.',
                ]);
            }

            $hashes[$id] = hash('sha256', (string) Storage::disk($document->disk)->get($document->path));
        }

        return $hashes;
    }

    /**
     * @return array{png: string, width: int, height: int, rgb: string}
     */
    private function signatureImage(string $payload): array
    {
        $encoded = trim($payload);
        $encoded = preg_replace('#^data:image/png;base64,#', '', $encoded) ?? '';
        $binary = base64_decode($encoded, true);

        if (! is_string($binary) || strlen($binary) < 40 || strlen($binary) > 350000 || ! str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            throw ValidationException::withMessages([
                'signature' => 'Draw a signature in the box before submitting.',
            ]);
        }

        $image = @imagecreatefromstring($binary);

        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages([
                'signature' => 'Draw a signature in the box before submitting.',
            ]);
        }

        $width = imagesx($image);
        $height = imagesy($image);

        if ($width < 20 || $height < 10 || $width > 2400 || $height > 1200) {
            imagedestroy($image);

            throw ValidationException::withMessages([
                'signature' => 'Draw a signature in the box before submitting.',
            ]);
        }

        $rgb = '';
        $ink = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                $red = ($colour >> 16) & 255;
                $green = ($colour >> 8) & 255;
                $blue = $colour & 255;
                $rgb .= chr($red).chr($green).chr($blue);

                if ($red < 240 || $green < 240 || $blue < 240) {
                    $ink++;
                }
            }
        }

        imagedestroy($image);

        if ($ink < 15) {
            throw ValidationException::withMessages([
                'signature' => 'The signature box is empty. Draw a signature before submitting.',
            ]);
        }

        return ['png' => $binary, 'width' => $width, 'height' => $height, 'rgb' => $rgb];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function hasSavedIpid(array $snapshot): bool
    {
        $ipids = is_array($snapshot['ipids'] ?? null) ? $snapshot['ipids'] : [];

        foreach ($ipids as $ipid) {
            if (is_array($ipid) && filled($ipid['document_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{kind: string, title: string, note: string, placeholder: bool, view: string, download: string}>
     */
    private function reviewCards(ESignPack $pack, string $token): array
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $documents = Document::query()
            ->withoutGlobalScopes()
            ->whereIn('id', $pack->document_ids ?? [])
            ->get()
            ->keyBy('id');
        $ipidMeta = collect(is_array($snapshot['ipids'] ?? null) ? $snapshot['ipids'] : [])
            ->filter(fn (mixed $row): bool => is_array($row) && is_string($row['document_id'] ?? null))
            ->keyBy('document_id');
        $proposal = null;
        $statement = null;
        $ipids = [];

        foreach ($pack->document_ids ?? [] as $id) {
            $document = $documents->get($id);

            if (! $document instanceof Document) {
                continue;
            }

            if ($ipidMeta->has($id)) {
                $meta = $ipidMeta->get($id);
                $ipids[] = [$document, is_array($meta) ? $meta : []];

                continue;
            }

            if ($statement === null && str_starts_with($document->name, 'Statement of Fact')) {
                $statement = $document;

                continue;
            }

            if ($proposal === null) {
                $proposal = $document;

                continue;
            }

            if ($statement === null) {
                $statement = $document;
            }
        }

        $cards = [];

        if ($proposal instanceof Document) {
            $cards[] = $this->card('proposal', 'Quotation Proposal', $proposal, $token, false, '');
        }

        if ($statement instanceof Document) {
            $cards[] = $this->card('statement', 'Statement of Fact', $statement, $token, false, '');
        }

        foreach ($ipids as [$document, $meta]) {
            $placeholder = ($meta['sample'] ?? false) === true;
            $name = trim((string) ($meta['name'] ?? ''));
            $version = trim((string) ($meta['version'] ?? ''));
            $note = $placeholder
                ? ($name === 'Test IPID'
                    ? 'Test IPID. This is a placeholder for development and is not used for a production customer.'
                    : 'This file is a local sample and is not a customer IPID.')
                : trim($name.($version !== '' ? ' · version '.$version : ''));
            $cards[] = $this->card('ipid', 'IPID', $document, $token, $placeholder, $note);
        }

        return $cards;
    }

    /**
     * @return array{kind: string, title: string, note: string, placeholder: bool, view: string, download: string}
     */
    private function card(string $kind, string $title, Document $document, string $token, bool $placeholder, string $note): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'note' => $note,
            'placeholder' => $placeholder,
            'view' => route('esign.document', ['token' => $token, 'document' => $document->id, 'view' => 1]),
            'download' => route('esign.document', ['token' => $token, 'document' => $document->id]),
        ];
    }

    /**
     * @param  array{png: string, width: int, height: int, rgb: string}  $image
     * @param  array<string, string>  $hashes
     */
    private function signedPdf(ESignPack $pack, string $name, array $image, array $hashes): string
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $facts = is_array($snapshot['facts'] ?? null) ? $snapshot['facts'] : [];
        $signedAt = now()->timezone((string) config('eolas.display_timezone', 'Europe/London'))->format('d F Y H:i');
        $documents = Document::query()->withoutGlobalScopes()->whereIn('id', array_keys($hashes))->get()->keyBy('id');
        $testDelivery = ($snapshot['test_delivery'] ?? false) === true;
        $lines = [
            $testDelivery ? 'TEST ONLY — Signed Insurance Proposal Acceptance' : 'Signed Insurance Proposal Acceptance',
        ];

        if ($testDelivery) {
            $lines[] = 'TEST ONLY. This is not a genuine insurer document and it is not customer acceptance.';
        }

        $lines = array_merge($lines, [
            'Customer: '.(string) ($snapshot['customer']['name'] ?? $name),
            'Quotation reference: '.(string) ($snapshot['quotation_reference'] ?? $pack->quotation?->reference ?? ''),
            'Pack reference: '.$pack->reference,
            'Pack version: '.(string) $pack->version_number,
        ]);

        if (($facts['journey'] ?? null) === 'customer_quotation_acceptance') {
            $lines[] = 'Insurer: '.(string) ($facts['insurer'] ?? '');
            $lines[] = 'Insurer premium: GBP '.(string) ($facts['insurer_premium'] ?? '');
            $lines[] = ($facts['customer_premium_recorded'] ?? false) === true
                ? 'Premium offered to the customer: '.(string) ($facts['premium'] ?? '')
                : 'Customer premium: not recorded';
            $lines[] = 'Signing accepts the quotation. It does not put cover in force.';
        } elseif (($facts['confirmed'] ?? false) === true) {
            $lines[] = 'Insurer: '.(string) ($facts['insurer'] ?? '');
            $lines[] = 'Agreed premium: '.(string) ($facts['premium'] ?? '');
        } else {
            $lines[] = 'Insurer and premium are not confirmed.';
        }

        $lines[] = 'Declaration version: '.((string) ($snapshot['declaration_version'] ?? '') !== '' ? $snapshot['declaration_version'] : 'unversioned');
        $lines[] = 'Declaration hash: '.(string) ($snapshot['declaration_hash'] ?? '');
        $lines[] = 'Declaration:';

        foreach (preg_split("/\n{2,}/", (string) ($snapshot['declaration'] ?? '')) ?: [] as $paragraph) {
            $paragraph = trim((string) $paragraph);

            if ($paragraph !== '') {
                $lines[] = $paragraph;
            }
        }

        $lines[] = 'Declaration checkbox: ticked.';
        $lines[] = 'Signatory: '.$name;
        $lines[] = 'Date and time signed: '.$signedAt;

        foreach ($hashes as $id => $hash) {
            $document = $documents->get($id);
            $label = $document instanceof Document ? $document->name : $id;
            $lines[] = 'Document hash '.$label.': '.$hash;
        }

        if (! $this->productionAcceptanceReady($pack)) {
            $lines[] = 'This record is a local test. It is not an authorisation to arrange a policy.';
        }

        $lines[] = 'Policy cover is not automatically activated. Cover starts only when All Sport Insurance confirms that the policy has been arranged.';
        $lines[] = 'This is a drawn electronic signature. It is not a qualified digital signature.';

        return $this->pdf->render(
            (string) ($pack->quotation?->brand?->name ?? 'All Sport Insurance'),
            $lines,
            (string) ($pack->quotation?->brand?->primary_colour ?: '#1F4B5A'),
            'Private signed document',
            ['width' => $image['width'], 'height' => $image['height'], 'rgb' => $image['rgb']],
        );
    }

    private function storeFile(ESignPack $pack, string $name, string $bytes, string $mime): Document
    {
        $path = 'documents/'.$pack->brand_id.'/'.Str::ulid().($mime === 'image/png' ? '.png' : '.pdf');
        Storage::disk('local')->put($path, $bytes);

        return Document::query()->create([
            'brand_id' => $pack->brand_id,
            'customer_id' => $pack->customer_id,
            'quotation_id' => $pack->quotation_id,
            'uploaded_by' => $pack->created_by,
            'name' => $name,
            'disk' => 'local',
            'path' => $path,
            'mime' => $mime,
            'size' => strlen($bytes),
        ]);
    }

    private function ipHash(string $ip): string
    {
        return hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
