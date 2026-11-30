<?php

namespace App\Services\Underwriting;

use App\Enums\InsurerExtractionStatus;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Tasks\TaskService;
use App\Support\Money;
use App\Support\MotorCoverType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InsurerResponseApproval
{
    public function __construct(
        private ActivityRecorder $activity,
        private TaskService $tasks,
        private UnderwriterSubmissionService $submissions,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function approve(MailboxMessage $message, User $user, array $data): InsurerResponseExtraction
    {
        $context = $this->context($message);
        $extraction = $context['extraction'];
        $status = UnderwriterSubmissionStatus::from((string) $data['decision']);

        if ($extraction->status === InsurerExtractionStatus::Approved || $this->stored($message)) {
            throw ValidationException::withMessages([
                'decision' => 'This email has already been approved.',
            ]);
        }

        if ($extraction->status === InsurerExtractionStatus::Rejected) {
            throw ValidationException::withMessages([
                'decision' => 'This extraction has already been dismissed.',
            ]);
        }

        if (! ($data['terms_checked'] ?? false)) {
            throw ValidationException::withMessages([
                'terms_checked' => 'Confirm that you checked this response against the email before accepting it.',
            ]);
        }

        $unverified = $this->unverified($message, $extraction);
        $evidence = $this->confirmation($user, $extraction, $unverified, $data);

        $firmness = $this->choice($data['firmness'] ?? null, ['firm', 'indicative', 'conditional']);
        $reviewed = $this->options($data['options'] ?? []);

        if ($status === UnderwriterSubmissionStatus::Quoted) {
            if ($firmness !== 'firm') {
                throw ValidationException::withMessages([
                    'firmness' => 'Mark the offer as a firm offer before approving it as Quoted.',
                ]);
            }

            $reviewed = $this->quotedOptions($reviewed);
        } else {
            $reviewed = $this->withoutPremiums($reviewed);
        }

        $verification = $unverified || $extraction->historical ? 'agent_verified' : 'mailbox';

        try {
            return $this->storeApproval($message, $user, $context, $extraction, $status, $firmness, $reviewed, $data, $verification, $unverified, $evidence);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'decision' => 'This email has already been approved.',
            ]);
        }
    }

    /**
     * @param  array{extraction: InsurerResponseExtraction, quotation: Quotation, submission: UnderwriterSubmission, insurer: string}  $context
     * @param  list<array<string, ?string>>  $reviewed
     * @param  array<string, mixed>  $data
     */
    private function storeApproval(MailboxMessage $message, User $user, array $context, InsurerResponseExtraction $extraction, UnderwriterSubmissionStatus $status, ?string $firmness, array $reviewed, array $data, string $verification, bool $unverified, string $evidence): InsurerResponseExtraction
    {
        return DB::transaction(function () use ($message, $user, $context, $extraction, $status, $firmness, $reviewed, $data, $verification, $unverified, $evidence): InsurerResponseExtraction {
            $submission = UnderwriterSubmission::query()->lockForUpdate()->findOrFail($context['submission']->id);
            $original = $extraction->original_options ?? $extraction->options;
            $warnings = $this->warnings($extraction, $status, $reviewed);
            $sequence = (int) $submission->responses()->max('sequence');
            $ids = [];

            foreach ($this->rows($status, $reviewed) as $key => $option) {
                $sequence++;
                $figures = $this->figures($status, $option);
                $response = UnderwriterResponse::query()->create([
                    'brand_id' => $submission->brand_id,
                    'underwriter_submission_id' => $submission->id,
                    'mailbox_message_id' => $message->id,
                    'option_key' => $key,
                    'verification' => $verification,
                    'sequence' => $sequence,
                    'status' => $status,
                    'insurer_name' => $context['insurer'],
                    'premium' => $figures['premium'],
                    'premium_before_ipt' => $figures['before'],
                    'ipt' => $figures['ipt'],
                    'ipt_included' => $figures['included'],
                    'insurer_fee' => $figures['fee'],
                    'compulsory_excess' => $figures['compulsory'],
                    'voluntary_excess' => $figures['voluntary'],
                    'total_excess' => $figures['excess'],
                    'cover_type' => MotorCoverType::normalise($option['cover_type'] ?? null),
                    'conditions' => $option['conditions'] ?? null,
                    'exclusions' => $option['exclusions'] ?? null,
                    'valid_until' => $option['valid_until'] ?? null,
                    'underwriter_reference' => $option['insurer_reference'] ?? null,
                    'notes' => $this->notes($data['review_notes'] ?? null, $option['requirements'] ?? null, $unverified || $extraction->historical ? $evidence : null),
                    'recorded_by' => $user->id,
                ]);
                $ids[] = $response->id;
            }

            $submission->update(['status' => $status]);
            $extraction->fill([
                'status' => InsurerExtractionStatus::Approved,
                'response_type' => $status->value,
                'firmness' => $firmness,
                'decision' => $status->value,
                'options' => $reviewed,
                'original_options' => $original,
                'warnings' => $warnings,
                'review_notes' => $this->blank($data['review_notes'] ?? null),
                'verification_evidence' => $unverified || $extraction->historical ? $evidence : null,
                'edited_by' => $user->id,
                'edited_at' => now(),
                'decided_by' => $user->id,
                'decided_at' => now(),
            ])->save();

            $this->finish($message, $submission, $status);
            $label = $this->label($status);
            $this->activity->record(
                $context['quotation'],
                'mailbox.response_approved',
                $context['insurer'].' response approved as '.$label.' for '.$context['quotation']->reference.'. The selected insurer was not changed.',
                $context['quotation']->customer_id,
                [
                    'email_sent' => false,
                    'mailbox_message_id' => $message->id,
                    'email_message_id' => $message->email_message_id,
                    'decision' => $status->value,
                    'response_ids' => $ids,
                    'verified_sender' => ! $unverified,
                    'cover_bound' => false,
                ],
            );

            return $extraction->refresh();
        });
    }

    /**
     * Save a response the agent typed, using the enquiry's record-response path.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordManual(MailboxMessage $message, User $user, array $data): UnderwriterResponse
    {
        $message->loadMissing(['quotation.product', 'quotation.brand', 'underwriterSubmission.organisation', 'responseExtraction', 'task']);
        $quotation = $message->quotation;
        $submission = $message->underwriterSubmission;
        abort_unless($quotation instanceof Quotation, 404);
        abort_unless($submission instanceof UnderwriterSubmission, 404);
        abort_unless($quotation->brand?->code === 'HBR', 404);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($quotation->brand_id === $message->brand_id, 404);
        abort_unless($submission->quotation_id === $quotation->id, 404);
        abort_unless($submission->brand_id === $message->brand_id, 404);
        abort_unless(in_array($message->match_status, ['linked', 'manual'], true), 404);

        if ($this->stored($message)) {
            throw ValidationException::withMessages([
                'status' => 'This email has already been approved.',
            ]);
        }

        if (! ($data['terms_checked'] ?? false)) {
            throw ValidationException::withMessages([
                'terms_checked' => 'Confirm that you checked this response against the email before saving it.',
            ]);
        }

        $extraction = $message->responseExtraction;
        $unverified = ! $message->senderIsVerified() || ($extraction instanceof InsurerResponseExtraction && $extraction->unverified_sender);
        $evidence = $this->confirmation($user, $extraction instanceof InsurerResponseExtraction ? $extraction : null, $unverified, $data);
        $status = UnderwriterSubmissionStatus::from((string) $data['status']);
        $quoted = $status === UnderwriterSubmissionStatus::Quoted;
        $cover = MotorCoverType::normalise($data['cover_type'] ?? null);

        if ($quoted && (! is_numeric($data['premium'] ?? null) || (float) $data['premium'] <= 0)) {
            throw ValidationException::withMessages([
                'premium' => 'Annual premium is required for a Quoted response.',
            ]);
        }

        if ($quoted && $cover === null) {
            throw ValidationException::withMessages([
                'cover_type' => 'Cover type is required. Choose Comprehensive (Comp), Third Party, Fire and Theft (TPFT), or Third Party Only (TPO).',
            ]);
        }

        $included = ($data['ipt_treatment'] ?? null) === 'included';
        $payload = [
            'status' => $status->value,
            'insurer_name' => $data['insurer_name'] ?? $submission->organisation?->name,
            'premium' => $quoted ? ($data['premium'] ?? null) : null,
            'ipt' => $quoted ? ($data['ipt'] ?? null) : null,
            'ipt_included' => $quoted && $included,
            'compulsory_excess' => $quoted ? ($data['compulsory_excess'] ?? null) : null,
            'voluntary_excess' => $quoted ? ($data['voluntary_excess'] ?? null) : null,
            'total_excess' => $quoted ? ($data['total_excess'] ?? null) : null,
            'cover_type' => $cover,
            'conditions' => $this->blank($data['conditions'] ?? null),
            'exclusions' => $this->blank($data['exclusions'] ?? null),
            'valid_until' => $this->blank($data['valid_until'] ?? null),
            'underwriter_reference' => $this->blank($data['underwriter_reference'] ?? null),
            'notes' => $this->notes($data['notes'] ?? null, null, $unverified || ($extraction instanceof InsurerResponseExtraction && $extraction->historical) ? $evidence : null),
            'mailbox_message_id' => $message->id,
            'verification' => $unverified || ($extraction instanceof InsurerResponseExtraction && $extraction->historical) ? 'agent_verified' : 'mailbox',
        ];

        return DB::transaction(function () use ($message, $user, $submission, $extraction, $status, $quoted, $payload, $unverified, $evidence, $data, $included): UnderwriterResponse {
            $response = $this->submissions->recordResponse($submission, $payload);

            if ($extraction instanceof InsurerResponseExtraction && $extraction->status === InsurerExtractionStatus::PendingReview) {
                $manual = [[
                    'label' => null,
                    'insurer_premium' => $quoted ? $this->money($payload['premium']) : null,
                    'ipt_treatment' => $quoted && $included ? 'included' : $this->choice($data['ipt_treatment'] ?? null, ['included', 'excluded']),
                    'ipt_amount' => $quoted ? $this->money($payload['ipt']) : null,
                    'ipt_basis' => null,
                    'insurer_fee' => null,
                    'annual_total' => null,
                    'compulsory_excess' => $quoted ? $this->money($payload['compulsory_excess']) : null,
                    'voluntary_excess' => $quoted ? $this->money($payload['voluntary_excess']) : null,
                    'total_excess' => $quoted ? $this->money($payload['total_excess']) : null,
                    'cover_type' => $payload['cover_type'],
                    'insurer_reference' => $payload['underwriter_reference'],
                    'conditions' => $payload['conditions'],
                    'exclusions' => $payload['exclusions'],
                    'valid_until' => $payload['valid_until'],
                    'requirements' => null,
                ]];
                $extraction->fill([
                    'status' => InsurerExtractionStatus::Approved,
                    'response_type' => $status->value,
                    'firmness' => $quoted ? 'firm' : null,
                    'decision' => $status->value,
                    'options' => $manual,
                    'original_options' => $extraction->original_options ?? $extraction->options,
                    'review_notes' => $this->blank($payload['notes']),
                    'verification_evidence' => $unverified || $extraction->historical ? $evidence : null,
                    'edited_by' => $user->id,
                    'edited_at' => now(),
                    'decided_by' => $user->id,
                    'decided_at' => now(),
                ])->save();
            }

            $this->finish($message, $submission->refresh(), $status);

            return $response->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function correct(MailboxMessage $message, User $user, array $data): InsurerResponseExtraction
    {
        $context = $this->context($message);
        $extraction = $context['extraction'];

        if ($extraction->status !== InsurerExtractionStatus::Approved) {
            throw ValidationException::withMessages([
                'decision' => 'Approve the response before correcting it.',
            ]);
        }

        $status = UnderwriterSubmissionStatus::from((string) $data['decision']);
        $firmness = $this->choice($data['firmness'] ?? null, ['firm', 'indicative', 'conditional']);
        $reviewed = $this->options($data['options'] ?? []);
        $existing = UnderwriterResponse::query()
            ->where('mailbox_message_id', $message->id)
            ->orderBy('option_key')
            ->get()
            ->keyBy(fn (UnderwriterResponse $response): int => (int) $response->option_key);

        if ($existing->isEmpty()) {
            throw ValidationException::withMessages([
                'decision' => 'This email has no approved response to correct.',
            ]);
        }

        if ($status === UnderwriterSubmissionStatus::Quoted) {
            if ($firmness !== 'firm') {
                throw ValidationException::withMessages([
                    'firmness' => 'Mark the offer as a firm offer before approving it as Quoted.',
                ]);
            }

            $reviewed = $this->quotedOptions($reviewed);
        } else {
            $reviewed = $this->withoutPremiums($reviewed === [] ? [[]] : $reviewed);
        }

        $rows = $this->rows($status, $reviewed);

        if ($status === UnderwriterSubmissionStatus::Quoted && (count($rows) !== $existing->count() || collect(array_keys($rows))->contains(fn (int $key): bool => ! $existing->has($key)))) {
            throw ValidationException::withMessages([
                'options' => 'Keep each saved quotation option. A new email is stored separately.',
            ]);
        }

        return DB::transaction(function () use ($message, $user, $context, $extraction, $status, $firmness, $reviewed, $rows, $existing, $data): InsurerResponseExtraction {
            $changed = false;
            $previous = [];
            $unverified = $extraction->unverified_sender || $message->match_status === 'manual';
            $evidence = trim((string) ($extraction->verification_evidence ?? ''));
            $targets = $status === UnderwriterSubmissionStatus::Quoted
                ? collect($rows)->map(fn (array $option, int $key): array => ['response' => $existing->get($key), 'option' => $option])
                : $existing->map(fn (UnderwriterResponse $response): array => ['response' => $response, 'option' => $rows[0] ?? []]);

            foreach ($targets as $target) {
                $response = $target['response'];
                $option = is_array($target['option']) ? $target['option'] : [];

                if (! $response instanceof UnderwriterResponse) {
                    continue;
                }

                $figures = $this->figures($status, $option);
                $before = [
                    'status' => $response->status->value,
                    'premium' => $response->premium,
                    'ipt' => $response->ipt,
                    'insurer_fee' => $response->insurer_fee,
                ];
                $response->fill([
                    'status' => $status,
                    'premium' => $figures['premium'],
                    'premium_before_ipt' => $figures['before'],
                    'ipt' => $figures['ipt'],
                    'ipt_included' => $figures['included'],
                    'insurer_fee' => $figures['fee'],
                    'compulsory_excess' => $figures['compulsory'],
                    'voluntary_excess' => $figures['voluntary'],
                    'total_excess' => $figures['excess'],
                    'cover_type' => MotorCoverType::normalise($option['cover_type'] ?? null),
                    'conditions' => $option['conditions'] ?? null,
                    'exclusions' => $option['exclusions'] ?? null,
                    'valid_until' => $option['valid_until'] ?? null,
                    'underwriter_reference' => $option['insurer_reference'] ?? null,
                    'notes' => $this->notes($data['review_notes'] ?? null, $option['requirements'] ?? null, $unverified ? $evidence : null),
                ]);

                if ($response->isDirty()) {
                    $changed = true;
                    $previous[] = $before;
                    $response->save();
                }
            }

            $context['submission']->update(['status' => $status]);
            $extraction->fill([
                'response_type' => $status->value,
                'firmness' => $firmness,
                'decision' => $status->value,
                'options' => $reviewed,
                'warnings' => $this->warnings($extraction, $status, $reviewed),
                'review_notes' => $this->blank($data['review_notes'] ?? null),
                'edited_by' => $user->id,
                'edited_at' => now(),
            ])->save();

            if ($changed) {
                $this->activity->record(
                    $context['quotation'],
                    'mailbox.response_corrected',
                    $context['insurer'].' response corrected for '.$context['quotation']->reference.'. The selected insurer was not changed.',
                    $context['quotation']->customer_id,
                    [
                        'email_sent' => false,
                        'mailbox_message_id' => $message->id,
                        'decision' => $status->value,
                        'previous' => $previous,
                        'corrected_by' => $user->id,
                        'cover_bound' => false,
                    ],
                );
            }

            return $extraction->refresh();
        });
    }

    public function reject(MailboxMessage $message, User $user, ?string $reason): InsurerResponseExtraction
    {
        $context = $this->context($message);
        $extraction = $context['extraction'];

        if ($extraction->status === InsurerExtractionStatus::Approved || $this->stored($message)) {
            throw ValidationException::withMessages([
                'decision' => 'An approved response cannot be dismissed from this email.',
            ]);
        }

        if ($extraction->status === InsurerExtractionStatus::Rejected) {
            throw ValidationException::withMessages([
                'decision' => 'This extraction has already been dismissed.',
            ]);
        }

        return DB::transaction(function () use ($message, $user, $context, $extraction, $reason): InsurerResponseExtraction {
            $extraction->fill([
                'status' => InsurerExtractionStatus::Rejected,
                'decision_note' => $this->blank($reason),
                'decided_by' => $user->id,
                'decided_at' => now(),
            ])->save();
            $this->completeTask($message->task);
            $this->activity->record(
                $context['quotation'],
                'mailbox.extraction_rejected',
                'The insurer extraction was dismissed for '.$context['quotation']->reference.'. No quotation was created.',
                $context['quotation']->customer_id,
                [
                    'email_sent' => false,
                    'mailbox_message_id' => $message->id,
                    'decided_by' => $user->id,
                    'cover_bound' => false,
                ],
            );

            return $extraction->refresh();
        });
    }

    /**
     * Keep an edited reading without creating an insurer quotation.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraft(MailboxMessage $message, User $user, array $data): InsurerResponseExtraction
    {
        $context = $this->context($message);
        $extraction = $context['extraction'];

        if ($extraction->status !== InsurerExtractionStatus::PendingReview) {
            throw ValidationException::withMessages([
                'status' => 'This reading has already been decided.',
            ]);
        }

        $status = $this->choice($data['status'] ?? null, ['quoted', 'declined', 'referred', 'information_requested']);
        $option = [
            'label' => null,
            'insurer_premium' => $this->money($data['premium'] ?? null),
            'ipt_treatment' => $this->choice($data['ipt_treatment'] ?? null, ['included', 'excluded']),
            'ipt_amount' => $this->money($data['ipt'] ?? null),
            'ipt_basis' => null,
            'insurer_fee' => null,
            'annual_total' => null,
            'compulsory_excess' => $this->money($data['compulsory_excess'] ?? null),
            'voluntary_excess' => $this->money($data['voluntary_excess'] ?? null),
            'total_excess' => $this->money($data['total_excess'] ?? null),
            'cover_type' => MotorCoverType::normalise($data['cover_type'] ?? null),
            'insurer_reference' => $this->blank($data['underwriter_reference'] ?? null),
            'conditions' => $this->blank($data['conditions'] ?? null),
            'exclusions' => $this->blank($data['exclusions'] ?? null),
            'valid_until' => $this->blank($data['valid_until'] ?? null),
            'requirements' => null,
        ];
        $extraction->fill([
            'response_type' => $status ?? $extraction->response_type,
            'options' => [$option],
            'original_options' => $extraction->original_options ?? $extraction->options,
            'review_notes' => $this->blank($data['notes'] ?? null),
            'edited_by' => $user->id,
            'edited_at' => now(),
        ])->save();
        $this->activity->record(
            $context['quotation'],
            'mailbox.response_drafted',
            $context['insurer'].' reading saved as a draft for '.$context['quotation']->reference.'. No insurer quotation was created.',
            $context['quotation']->customer_id,
            [
                'email_sent' => false,
                'mailbox_message_id' => $message->id,
                'edited_by' => $user->id,
                'cover_bound' => false,
            ],
        );

        return $extraction->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function confirmation(User $user, ?InsurerResponseExtraction $extraction, bool $unverified, array $data): string
    {
        $historical = $extraction instanceof InsurerResponseExtraction && $extraction->historical;
        $confirmed = (bool) ($data['current_offer_verified'] ?? false) || (bool) ($data['insurer_verified'] ?? false);
        $evidence = trim((string) ($data['verification_evidence'] ?? ''));

        if (($unverified || $historical) && ! $confirmed) {
            throw ValidationException::withMessages([
                'verification_evidence' => $historical
                    ? 'Confirm that the current offer was checked with the insurer before approving it as a current quotation.'
                    : 'Confirm that these terms were checked with the insurer. This email is not from a recognised sender.',
            ]);
        }

        if (($unverified || $historical) && $evidence === '') {
            return $user->name.' confirmed the current offer on '.uk_datetime(now()).'.';
        }

        return $evidence;
    }

    /**
     * @return array{extraction: InsurerResponseExtraction, quotation: Quotation, submission: UnderwriterSubmission, insurer: string}
     */
    private function context(MailboxMessage $message): array
    {
        $message->loadMissing(['responseExtraction', 'quotation.product', 'quotation.brand', 'underwriterSubmission.organisation', 'entry', 'task']);
        $extraction = $message->responseExtraction;
        $quotation = $message->quotation;
        $submission = $message->underwriterSubmission;

        abort_unless($extraction instanceof InsurerResponseExtraction, 404);
        abort_unless($quotation instanceof Quotation, 404);
        abort_unless($submission instanceof UnderwriterSubmission, 404);
        abort_unless($extraction->quotation_id === $quotation->id, 404);
        abort_unless($extraction->underwriter_submission_id === $submission->id, 404);
        abort_unless($submission->quotation_id === $quotation->id, 404);
        abort_unless($submission->brand_id === $message->brand_id, 404);
        abort_unless($quotation->brand_id === $message->brand_id, 404);
        abort_unless($quotation->brand?->code === 'HBR', 404);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless(in_array($message->match_status, ['linked', 'manual'], true), 404);

        $insurer = trim((string) ($message->entry?->displayName() ?: $submission->organisation?->name));

        return [
            'extraction' => $extraction,
            'quotation' => $quotation,
            'submission' => $submission,
            'insurer' => $insurer !== '' ? $insurer : 'The insurer',
        ];
    }

    private function finish(MailboxMessage $message, UnderwriterSubmission $submission, UnderwriterSubmissionStatus $status): void
    {
        if ($status === UnderwriterSubmissionStatus::InformationRequested) {
            $this->submissions->followUp($submission->refresh(), now('Europe/London')->addDay()->toDateString());

            return;
        }

        $message->load('task');
        $this->completeTask($message->task);

        if ($status === UnderwriterSubmissionStatus::Referred) {
            return;
        }

        $submission->load('task');
        $followUp = $submission->task;

        if ($followUp instanceof Task && $followUp->id !== $message->task_id) {
            $this->completeTask($followUp);
        }
    }

    private function completeTask(?Task $task): void
    {
        if (! $task instanceof Task || in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $this->tasks->updateStatus($task, TaskStatus::Completed);
    }

    private function stored(MailboxMessage $message): bool
    {
        return UnderwriterResponse::query()->where('mailbox_message_id', $message->id)->exists();
    }

    private function unverified(MailboxMessage $message, InsurerResponseExtraction $extraction): bool
    {
        return ! $message->senderIsVerified() || $extraction->unverified_sender;
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @return list<array<string, ?string>>
     */
    private function quotedOptions(array $options): array
    {
        $priced = array_values(array_filter(
            $options,
            fn (array $option): bool => $option['insurer_premium'] !== null && (float) $option['insurer_premium'] > 0,
        ));

        foreach ($priced as $option) {
            if ($option['cover_type'] === null) {
                throw ValidationException::withMessages([
                    'cover_type' => 'Cover type is required. Choose Comprehensive (Comp), Third Party, Fire and Theft (TPFT), or Third Party Only (TPO).',
                ]);
            }
        }

        if ($priced === []) {
            throw ValidationException::withMessages([
                'options' => 'A firm quotation needs an insurer premium and cover type.',
            ]);
        }

        return $priced;
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @return list<array<string, ?string>>
     */
    private function withoutPremiums(array $options): array
    {
        if ($options === []) {
            return [[]];
        }

        return array_map(function (array $option): array {
            foreach (['insurer_premium', 'ipt_amount', 'ipt_treatment', 'insurer_fee', 'annual_total', 'compulsory_excess', 'voluntary_excess', 'total_excess'] as $field) {
                $option[$field] = null;
            }

            return $option;
        }, $options);
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @return array<int, array<string, ?string>>
     */
    private function rows(UnderwriterSubmissionStatus $status, array $options): array
    {
        if ($status !== UnderwriterSubmissionStatus::Quoted) {
            $first = $options[0] ?? [];

            return [0 => $first];
        }

        $rows = [];

        foreach ($options as $index => $option) {
            $rows[$index] = $option;
        }

        return $rows;
    }

    /**
     * @param  array<string, ?string>  $option
     * @return array{premium: ?string, before: ?string, ipt: ?string, included: bool, fee: ?string, compulsory: ?string, voluntary: ?string, excess: ?string}
     */
    private function figures(UnderwriterSubmissionStatus $status, array $option): array
    {
        $empty = [
            'premium' => null,
            'before' => null,
            'ipt' => null,
            'included' => false,
            'fee' => null,
            'compulsory' => null,
            'voluntary' => null,
            'excess' => null,
        ];

        if ($status !== UnderwriterSubmissionStatus::Quoted) {
            return $empty;
        }

        $premium = Money::of($option['insurer_premium'] ?? null);
        $ipt = Money::of($option['ipt_amount'] ?? null);
        $included = ($option['ipt_treatment'] ?? null) === 'included';
        $before = $premium;

        if ($included && $premium !== null && $ipt !== null) {
            $difference = BigDecimal::of($premium)->minus($ipt);

            if ($difference->isNegative()) {
                throw ValidationException::withMessages([
                    'options' => 'IPT cannot be greater than the insurer premium when IPT is included.',
                ]);
            }

            $before = (string) $difference->toScale(2, RoundingMode::HalfUp);
        }

        return [
            'premium' => $premium,
            'before' => $before,
            'ipt' => $ipt,
            'included' => $included,
            'fee' => Money::of($option['insurer_fee'] ?? null),
            'compulsory' => Money::of($option['compulsory_excess'] ?? null),
            'voluntary' => Money::of($option['voluntary_excess'] ?? null),
            'excess' => Money::of($option['total_excess'] ?? null),
        ];
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @return list<string>
     */
    private function warnings(InsurerResponseExtraction $extraction, UnderwriterSubmissionStatus $status, array $options): array
    {
        $warnings = array_values(array_filter(
            $extraction->warnings ?? [],
            fn (string $warning): bool => ! str_contains($warning, 'stated annual total does not match'),
        ));

        if ($status !== UnderwriterSubmissionStatus::Quoted) {
            return $warnings;
        }

        foreach ($options as $option) {
            $annual = Money::of($option['annual_total'] ?? null);
            $premium = Money::of($option['insurer_premium'] ?? null);
            $ipt = ($option['ipt_treatment'] ?? null) === 'excluded' ? Money::of($option['ipt_amount'] ?? null) : null;
            $fee = Money::of($option['insurer_fee'] ?? null);

            if ($annual !== null && $premium !== null && $annual !== Money::sum($premium, $ipt, $fee)) {
                $warnings[] = 'The stated annual total does not match the insurer premium, IPT and insurer fee. The approved components were kept.';
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * @return list<array<string, ?string>>
     */
    private function options(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $options = [];

        foreach (array_slice($rows, 0, 6) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $option = [
                'label' => $this->blank($row['label'] ?? null),
                'insurer_premium' => $this->money($row['insurer_premium'] ?? null),
                'ipt_treatment' => $this->choice($row['ipt_treatment'] ?? null, ['included', 'excluded']),
                'ipt_amount' => $this->money($row['ipt_amount'] ?? null),
                'ipt_basis' => $this->choice($row['ipt_basis'] ?? null, ['stated', 'calculated']),
                'insurer_fee' => $this->money($row['insurer_fee'] ?? null),
                'annual_total' => $this->money($row['annual_total'] ?? null),
                'compulsory_excess' => $this->money($row['compulsory_excess'] ?? null),
                'voluntary_excess' => $this->money($row['voluntary_excess'] ?? null),
                'total_excess' => $this->money($row['total_excess'] ?? null),
                'cover_type' => MotorCoverType::normalise($row['cover_type'] ?? null),
                'insurer_reference' => $this->blank($row['insurer_reference'] ?? null),
                'conditions' => $this->blank($row['conditions'] ?? null),
                'exclusions' => $this->blank($row['exclusions'] ?? null),
                'valid_until' => $this->blank($row['valid_until'] ?? null),
                'requirements' => $this->blank($row['requirements'] ?? null),
            ];

            if ($this->present($option)) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * @param  array<string, ?string>  $option
     */
    private function present(array $option): bool
    {
        foreach ($option as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    private function notes(mixed $review, mixed $requirements, ?string $evidence): ?string
    {
        $lines = array_values(array_filter([
            $this->blank($review),
            $this->blank($requirements) !== null ? 'Outstanding requirements: '.$this->blank($requirements) : null,
            $evidence !== null && $evidence !== '' ? 'Verified with the insurer separately. '.$evidence : null,
        ]));

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function label(UnderwriterSubmissionStatus $status): string
    {
        return match ($status) {
            UnderwriterSubmissionStatus::Quoted => 'Quoted',
            UnderwriterSubmissionStatus::Declined => 'Declined',
            UnderwriterSubmissionStatus::Referred => 'Referred',
            UnderwriterSubmissionStatus::InformationRequested => 'More information requested',
            default => $status->label(),
        };
    }

    /**
     * @param  list<string>  $allowed
     */
    private function choice(mixed $value, array $allowed): ?string
    {
        $choice = is_string($value) ? $value : null;

        return in_array($choice, $allowed, true) ? $choice : null;
    }

    private function money(mixed $value): ?string
    {
        $amount = $this->blank($value);

        return $amount !== null && is_numeric($amount) ? Money::of($amount) : null;
    }

    private function blank(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
