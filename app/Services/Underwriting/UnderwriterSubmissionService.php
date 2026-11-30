<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use App\Models\QuotationSummary;
use App\Models\Task;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Tasks\TaskService;
use App\Support\AllSportMarkets;
use App\Support\Money;
use App\Support\MotorCoverType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prepares underwriter drafts and stores replies. This service never sends mail.
 */
class UnderwriterSubmissionService
{
    public function __construct(
        private UnderwriterEmailDraft $drafts,
        private ActivityRecorder $activity,
        private TaskService $tasks,
    ) {}

    /**
     * @param  list<string>  $contactIds
     */
    public function prepareMany(Quotation $quotation, array $contactIds): int
    {
        return DB::transaction(function () use ($quotation, $contactIds): int {
            $prepared = 0;

            foreach ($contactIds as $contactId) {
                $contact = UnderwriterContact::query()->with('organisation')->find($contactId);

                if (! $contact instanceof UnderwriterContact) {
                    throw ValidationException::withMessages([
                        'contact_ids' => 'Choose an underwriter from this broker.',
                    ]);
                }

                $this->prepare($quotation, $contact);
                $prepared++;
            }

            return $prepared;
        });
    }

    /**
     * @param  list<string>  $markets
     * @param  array<string, string>  $recipients
     */
    public function prepareAddressed(Quotation $quotation, array $markets, array $recipients): int
    {
        return DB::transaction(function () use ($quotation, $markets, $recipients): int {
            $prepared = 0;
            $catalogue = app(AllSportMarkets::class);

            foreach ($markets as $market) {
                $name = $catalogue->resolve((string) $market);
                $email = trim((string) ($recipients[$market] ?? $recipients[$name] ?? ''));

                if ($name === null || $catalogue->excluded((string) $market)) {
                    throw ValidationException::withMessages([
                        'markets' => 'Choose an underwriter from the list.',
                    ]);
                }

                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw ValidationException::withMessages([
                        'recipients' => 'Enter a valid email address for '.$name.'.',
                    ]);
                }

                $this->prepareForAddress($quotation, $name, $email);
                $prepared++;
            }

            return $prepared;
        });
    }

    public function prepareForAddress(Quotation $quotation, string $market, string $email): UnderwriterSubmission
    {
        $this->assertPrivateCar($quotation);
        $organisation = UnderwriterOrganisation::query()
            ->where('brand_id', $quotation->brand_id)
            ->whereRaw('lower(name) = ?', [strtolower($market)])
            ->first();

        if (! $organisation instanceof UnderwriterOrganisation) {
            $organisation = UnderwriterOrganisation::query()->create([
                'brand_id' => $quotation->brand_id,
                'name' => $market,
                'kind' => 'insurer',
                'status' => RecordStatus::Active,
                'information_source' => 'Named by an agent for one enquiry. No recipient address is stored in the directory.',
            ]);
        }

        $draft = $this->drafts->compose($quotation, $organisation, null);
        $existing = UnderwriterSubmission::query()
            ->where('quotation_id', $quotation->id)
            ->where('underwriter_organisation_id', $organisation->id)
            ->where('status', '!=', UnderwriterSubmissionStatus::Withdrawn)
            ->first();

        if ($existing instanceof UnderwriterSubmission && $existing->submitted_on !== null) {
            throw ValidationException::withMessages([
                'markets' => 'A submission to '.$market.' is already recorded. Add a response instead of replacing it.',
            ]);
        }

        if ($existing instanceof UnderwriterSubmission) {
            $existing->update([
                'recipient_email' => $email,
                'subject' => $draft['subject'],
                'body' => $draft['body'],
                'presentation' => $draft['presentation'],
                'missing' => $draft['missing'],
            ]);
            $this->activity->record($quotation, 'submission.prepared', 'Underwriter draft refreshed for '.$market.'. No email was sent.', $quotation->customer_id, [
                'email_sent' => false,
                'destination_email' => $email,
                'organisation' => $market,
            ]);

            return $existing->refresh();
        }

        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'underwriter_organisation_id' => $organisation->id,
            'underwriter_contact_id' => null,
            'recipient_email' => $email,
            'assigned_user_id' => auth()->id(),
            'created_by' => auth()->id(),
            'status' => UnderwriterSubmissionStatus::Draft,
            'subject' => $draft['subject'],
            'body' => $draft['body'],
            'presentation' => $draft['presentation'],
            'missing' => $draft['missing'],
        ]);

        $this->activity->record($quotation, 'submission.prepared', 'Underwriter draft prepared for '.$market.'. No email was sent.', $quotation->customer_id, [
            'email_sent' => false,
            'destination_email' => $email,
            'organisation' => $market,
        ]);

        return $submission;
    }

    public function prepare(Quotation $quotation, UnderwriterContact $contact): UnderwriterSubmission
    {
        $this->assertPrivateCar($quotation);
        $contact->loadMissing('organisation.products');

        if ($contact->brand_id !== $quotation->brand_id || $contact->organisation === null) {
            throw ValidationException::withMessages([
                'contact_ids' => 'Choose an underwriter from this broker.',
            ]);
        }

        if ($contact->status !== RecordStatus::Active || $contact->organisation->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'contact_ids' => 'Choose an active underwriter contact.',
            ]);
        }

        if (! $contact->organisation->products->contains(fn ($product): bool => $product->code === 'private_car')) {
            throw ValidationException::withMessages([
                'contact_ids' => 'That underwriter is not recorded for Private Car.',
            ]);
        }

        $draft = $this->drafts->compose($quotation, $contact->organisation, $contact);
        $existing = UnderwriterSubmission::query()
            ->where('quotation_id', $quotation->id)
            ->where('underwriter_contact_id', $contact->id)
            ->where('status', '!=', UnderwriterSubmissionStatus::Withdrawn)
            ->first();

        if ($existing instanceof UnderwriterSubmission && $existing->submitted_on !== null) {
            throw ValidationException::withMessages([
                'contact_ids' => 'A submission to '.$contact->name.' is already recorded. Add a response instead of replacing it.',
            ]);
        }

        if ($existing instanceof UnderwriterSubmission) {
            $existing->update([
                'subject' => $draft['subject'],
                'body' => $draft['body'],
                'presentation' => $draft['presentation'],
                'missing' => $draft['missing'],
                'quote_version_id' => $existing->quote_version_id ?: $quotation->latestVersion?->id,
            ]);
            $this->activity->record($quotation, 'submission.prepared', 'Underwriter draft refreshed for '.$contact->organisation->name.'. No email was sent.', $quotation->customer_id, [
                'email_sent' => false,
                'underwriter_contact_id' => $contact->id,
            ]);

            return $existing->refresh();
        }

        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'underwriter_organisation_id' => $contact->organisation->id,
            'underwriter_contact_id' => $contact->id,
            'assigned_user_id' => auth()->id(),
            'created_by' => auth()->id(),
            'status' => UnderwriterSubmissionStatus::Draft,
            'subject' => $draft['subject'],
            'body' => $draft['body'],
            'presentation' => $draft['presentation'],
            'missing' => $draft['missing'],
        ]);

        $this->activity->record($quotation, 'submission.prepared', 'Underwriter draft prepared for '.$contact->organisation->name.'. No email was sent.', $quotation->customer_id, [
            'email_sent' => false,
            'underwriter_contact_id' => $contact->id,
        ]);

        return $submission;
    }

    public function reviseDraft(UnderwriterSubmission $submission, string $subject, string $body): UnderwriterSubmission
    {
        if ($submission->submitted_on !== null) {
            throw ValidationException::withMessages([
                'body' => 'This email is already recorded as sent. The draft was not changed.',
            ]);
        }

        $submission->update([
            'subject' => $subject,
            'body' => $body,
        ]);

        $this->activity->record($submission->quotation, 'submission.revised', 'The insurer email draft was edited. It was not sent.', $submission->quotation?->customer_id, [
            'email_sent' => false,
            'quote_version_id' => $submission->quote_version_id,
        ]);

        return $submission->refresh();
    }

    public function recordSent(UnderwriterSubmission $submission, string $date): UnderwriterSubmission
    {
        $submission->loadMissing('quotation.latestVersion');
        $proposal = is_array($submission->quotation?->latestVersion?->proposal_data) ? $submission->quotation->latestVersion->proposal_data : [];

        if (($proposal['sample_record'] ?? false) === true) {
            throw ValidationException::withMessages([
                'submitted_on' => 'This quotation is a demonstration record from workspace testing and must not be sent to an underwriter.',
            ]);
        }

        if ($submission->missing !== []) {
            throw ValidationException::withMessages([
                'submitted_on' => 'Record the missing risk details before marking this draft as sent.',
            ]);
        }

        $firstSend = $submission->submitted_on === null;
        $agentId = auth()->id();

        $submission->update([
            'status' => UnderwriterSubmissionStatus::AwaitingResponse,
            'delivery_evidence' => 'agent_confirmed',
            'submitted_on' => $date,
            'assigned_user_id' => $agentId ?: $submission->assigned_user_id,
            'quote_version_id' => $submission->quotation?->latestVersion?->id ?: $submission->quote_version_id,
        ]);

        if ($firstSend) {
            $this->ensureFollowUp($submission->refresh());
        }

        $insurer = $submission->organisation?->name ?: 'the insurer';
        $this->activity->record($submission->quotation, 'submission.recorded_sent', 'Quote sent to '.$insurer.', awaiting response. The agent confirmed this on '.$date.'. Eòlas did not send the email and has no provider receipt.', $submission->quotation?->customer_id, [
            'email_sent' => false,
            'delivery_evidence' => 'agent_confirmed',
            'submitted_on' => $date,
            'destination_name' => $submission->contact?->name ?: $submission->organisation?->name,
            'destination_email' => $submission->recipient_email ?: $submission->contact?->email,
            'organisation' => $insurer,
        ]);

        return $submission->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordResponse(UnderwriterSubmission $submission, array $data): UnderwriterResponse
    {
        if ($submission->submitted_on === null && ! filled($data['mailbox_message_id'] ?? null)) {
            throw ValidationException::withMessages([
                'status' => 'Record the date the submission was sent before adding a response.',
            ]);
        }

        return DB::transaction(function () use ($submission, $data): UnderwriterResponse {
            $sequence = ((int) $submission->responses()->max('sequence')) + 1;
            $status = UnderwriterSubmissionStatus::from($data['status']);
            $cover = MotorCoverType::normalise($data['cover_type'] ?? null) ?? (trim((string) ($data['cover_type'] ?? '')) === '' ? null : trim((string) $data['cover_type']));
            $response = UnderwriterResponse::query()->create([
                'brand_id' => $submission->brand_id,
                'underwriter_submission_id' => $submission->id,
                'mailbox_message_id' => $data['mailbox_message_id'] ?? null,
                'verification' => $data['verification'] ?? null,
                'sequence' => $sequence,
                'status' => $status,
                'insurer_name' => $data['insurer_name'] ?? null,
                'underwriter_name' => $data['underwriter_name'] ?? null,
                'premium' => Money::of($data['premium'] ?? null),
                'premium_before_ipt' => Money::of($data['premium_before_ipt'] ?? null),
                'ipt' => Money::of($data['ipt'] ?? null),
                'ipt_included' => (bool) ($data['ipt_included'] ?? false),
                'insurer_fee' => Money::of($data['insurer_fee'] ?? null),
                'broker_fee' => Money::of($data['broker_fee'] ?? null),
                'compulsory_excess' => Money::of($data['compulsory_excess'] ?? null),
                'voluntary_excess' => Money::of($data['voluntary_excess'] ?? null),
                'total_excess' => Money::of($data['total_excess'] ?? null),
                'cover_type' => $cover,
                'conditions' => $data['conditions'] ?? null,
                'exclusions' => $data['exclusions'] ?? null,
                'valid_until' => $data['valid_until'] ?? null,
                'underwriter_reference' => $data['underwriter_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => auth()->id(),
            ]);

            $submission->update(['status' => $status]);

            if ($status === UnderwriterSubmissionStatus::InformationRequested) {
                $this->followUp($submission->refresh(), now('Europe/London')->addDay()->toDateString());
            } else {
                $this->completeFollowUp($submission);
            }
            $this->activity->record($submission->quotation, 'submission.response', 'Underwriter response '.$sequence.' recorded for '.$submission->organisation?->name.'.', $submission->quotation?->customer_id, [
                'email_sent' => false,
                'sequence' => $sequence,
                'status' => $status->value,
                'confirmed_by' => auth()->id(),
            ]);

            return $response;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function revisePrice(UnderwriterResponse $response, array $data): UnderwriterResponse
    {
        if (! in_array($response->status, [UnderwriterSubmissionStatus::Quoted, UnderwriterSubmissionStatus::Accepted], true)) {
            throw ValidationException::withMessages([
                'premium' => 'Only a recorded quotation can be corrected.',
            ]);
        }

        return DB::transaction(function () use ($response, $data): UnderwriterResponse {
            $response->update([
                'premium' => Money::of($data['premium'] ?? null),
                'compulsory_excess' => Money::of($data['compulsory_excess'] ?? null),
                'voluntary_excess' => Money::of($data['voluntary_excess'] ?? null),
                'total_excess' => Money::of($data['total_excess'] ?? null),
                'cover_type' => MotorCoverType::normalise($data['cover_type'] ?? null) ?? ($data['cover_type'] ?? $response->cover_type),
            ]);
            $response->refresh();

            $submission = $response->submission()->with(['quotation', 'organisation'])->first();
            $selection = $submission === null ? null : InsurerQuoteSelection::query()
                ->where('quotation_id', $submission->quotation_id)
                ->whereNull('superseded_at')
                ->latest('selected_at')
                ->first();

            if ($selection instanceof InsurerQuoteSelection && ($selection->snapshot['response_id'] ?? null) === $response->id) {
                $snapshot = is_array($selection->snapshot) ? $selection->snapshot : [];
                $snapshot['total'] = (string) $response->premium;
                $snapshot['excess'] = $response->total_excess;
                $snapshot['compulsory_excess'] = $response->compulsory_excess;
                $snapshot['voluntary_excess'] = $response->voluntary_excess;
                $snapshot['quote_reference'] = $response->underwriter_reference;
                $selection->update([
                    'annual_premium' => $response->premium,
                    'excess' => $response->total_excess,
                    'snapshot' => $snapshot,
                ]);
            }

            $insurer = $submission?->organisation?->name ?: 'the insurer';
            $this->activity->record($submission?->quotation ?? $response, 'submission.price_revised', 'Recorded price for '.$insurer.' updated to '.Money::format($response->premium).'. Cover was not bound.', $submission?->quotation?->customer_id, [
                'email_sent' => false,
                'response_id' => $response->id,
                'premium' => $response->premium,
                'total_excess' => $response->total_excess,
            ]);

            return $response;
        });
    }

    public function followUp(UnderwriterSubmission $submission, string $date): UnderwriterSubmission
    {
        $submission->loadMissing(['quotation.customer', 'organisation']);

        if (! $submission->status->isOpen()) {
            throw ValidationException::withMessages([
                'follow_up_on' => 'A follow-up is for a submission that is still awaiting a reply.',
            ]);
        }

        $submission->loadMissing('task');
        $open = $submission->task;

        if ($open instanceof Task && ! in_array($open->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            $open->due_at = $date;
            $open->assigned_user_id = auth()->id() ?: $open->assigned_user_id;
            $open->save();
            $task = $open;
        } else {
            $task = $this->tasks->create([
                'title' => 'Follow up — '.$submission->quotation?->reference.' — '.$submission->organisation?->name,
                'description' => 'Quotation request sent to '.$submission->organisation?->name.'. Has the underwriter responded?',
                'due_at' => $date,
                'quotation_id' => $submission->quotation_id,
                'assigned_user_id' => auth()->id(),
            ], $submission->quotation?->customer);
        }

        $submission->update([
            'follow_up_on' => $date,
            'task_id' => $task->id,
            'assigned_user_id' => auth()->id() ?: $submission->assigned_user_id,
        ]);

        $this->activity->record($submission->quotation, 'submission.follow_up', 'Follow-up set for '.$submission->organisation?->name.' on '.$date.'.', $submission->quotation?->customer_id, [
            'email_sent' => false,
            'follow_up_on' => $date,
        ]);

        return $submission->refresh();
    }

    public function summarise(Quotation $quotation, UnderwriterResponse $response, string $explanation): QuotationSummary
    {
        $response->loadMissing('submission');

        if ($response->submission?->quotation_id !== $quotation->id) {
            throw ValidationException::withMessages([
                'underwriter_response_id' => 'Choose a response on this quotation.',
            ]);
        }

        if (! in_array($response->status, [UnderwriterSubmissionStatus::Quoted, UnderwriterSubmissionStatus::Accepted], true)) {
            throw ValidationException::withMessages([
                'underwriter_response_id' => 'A customer summary can only be prepared from quoted or accepted terms.',
            ]);
        }

        $summary = QuotationSummary::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'underwriter_response_id' => $response->id,
            'explanation' => $explanation,
            'prepared_by' => auth()->id(),
        ]);

        $this->activity->record($quotation, 'submission.summary', 'Customer summary prepared from recorded terms. The lowest price was not selected automatically.', $quotation->customer_id, [
            'email_sent' => false,
            'underwriter_response_id' => $response->id,
        ]);

        return $summary;
    }

    public function export(UnderwriterSubmission $submission): string
    {
        return $submission->subject."\n\n".$submission->body."\n";
    }

    public function closeWithoutResponse(UnderwriterSubmission $submission, string $reason): UnderwriterSubmission
    {
        if ($submission->responses()->exists()) {
            throw ValidationException::withMessages([
                'reason' => 'A response is already stored. Close the follow-up from that response instead.',
            ]);
        }

        $submission->update([
            'status' => UnderwriterSubmissionStatus::ClosedWithoutResponse,
        ]);
        $this->completeFollowUp($submission);
        $this->activity->record($submission->quotation, 'submission.closed', 'The underwriter enquiry was closed without a response. '.$reason, $submission->quotation?->customer_id, [
            'email_sent' => false,
            'reason' => $reason,
            'response_recorded' => false,
        ]);

        return $submission->refresh();
    }

    public function reassign(UnderwriterSubmission $submission, User $agent): UnderwriterSubmission
    {
        $submission->loadMissing('task');
        $submission->update(['assigned_user_id' => $agent->id]);
        $task = $submission->task;

        if ($task instanceof Task && ! in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            $task->assigned_user_id = $agent->id;
            $task->save();
        }

        $this->activity->record($submission->quotation, 'submission.reassigned', 'The underwriter follow-up was reassigned.', $submission->quotation?->customer_id, [
            'email_sent' => false,
            'assigned_user_id' => $agent->id,
        ]);

        return $submission->refresh();
    }

    private function ensureFollowUp(UnderwriterSubmission $submission): void
    {
        $submission->loadMissing(['quotation.customer', 'organisation', 'task']);
        $task = $submission->task;

        if ($task instanceof Task && ! in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $zone = (string) config('eolas.display_timezone', 'Europe/London');
        $due = CarbonImmutable::now($zone)->addDay()->startOfDay();
        $organisation = $submission->organisation?->name ?: 'the underwriter';
        $created = $this->tasks->create([
            'title' => 'Follow up with '.$organisation,
            'description' => ($submission->quotation?->reference ?: 'Quotation').' — Awaiting underwriter response.',
            'due_at' => $due,
            'quotation_id' => $submission->quotation_id,
            'assigned_user_id' => auth()->id() ?: $submission->assigned_user_id,
        ], $submission->quotation?->customer);

        $submission->update([
            'task_id' => $created->id,
            'follow_up_on' => $due->toDateString(),
            'assigned_user_id' => $created->assigned_user_id ?: $submission->assigned_user_id,
        ]);
    }

    private function completeFollowUp(UnderwriterSubmission $submission): void
    {
        $submission->loadMissing('task');
        $task = $submission->task;

        if (! $task instanceof Task || in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $this->tasks->updateStatus($task, TaskStatus::Completed);
    }

    private function assertPrivateCar(Quotation $quotation): void
    {
        $quotation->loadMissing('product');

        if ($quotation->product?->code !== 'private_car') {
            throw ValidationException::withMessages([
                'quotation' => 'Underwriter submissions are available on Private Car quotations.',
            ]);
        }
    }
}
