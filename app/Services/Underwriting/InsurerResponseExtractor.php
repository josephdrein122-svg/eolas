<?php

namespace App\Services\Underwriting;

use App\Enums\InsurerExtractionStatus;
use App\Models\AssistantKnowledge;
use App\Models\Document;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Ai\AiChatClient;
use App\Services\Ai\AiTransmissionPolicy;
use App\Services\EmailIntelligence\PdfTextExtractor;
use App\Support\MotorCoverType;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class InsurerResponseExtractor
{
    /**
     * Fields an administrator can see before approving this category.
     *
     * @var array<string, string>
     */
    public const FIELDS = [
        'subject' => 'The reply subject after the Eòlas quotation reference is removed.',
        'commercial_terms' => 'Premiums, excesses, IPT, fees, cover, conditions, exclusions and the insurer reference. Names, email addresses, telephone numbers and postcodes are removed.',
        'attachment_text' => 'Text read from a downloaded PDF, Word or plain-text attachment. An image is not read.',
    ];

    public function __construct(
        private AiChatClient $client,
        private AiTransmissionPolicy $transmission,
        private PdfTextExtractor $pdfs,
    ) {}

    /**
     * @return array{extraction: ?InsurerResponseExtraction, note: ?string}
     */
    public function prepare(MailboxMessage $message, User $user): array
    {
        $existing = InsurerResponseExtraction::query()->where('mailbox_message_id', $message->id)->first();

        if ($existing instanceof InsurerResponseExtraction) {
            return ['extraction' => $existing, 'note' => null];
        }

        return $this->read($message, $user);
    }

    /**
     * Read a pending reply again. A decided reading is left as it is.
     *
     * @return array{extraction: ?InsurerResponseExtraction, note: ?string}
     */
    public function reread(MailboxMessage $message, User $user): array
    {
        $existing = InsurerResponseExtraction::query()->where('mailbox_message_id', $message->id)->first();

        if ($existing instanceof InsurerResponseExtraction && $existing->status !== InsurerExtractionStatus::PendingReview) {
            return ['extraction' => $existing, 'note' => 'This reading has already been decided. It was not read again.'];
        }

        $existing?->delete();

        return $this->read($message, $user);
    }

    /**
     * @return array{extraction: ?InsurerResponseExtraction, note: ?string}
     */
    private function read(MailboxMessage $message, User $user): array
    {
        if (! in_array($message->match_status, ['linked', 'manual'], true) || $message->quotation_id === null) {
            return ['extraction' => null, 'note' => 'Link this email to a quotation before reading it.'];
        }

        if (! $this->transmission->mayExtractInsurerResponse()) {
            return ['extraction' => null, 'note' => $this->transmission->extractionRequirement()];
        }

        $message->loadMissing(['attachments.document', 'quotation.customer', 'quotation.brand', 'underwriterSubmission.organisation']);
        $quotation = $message->quotation;

        if (! $quotation instanceof Quotation || $quotation->brand?->code !== 'HBR') {
            return ['extraction' => null, 'note' => 'This email is not filed on an All Sport quotation.'];
        }

        $unverifiedSender = ! $message->senderIsVerified();
        $source = trim((string) $message->subject."\n".(string) $message->body_text."\n".($unverifiedSender ? '' : $this->attachmentText($message)));
        $insurer = trim((string) $message->underwriterSubmission?->organisation?->name);
        $result = $this->client->complete(
            $user,
            'insurer_response_extraction',
            $this->instructions($quotation),
            $this->packet($this->redact($source, $quotation)),
        );

        if (! $result['ok'] || ! is_string($result['text'])) {
            return ['extraction' => null, 'note' => 'The model reply could not be read. No quotation figures were saved.'];
        }

        $decoded = $this->jsonObject($result['text']);

        if ($decoded === null) {
            return ['extraction' => null, 'note' => 'The model reply could not be read. No quotation figures were saved.'];
        }

        $reading = $this->reading($decoded, $source, $quotation, $insurer);
        $unverified = ! $message->senderIsVerified();

        if ($unverified) {
            $reading['warnings'][] = 'Sender not recognised. This reading does not confirm the insurer.';
        }

        $extraction = InsurerResponseExtraction::query()->create([
            'brand_id' => $message->brand_id,
            'mailbox_message_id' => $message->id,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $message->underwriter_submission_id,
            'status' => InsurerExtractionStatus::PendingReview,
            'unverified_sender' => $unverified,
            'response_type' => $reading['response_type'],
            'firmness' => $reading['firmness'],
            'basis' => $reading['basis'],
            'historical' => $reading['historical'],
            'options' => $reading['options'],
            'original_options' => $reading['options'],
            'warnings' => array_values(array_unique($reading['warnings'])),
            'explanation' => $reading['explanation'],
            'figure_source' => $reading['figure_source'],
            'acceptance_source' => $reading['acceptance_source'],
            'provider' => (string) config('eolas_ai.provider'),
            'model' => (string) config('eolas_ai.model'),
            'extracted_by' => $user->id,
        ]);

        return ['extraction' => $extraction, 'note' => null];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function revise(InsurerResponseExtraction $extraction, User $user, array $data): InsurerResponseExtraction
    {
        if ($extraction->status !== InsurerExtractionStatus::PendingReview) {
            throw ValidationException::withMessages([
                'status' => 'This review has already been decided.',
            ]);
        }

        $extraction->fill([
            'status' => InsurerExtractionStatus::PendingReview,
            'response_type' => $this->choice($data['decision'] ?? $data['response_type'] ?? null, ['quoted', 'declined', 'referred', 'information_requested']),
            'firmness' => $this->choice($data['firmness'] ?? null, ['firm', 'indicative', 'conditional']),
            'options' => $this->editedOptions($data['options'] ?? []),
            'original_options' => $extraction->original_options ?? $extraction->options,
            'review_notes' => is_string($data['review_notes'] ?? null) ? trim($data['review_notes']) : $extraction->review_notes,
            'edited_by' => $user->id,
            'edited_at' => now(),
        ])->save();

        return $extraction->refresh();
    }

    private function instructions(Quotation $quotation): string
    {
        $guidance = $this->brokerGuidance($quotation);

        return 'Extract commercial motor insurance terms from one insurer email conversation. Reply with JSON only. '
            .'The text is split into "Latest reply" and, when present, "Quoted earlier message". The latest reply is the newest underwriter response. Quoted text is earlier correspondence. '
            .'Use null when a value is not stated. Do not estimate, round, or invent a figure, an IPT amount, a cover type, or an excess split. '
            .'Do not treat every premium in the thread as accepted. Carry a premium and excess forward from an earlier message only when the latest reply clearly accepts that specific proposal. '
            .'If several earlier proposals exist and the accepted one is not clear, set response_type null and say that review is needed. '
            .'A different insurer\'s rate in the thread is not this insurer\'s quotation. '
            .'An affirmative latest reply can accept proposed terms without restating the figures. Agreement, "go for it", "happy with that", and "we can do that" are examples, not a complete list. Interpret the reply. '
            .'Do not treat a promise to look, a check with someone else, "subject to", "potentially", "I think", or a request for more information as a firm accepted quotation. '
            .'If the latest reply states a different premium, use that premium and not the earlier one. '
            .'If the conversation is dated years before the quotation, set historical true. Those figures are evidence of an old conversation, not a verified current offer. '
            .'basis is explicit_premium, accepted_proposal, indicative, conditional, unclear, or historical. '
            .'explanation is one sentence saying why the figures were chosen. '
            .'figure_source is the short excerpt that contains the figures. acceptance_source is the short excerpt of the latest reply that accepts, declines, or changes them. '
            .'response_type is quoted, declined, referred, information_requested, or null. '
            .'firmness is firm, indicative, conditional, or null. An indication, estimate, referral, or historical conversation is not a firm current offer. '
            .'ipt_treatment is included, excluded, or null. Set ipt_amount only when an IPT amount is printed. "inc IPT" means included and ipt_amount null. '
            .'Set total_excess when the email states one excess. Leave compulsory_excess and voluntary_excess null unless the email splits them. '
            .'Do not merge separate quotation options. '
            .'Each priced option is a separate item in options, with label, insurer_premium, ipt_treatment, ipt_amount, ipt_basis, insurer_fee, annual_total, compulsory_excess, voluntary_excess, total_excess, cover_type, insurer_reference, conditions, exclusions, valid_until, and requirements.'
            .($guidance !== '' ? "\n\nBroker guidance already approved for this broker. Use it to interpret similar replies. Do not copy a price from the guidance into a different email.\n".$guidance : '');
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array{response_type: ?string, firmness: ?string, basis: ?string, historical: bool, options: list<array<string, ?string>>, warnings: list<string>, explanation: ?string, figure_source: ?string, acceptance_source: ?string}
     */
    private function reading(array $decoded, string $source, Quotation $quotation, string $insurer): array
    {
        $warnings = [];
        $response = $this->choice($decoded['response_type'] ?? null, ['quoted', 'declined', 'referred', 'information_requested']);
        $response = $this->supportedResponse($response, $source, $warnings);
        $options = $this->options(is_array($decoded['options'] ?? null) ? $decoded['options'] : [], $source, $response, $warnings);
        $context = $this->contextualise($response, $options, $decoded, $source, $quotation, $insurer, $warnings);
        $firmness = $this->firmness($this->choice($decoded['firmness'] ?? null, ['firm', 'indicative', 'conditional']), $context['response'], $context['latest'], $context['options'], $warnings);

        if ($context['historical']) {
            $firmness = null;
            $warnings[] = 'Historical conversation — Not a verified current insurer offer';
        }

        $this->warnAboutExtraPremiums($source, $context['options'], $warnings);

        return [
            'response_type' => $context['response'],
            'firmness' => $firmness,
            'basis' => $context['basis'],
            'historical' => $context['historical'],
            'options' => $context['options'],
            'warnings' => $warnings,
            'explanation' => $context['explanation'],
            'figure_source' => $context['figure_source'],
            'acceptance_source' => $context['acceptance_source'],
        ];
    }

    /**
     * @param  list<string>  $warnings
     */
    private function supportedResponse(?string $response, string $source, array &$warnings): ?string
    {
        $text = strtolower($source);
        $supported = match ($response) {
            'declined' => preg_match('/\b(declin\w*|unable to quote|not quoted|cannot quote|not at that price)\b/', $text) === 1,
            'referred' => preg_match('/\b(referr\w*|referred)\b/', $text) === 1,
            'information_requested' => preg_match('/\b(more information|further information|please provide|outstanding)\b/', $text) === 1,
            'quoted' => preg_match('/\b(quote|quoted|quotation|premium|offer)\b/', $text) === 1
                || preg_match('/£\s*[\d,]+/', $source) === 1,
            default => false,
        };

        if ($response !== null && ! $supported) {
            $warnings[] = 'The response type was not kept because the email does not state it.';

            return null;
        }

        return $response;
    }

    /**
     * @param  list<mixed>  $options
     * @param  list<string>  $warnings
     * @return list<array<string, ?string>>
     */
    private function options(array $options, string $source, ?string $response, array &$warnings): array
    {
        $prepared = [];

        foreach (array_slice($options, 0, 6) as $option) {
            if (! is_array($option)) {
                continue;
            }

            $row = $this->option($option, $source, $response, $warnings);

            if ($response === 'declined') {
                foreach (['insurer_premium', 'ipt_amount', 'insurer_fee', 'annual_total', 'compulsory_excess', 'voluntary_excess', 'total_excess'] as $field) {
                    if ($row[$field] !== null) {
                        $row[$field] = null;
                        $warnings[] = 'A decline included a price, so the price was not saved as an offer.';
                    }
                }
            }

            if ($this->optionHasContent($row)) {
                $prepared[] = $row;
            }
        }

        if ($response === 'quoted' && $prepared === []) {
            $warnings[] = 'No stated premium was found, so this was not saved as a quotation.';
        }

        return $prepared;
    }

    /**
     * @param  array<string, mixed>  $option
     * @param  list<string>  $warnings
     * @return array<string, ?string>
     */
    private function option(array $option, string $source, ?string $response, array &$warnings): array
    {
        $premium = $this->money($option['insurer_premium'] ?? null, $source, 'An insurer premium was not kept because it is not printed in the email.', $warnings);
        $treatment = $this->choice($option['ipt_treatment'] ?? null, ['included', 'excluded']);
        $basis = $this->choice($option['ipt_basis'] ?? null, ['stated', 'calculated']);
        $ipt = $this->ipt($option['ipt_amount'] ?? null, $basis, $treatment, $premium, $source, $warnings);

        $row = [
            'label' => $this->text($option['label'] ?? null, $source, 'An option label was not kept because it is not in the email.', $warnings),
            'insurer_premium' => $premium,
            'ipt_treatment' => $treatment !== null && ($premium !== null || $ipt['amount'] !== null) ? $treatment : null,
            'ipt_amount' => $ipt['amount'],
            'ipt_basis' => $ipt['basis'],
            'insurer_fee' => $this->money($option['insurer_fee'] ?? null, $source, 'An insurer fee was not kept because it is not printed in the email.', $warnings),
            'annual_total' => $this->money($option['annual_total'] ?? null, $source, 'An annual total was not kept because it is not printed in the email.', $warnings),
            'compulsory_excess' => $this->money($option['compulsory_excess'] ?? null, $source, 'A compulsory excess was not kept because it is not printed in the email.', $warnings),
            'voluntary_excess' => $this->money($option['voluntary_excess'] ?? null, $source, 'A voluntary excess was not kept because it is not printed in the email.', $warnings),
            'total_excess' => $this->money($option['total_excess'] ?? null, $source, 'A total excess was not kept because it is not printed in the email.', $warnings),
            'cover_type' => $this->cover($option['cover_type'] ?? null, $source),
            'insurer_reference' => $this->reference($option['insurer_reference'] ?? null, $source),
            'conditions' => $this->text($option['conditions'] ?? null, $source, 'A condition was not kept because it is not in the email.', $warnings),
            'exclusions' => $this->text($option['exclusions'] ?? null, $source, 'An exclusion was not kept because it is not in the email.', $warnings),
            'valid_until' => $this->date($option['valid_until'] ?? null, $source),
            'requirements' => $this->text($option['requirements'] ?? null, $source, 'An underwriting requirement was not kept because it is not in the email.', $warnings),
        ];

        if ($response === 'quoted') {
            foreach ([
                'insurer_premium' => 'Insurer premium',
                'ipt_amount' => 'IPT amount',
                'insurer_fee' => 'Insurer fee',
                'annual_total' => 'Annual total',
                'compulsory_excess' => 'Compulsory excess',
                'voluntary_excess' => 'Voluntary excess',
                'total_excess' => 'Total excess',
            ] as $field => $label) {
                if ($row[$field] === null && trim((string) ($option[$field] ?? '')) === '') {
                    $warnings[] = $label.' was not stated.';
                }
            }
        }

        return $row;
    }

    /**
     * Keep a quoted price only when the latest reply states it, or clearly accepts one earlier proposal.
     *
     * @param  list<array<string, ?string>>  $options
     * @param  array<string, mixed>  $decoded
     * @param  list<string>  $warnings
     * @return array{response: ?string, options: list<array<string, ?string>>, basis: ?string, historical: bool, explanation: ?string, figure_source: ?string, acceptance_source: ?string, latest: string}
     */
    private function contextualise(?string $response, array $options, array $decoded, string $source, Quotation $quotation, string $insurer, array &$warnings): array
    {
        $conversation = $this->conversation($source);
        $basis = $this->choice($decoded['basis'] ?? null, ['explicit_premium', 'accepted_proposal', 'indicative', 'conditional', 'unclear', 'historical']);
        $figure = $this->excerpt($decoded['figure_source'] ?? null, $source);
        $acceptance = $this->excerpt($decoded['acceptance_source'] ?? null, $conversation['latest']);
        $premium = $this->pricedAmount($options, 'insurer_premium');
        $excess = $this->pricedAmount($options, 'total_excess') ?? $this->pricedAmount($options, 'compulsory_excess');
        $quotedThread = $conversation['quoted'] !== '' || $this->forwardedRequest($source);
        $latestAmounts = $this->proposalPremiums($conversation['latest']);
        $carry = $basis === 'accepted_proposal' && $figure !== null && $acceptance !== null && $premium !== null && $this->appears($premium, $figure);

        if ($basis === 'explicit_premium' && $premium !== null && ! in_array($premium, $latestAmounts, true)) {
            $basis = $carry ? 'accepted_proposal' : null;
        }

        if ($carry && count($this->proposalPremiums($figure)) > 1) {
            $carry = false;
            $warnings[] = 'More than one earlier premium is printed. The accepted proposal was not identified.';
        }

        if ($carry && $excess !== null && ! $this->appears($excess, $figure)) {
            $excess = null;
        }

        if ($carry && $this->unrelatedRate($figure, $premium)) {
            $carry = false;
            $warnings[] = 'An unrelated historical rate was not used as this insurer\'s quotation.';
        }

        if ($premium !== null && $latestAmounts !== [] && ! in_array($premium, $latestAmounts, true)) {
            $carry = false;
            $warnings[] = 'The latest reply changes the premium, so the earlier figure was not kept.';
        } elseif ($premium !== null && in_array($premium, $latestAmounts, true)) {
            $basis = 'explicit_premium';
            $carry = true;
            $figure ??= $conversation['latest'];
        }

        $keep = ($basis === 'explicit_premium' && $premium !== null && in_array($premium, $latestAmounts, true)) || $carry;

        if ($quotedThread && $response === 'quoted' && ! $keep) {
            $options = $this->withoutPrices($options);
            $response = null;
            $warnings[] = 'No firm offer was extracted. A historical or broker-requested price was not saved as an insurer quotation.';
        }

        if ($keep) {
            $options = array_map(fn (array $option): array => $this->statedTerms($option, $figure ?: $source), $options);
            $premium = $this->pricedAmount($options, 'insurer_premium');
            $excess = $this->pricedAmount($options, 'total_excess');
        }

        $portion = $this->portionContaining($conversation['latest'], $conversation['quoted'], (string) $figure);
        $historical = $response === 'quoted' && $keep && $this->datedBeforeQuotation($portion !== '' ? $portion : $source, $quotation);
        $explanation = $keep || $response !== null
            ? $this->explanation(trim((string) ($decoded['explanation'] ?? '')), $source, $premium, $excess, $insurer, $basis)
            : null;

        return [
            'response' => $response,
            'options' => $options,
            'basis' => $keep ? $basis : null,
            'historical' => $historical,
            'explanation' => $explanation,
            'figure_source' => $keep ? $figure : null,
            'acceptance_source' => $keep ? $acceptance : null,
            'latest' => $conversation['latest'],
        ];
    }

    /**
     * @return array{latest: string, quoted: string}
     */
    private function conversation(string $source): array
    {
        $source = str_replace("\r\n", "\n", $source);
        $parts = preg_split('/\n(?=From:\s|Sent:\s|_{5,}|-{5,}|On .{8,120} wrote:)/i', $source, 2) ?: [$source];
        $latest = trim((string) ($parts[0] ?? $source));
        $quoted = trim((string) ($parts[1] ?? ''));

        if ($latest === '') {
            return ['latest' => trim($source), 'quoted' => ''];
        }

        return ['latest' => $latest, 'quoted' => $quoted];
    }

    private function packet(string $redacted): string
    {
        $conversation = $this->conversation($redacted);

        if ($conversation['quoted'] === '') {
            return "Latest reply:\n".$conversation['latest'];
        }

        return "Latest reply:\n".$conversation['latest']."\n\nQuoted earlier message:\n".$conversation['quoted'];
    }

    private function brokerGuidance(Quotation $quotation): string
    {
        $today = now()->toDateString();
        $articles = AssistantKnowledge::withoutGlobalScopes()
            ->where('brand_id', $quotation->brand_id)
            ->where('assistant_key', 'insurer_response')
            ->where('status', 'published')
            ->where(function ($query) use ($today): void {
                $query->whereNull('effective_from')->orWhere('effective_from', '<=', $today);
            })
            ->where(function ($query) use ($today): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', $today);
            })
            ->orderBy('title')
            ->limit(6)
            ->get();
        $lines = [];

        foreach ($articles as $article) {
            $text = trim($article->title."\n".$article->body);

            if ($text === '' || self::containsPersonalData($text)) {
                continue;
            }

            $lines[] = $text;
        }

        return implode("\n\n", $lines);
    }

    public static function containsPersonalData(string $text): bool
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1
            || preg_match('/\b(?:\+44|0)\d[\d\s]{8,14}\b/', $text) === 1
            || preg_match('/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i', $text) === 1
            || preg_match('/\bQTE-[A-Z]+-\d+\b/', $text) === 1;
    }

    private function forwardedRequest(string $source): bool
    {
        $text = strtolower($source);

        if (preg_match('/would you be happy with|direct rate is/', $text) === 1) {
            return true;
        }

        return preg_match('/\bfrom:\b/', $text) === 1
            && preg_match('/\bsent:\b/', $text) === 1
            && preg_match('/\b20(0\d|1[0-6])\b/', $text) === 1;
    }

    private function excerpt(mixed $value, string $source): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || mb_strlen($value) < 4 || mb_stripos($source, $value) === false) {
            return null;
        }

        return mb_substr($value, 0, 400);
    }

    /**
     * @param  list<array<string, ?string>>  $options
     */
    private function pricedAmount(array $options, string $field): ?string
    {
        foreach ($options as $option) {
            if (filled($option[$field] ?? null)) {
                return (string) $option[$field];
            }
        }

        return null;
    }

    /**
     * Premiums in the text. An amount described as an excess is not a competing premium.
     *
     * @return list<string>
     */
    private function proposalPremiums(string $text): array
    {
        preg_match_all('/£\s*[\d,]+(?:\.\d{2})?/', $text, $matches, PREG_OFFSET_CAPTURE);
        $amounts = [];
        $unused = [];

        foreach ($matches[0] as $match) {
            $token = $match[0];
            $offset = $match[1];
            $around = substr($text, max(0, $offset - 16), strlen($token) + 28);

            if (preg_match('/excess|\bxs\b/i', $around) === 1) {
                continue;
            }

            $amount = $this->money($token, $text, '', $unused);

            if ($amount !== null) {
                $amounts[$amount] = true;
            }
        }

        return array_keys($amounts);
    }

    private function unrelatedRate(string $figure, string $amount): bool
    {
        if (! $this->appears($amount, $figure)) {
            return false;
        }

        $lower = strtolower($figure);
        $proposal = preg_match('/would you be happy|happy with|proposed|can you do|our price/', $lower) === 1;
        $other = preg_match('/direct rate|\baviva\b/', $lower) === 1;

        return $other && ! $proposal;
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @return list<array<string, ?string>>
     */
    private function withoutPrices(array $options): array
    {
        $stripped = [];

        foreach ($options as $option) {
            foreach (['insurer_premium', 'ipt_amount', 'insurer_fee', 'annual_total', 'compulsory_excess', 'voluntary_excess', 'total_excess', 'ipt_treatment', 'ipt_basis'] as $field) {
                $option[$field] = null;
            }

            if ($this->optionHasContent($option)) {
                $stripped[] = $option;
            }
        }

        return $stripped;
    }

    /**
     * @param  array<string, ?string>  $option
     * @return array<string, ?string>
     */
    private function statedTerms(array $option, string $evidence): array
    {
        $lower = strtolower($evidence);
        $compulsory = $option['compulsory_excess'];
        $voluntary = $option['voluntary_excess'];

        if (! str_contains($lower, 'compulsory')) {
            $option['compulsory_excess'] = null;
        }

        if (! str_contains($lower, 'voluntary')) {
            $option['voluntary_excess'] = null;
        }

        if ($option['total_excess'] === null && preg_match('/\b(excess|xs)\b/', $lower) === 1) {
            $option['total_excess'] = $compulsory ?? $voluntary;
        }

        $included = preg_match('/\b(including ipt|inc ipt|ipt included)\b/', $lower) === 1
            || (preg_match('/\bipt\b/', $lower) === 1 && preg_match('/\bincluded\b/', $lower) === 1);

        if ($included) {
            $option['ipt_treatment'] = 'included';

            if ($option['ipt_amount'] !== null && ! $this->appears((string) $option['ipt_amount'], $evidence)) {
                $option['ipt_amount'] = null;
                $option['ipt_basis'] = null;
            }
        } elseif ($option['ipt_treatment'] === 'included') {
            $option['ipt_treatment'] = null;
        }

        return $option;
    }

    private function portionContaining(string $latest, string $quoted, string $excerpt): string
    {
        if ($excerpt !== '' && $quoted !== '' && mb_stripos($quoted, $excerpt) !== false && mb_stripos($latest, $excerpt) === false) {
            return $quoted;
        }

        return $latest;
    }

    private function datedBeforeQuotation(string $text, Quotation $quotation): bool
    {
        $year = (int) ($quotation->created_at?->format('Y') ?: now()->format('Y'));

        if (preg_match_all('/\b(19\d{2}|20\d{2})\b/', $text, $matches) < 1) {
            return false;
        }

        foreach ($matches[1] as $found) {
            if ((int) $found <= $year - 2) {
                return true;
            }
        }

        return false;
    }

    private function explanation(string $given, string $source, ?string $premium, ?string $excess, string $insurer, ?string $basis): ?string
    {
        if ($given !== '' && ! $this->introducesAmount($given, $source)) {
            return mb_substr($given, 0, 500);
        }

        if ($basis === 'accepted_proposal' && $premium !== null) {
            $who = $insurer !== '' ? $insurer : 'The underwriter';
            $ipt = preg_match('/\bipt\b/i', $source) === 1 ? ' including IPT' : '';
            $excessText = $excess !== null ? ' and £'.number_format((float) $excess, 2).' excess' : '';

            return $who.' appears to have agreed to the broker\'s proposed £'.number_format((float) $premium, 2).' premium'.$ipt.$excessText.'.';
        }

        if ($basis === 'explicit_premium' && $premium !== null) {
            return 'The latest reply states the premium.';
        }

        return null;
    }

    private function introducesAmount(string $text, string $source): bool
    {
        preg_match_all('/£\s*[\d,]+(?:\.\d{2})?/', $text, $matches);
        $unused = [];

        foreach ($matches[0] as $match) {
            $amount = $this->money($match, $text, '', $unused);

            if ($amount !== null && ! $this->appears($amount, $source)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @param  list<string>  $warnings
     */
    private function firmness(?string $firmness, ?string $response, string $source, array $options, array &$warnings): ?string
    {
        if ($response === 'declined' || $response === 'information_requested') {
            return null;
        }

        $text = strtolower($source);
        $indicative = preg_match('/\b(indicative|indication|estimate|estimated)\b/', $text) === 1;
        $conditional = $response === 'referred'
            || preg_match('/subject to (?:a )?(?:referral|underwriting|satisfactory|further|receipt|approval)/', $text) === 1
            || preg_match('/\b(i\'ll have a look|i will have a look|let me check|potentially|i think we can|should be fine|not at that price)\b/', $text) === 1;
        $hasPremium = collect($options)->contains(fn (array $option): bool => $option['insurer_premium'] !== null);

        if ($indicative) {
            if ($firmness === 'firm') {
                $warnings[] = 'The reply describes an indication or estimate, so it was not kept as a firm offer.';
            }

            return 'indicative';
        }

        if ($conditional) {
            if ($firmness === 'firm') {
                $warnings[] = 'The reply is conditional, so it was not kept as a firm offer.';
            }

            return 'conditional';
        }

        if ($firmness === 'firm' && $response === 'quoted' && $hasPremium) {
            return 'firm';
        }

        if ($response === 'quoted' && $hasPremium) {
            $warnings[] = 'The reply does not say whether this quotation is a firm offer.';
        }

        return null;
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @param  list<string>  $warnings
     */
    private function warnAboutExtraPremiums(string $source, array $options, array &$warnings): void
    {
        preg_match_all('/(?:premium|price)\s*[:£]?\s*£\s*[\d,]+(?:\.\d{2})?/i', $source, $matches);
        $amounts = [];

        $unused = [];

        foreach ($matches[0] as $match) {
            $amount = $this->money($match, $source, '', $unused);

            if ($amount !== null) {
                $amounts[$amount] = true;
            }
        }

        $kept = count(array_filter($options, fn (array $option): bool => $option['insurer_premium'] !== null));

        if (count($amounts) > max(1, $kept)) {
            $warnings[] = 'More than one premium is printed. Each option must be reviewed separately.';
        }
    }

    /**
     * @param  list<string>  $warnings
     * @return array{amount: ?string, basis: ?string}
     */
    private function ipt(mixed $value, ?string $basis, ?string $treatment, ?string $premium, string $source, array &$warnings): array
    {
        $unused = [];
        $stated = $this->money($value, $source, '', $unused);
        $rate = $this->rate($source);
        $calculated = $premium !== null && $rate !== null ? number_format(round((float) $premium * $rate / 100, 2), 2, '.', '') : null;

        if ($basis === 'calculated' && $calculated !== null && ($stated === null || $stated === $calculated)) {
            $warnings[] = 'IPT of £'.$calculated.' was calculated from the stated rate of '.$rate.'%.';

            return ['amount' => $calculated, 'basis' => 'calculated'];
        }

        if ($stated !== null) {
            return ['amount' => $stated, 'basis' => 'stated'];
        }

        if ($value !== null && $value !== '') {
            $warnings[] = 'An IPT amount was not kept because it is not printed in the email or calculated from a stated rate.';
        }

        if ($treatment !== null && $stated === null && $calculated === null) {
            return ['amount' => null, 'basis' => null];
        }

        return ['amount' => null, 'basis' => null];
    }

    private function rate(string $source): ?string
    {
        if (preg_match('/\bipt\b[^%\d]{0,40}(\d{1,2}(?:\.\d+)?)%|\b(\d{1,2}(?:\.\d+)?)%\s*ipt\b/i', $source, $match) !== 1) {
            return null;
        }

        $rate = $match[1] !== '' ? $match[1] : $match[2];

        return is_numeric($rate) ? $rate : null;
    }

    /**
     * @param  list<string>  $warnings
     */
    private function money(mixed $value, string $source, string $warning, ?array &$warnings): ?string
    {
        $clean = str_replace(['£', ',', ' '], '', trim((string) $value));

        if ($clean === '' || preg_match('/^\d+(?:\.\d{1,2})?$/', $clean) !== 1) {
            return null;
        }

        $amount = number_format((float) $clean, 2, '.', '');

        if (! $this->appears($amount, $source)) {
            if ($warning !== '' && is_array($warnings)) {
                $warnings[] = $warning;
            }

            return null;
        }

        return $amount;
    }

    private function appears(string $amount, string $source): bool
    {
        $haystack = str_replace([',', '£', ' '], '', $source);
        $plain = rtrim(rtrim($amount, '0'), '.');

        if (str_contains($haystack, $amount)) {
            return true;
        }

        return $plain !== '' && preg_match('/(?<!\d)'.preg_quote($plain, '/').'(?!\d)/', $haystack) === 1;
    }

    /**
     * @param  list<string>  $warnings
     */
    private function text(mixed $value, string $source, string $warning, array &$warnings): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || str_starts_with($value, '[')) {
            return null;
        }

        $words = preg_split('/\s+/', strtolower($value)) ?: [];
        $haystack = strtolower($source);

        if (count($words) < 4) {
            if (str_contains($haystack, strtolower($value))) {
                return $value;
            }

            $warnings[] = $warning;

            return null;
        }

        for ($index = 0; $index <= count($words) - 4; $index++) {
            if (str_contains($haystack, implode(' ', array_slice($words, $index, 4)))) {
                return $value;
            }
        }

        $warnings[] = $warning;

        return null;
    }

    private function cover(mixed $value, string $source): ?string
    {
        $stated = MotorCoverType::normalise($value);

        if ($stated === null || ! MotorCoverType::appears($stated, $source)) {
            return null;
        }

        return $stated;
    }

    private function reference(mixed $value, string $source): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || str_contains($value, '[') || preg_match('/^QTE-[A-Z]+-\d+$/', $value) === 1) {
            return null;
        }

        return str_contains($source, $value) ? $value : null;
    }

    private function date(mixed $value, string $source): ?string
    {
        $value = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof \DateTimeImmutable) {
            return null;
        }

        $formats = [$date->format('Y-m-d'), $date->format('d/m/Y'), $date->format('j F Y'), $date->format('d F Y')];

        foreach ($formats as $format) {
            if (str_contains(strtolower($source), strtolower($format))) {
                return $value;
            }
        }

        return null;
    }

    private function choice(mixed $value, array $allowed): ?string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * @param  array<string, ?string>  $option
     */
    private function optionHasContent(array $option): bool
    {
        return collect($option)->contains(fn (?string $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return list<array<string, ?string>>
     */
    private function editedOptions(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $prepared = [];

        foreach (array_slice($options, 0, 6) as $option) {
            if (! is_array($option)) {
                continue;
            }

            $row = [
                'label' => $this->blank($option['label'] ?? null),
                'insurer_premium' => $this->editedMoney($option['insurer_premium'] ?? null),
                'ipt_treatment' => $this->choice($option['ipt_treatment'] ?? null, ['included', 'excluded']),
                'ipt_amount' => $this->editedMoney($option['ipt_amount'] ?? null),
                'ipt_basis' => $this->choice($option['ipt_basis'] ?? null, ['stated', 'calculated']),
                'insurer_fee' => $this->editedMoney($option['insurer_fee'] ?? null),
                'annual_total' => $this->editedMoney($option['annual_total'] ?? null),
                'compulsory_excess' => $this->editedMoney($option['compulsory_excess'] ?? null),
                'voluntary_excess' => $this->editedMoney($option['voluntary_excess'] ?? null),
                'total_excess' => $this->editedMoney($option['total_excess'] ?? null),
                'cover_type' => $this->blank($option['cover_type'] ?? null),
                'insurer_reference' => $this->blank($option['insurer_reference'] ?? null),
                'conditions' => $this->blank($option['conditions'] ?? null),
                'exclusions' => $this->blank($option['exclusions'] ?? null),
                'valid_until' => $this->editedDate($option['valid_until'] ?? null),
                'requirements' => $this->blank($option['requirements'] ?? null),
            ];

            if ($this->optionHasContent($row)) {
                $prepared[] = $row;
            }
        }

        return $prepared;
    }

    private function editedMoney(mixed $value): ?string
    {
        $clean = str_replace(['£', ',', ' '], '', trim((string) $value));

        if ($clean === '' || preg_match('/^\d+(?:\.\d{1,2})?$/', $clean) !== 1) {
            return null;
        }

        return number_format((float) $clean, 2, '.', '');
    }

    private function editedDate(mixed $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function jsonObject(string $text): ?array
    {
        $text = trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)) ?? $text);
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function redact(string $text, Quotation $textQuotation): string
    {
        $text = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text);
        $text = (string) preg_replace('/\b(?:\+44|0)\d[\d\s]{8,14}\b/', '[telephone]', $text);
        $text = (string) preg_replace('/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i', '[postcode]', $text);

        if (filled($textQuotation->reference)) {
            $text = str_ireplace((string) $textQuotation->reference, '[quotation]', $text);
        }

        $name = $textQuotation->customer?->display_name;

        if (is_string($name) && mb_strlen(trim($name)) > 2) {
            $text = str_ireplace($name, '[customer]', $text);
        }

        return $text;
    }

    private function attachmentText(MailboxMessage $message): string
    {
        $parts = [];

        foreach ($message->attachments as $attachment) {
            $name = $attachment->name ?: 'Attachment';
            $document = $attachment->document;

            if (! $document instanceof Document) {
                $parts[] = $name.': this attachment was not downloaded, so it was not read.';

                continue;
            }

            $bytes = Storage::disk($document->disk)->get($document->path);

            if (! is_string($bytes) || $bytes === '') {
                $parts[] = $name.': this attachment could not be read.';

                continue;
            }

            $text = $this->bytesText($name, (string) $attachment->content_type, $bytes);
            $parts[] = $name.":\n".($text === '' ? 'No text could be read from this attachment.' : mb_substr($text, 0, 12000));
        }

        return mb_substr(implode("\n", $parts), 0, 20000);
    }

    private function bytesText(string $name, string $type, string $bytes): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($extension === 'pdf' || str_contains($type, 'pdf')) {
            $pages = $this->pdfs->extract($bytes);

            return trim(implode("\n", array_map(fn (array $page): string => $page['text'], $pages['pages'])));
        }

        if ($extension === 'docx' || str_contains($type, 'wordprocessingml')) {
            return $this->docx($bytes);
        }

        if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) || str_starts_with($type, 'image/')) {
            return '';
        }

        if (in_array($extension, ['txt', 'eml'], true) || str_contains($type, 'text') || str_contains($type, 'message')) {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : '';
        }

        return '';
    }

    private function docx(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eolas-docx-');

        if (! is_string($path)) {
            return '';
        }

        file_put_contents($path, $bytes);
        $archive = new ZipArchive;
        $text = '';

        if ($archive->open($path) === true) {
            $xml = $archive->getFromName('word/document.xml');
            $archive->close();
            $text = is_string($xml) ? trim(strip_tags(str_replace('<', ' <', $xml))) : '';
        }

        @unlink($path);

        return $text;
    }
}
