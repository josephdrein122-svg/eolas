<?php

namespace App\Http\Controllers;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Quotation;
use App\Models\UnderwriterDocument;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Underwriting\UnderwriterSubmissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UnderwriterSubmissionController extends Controller
{
    public function __construct(private PrivateCarWorkflow $workflow) {}

    public function store(Request $request, Quotation $quotation, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->guard($quotation);

        $validated = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1'],
            'contact_ids.*' => ['ulid'],
        ]);

        $count = $submissions->prepareMany($quotation, $validated['contact_ids']);

        return back()->with('status', $count === 1 ? 'Draft prepared. No email was sent.' : $count.' drafts prepared. No email was sent.');
    }

    public function update(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:20000'],
        ]);

        $submissions->reviseDraft($submission, $validated['subject'], $validated['body']);

        return back()->with('status', 'Draft updated. The email was not sent.');
    }

    public function sent(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);

        $validated = $request->validate([
            'submitted_on' => ['required', 'date'],
        ]);

        $submissions->recordSent($submission, $validated['submitted_on']);

        return back()->with('status', 'Submission date recorded. Eòlas did not send the email.');
    }

    public function respond(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);

        $validated = $request->validate([
            'status' => ['required', Rule::in(UnderwriterSubmissionStatus::responseValues())],
            'insurer_name' => ['nullable', 'string', 'max:160'],
            'underwriter_name' => ['nullable', 'string', 'max:160'],
            'premium' => ['nullable', 'numeric', 'min:0', 'required_if:status,quoted,accepted'],
            'premium_before_ipt' => ['nullable', 'numeric', 'min:0'],
            'ipt' => ['nullable', 'numeric', 'min:0'],
            'insurer_fee' => ['nullable', 'numeric', 'min:0'],
            'broker_fee' => ['nullable', 'numeric', 'min:0'],
            'compulsory_excess' => ['nullable', 'numeric', 'min:0'],
            'voluntary_excess' => ['nullable', 'numeric', 'min:0'],
            'total_excess' => ['nullable', 'numeric', 'min:0'],
            'cover_type' => ['nullable', 'string', 'max:80'],
            'conditions' => ['nullable', 'string', 'max:4000'],
            'exclusions' => ['nullable', 'string', 'max:4000'],
            'valid_until' => ['nullable', 'date'],
            'underwriter_reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $submissions->recordResponse($submission, $validated);

        return back()->with('status', 'Response recorded. The earlier response was kept.');
    }

    public function followUp(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);

        $validated = $request->validate([
            'follow_up_on' => ['required', 'date'],
        ]);

        $submissions->followUp($submission, $validated['follow_up_on']);

        return back()->with('status', 'Follow-up task created.');
    }

    public function summarise(Request $request, Quotation $quotation, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->guard($quotation);

        $validated = $request->validate([
            'underwriter_response_id' => ['required', 'ulid'],
            'explanation' => ['required', 'string', 'min:20', 'max:4000'],
        ]);

        $response = UnderwriterResponse::query()->find($validated['underwriter_response_id']);

        if (! $response instanceof UnderwriterResponse) {
            return back()->withErrors(['underwriter_response_id' => 'Choose a stored response.']);
        }

        $submissions->summarise($quotation, $response, $validated['explanation']);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'recommendation'])
            ->with('status', 'Customer summary saved. It was not sent.');
    }

    public function close(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $submissions->closeWithoutResponse($submission, $validated['reason']);

        return back()->with('status', 'Enquiry closed. No underwriter response was recorded.');
    }

    public function reassign(Request $request, Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): RedirectResponse
    {
        $this->owned($quotation, $submission);
        $validated = $request->validate([
            'assigned_user_id' => ['required', 'ulid'],
        ]);
        $agent = User::query()->whereKey($validated['assigned_user_id'])->whereHas('brands', fn ($query) => $query->where('brands.id', $quotation->brand_id))->first();

        if (! $agent instanceof User) {
            return back()->withErrors(['assigned_user_id' => 'Choose an agent who can work on this broker.']);
        }

        $submissions->reassign($submission, $agent);

        return back()->with('status', 'Follow-up reassigned.');
    }

    public function storeDocument(Request $request, Quotation $quotation, UnderwriterSubmission $submission, ActivityRecorder $activity): RedirectResponse
    {
        $this->owned($quotation, $submission);
        $validated = $request->validate([
            'document' => ['required', 'file', 'max:10240'],
        ]);
        $file = $validated['document'];
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = ['pdf', 'eml', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'doc', 'docx'];

        if (! in_array($extension, $allowed, true)) {
            return back()->withErrors(['document' => 'Upload a PDF, email file, image, or text document.']);
        }

        $mime = (string) $file->getMimeType();

        if (in_array($mime, ['text/html', 'image/svg+xml', 'application/x-php', 'text/x-php'], true)) {
            return back()->withErrors(['document' => 'That file type cannot be stored.']);
        }

        $name = Str::ulid().'.'.$extension;
        $path = $file->storeAs('underwriter-enquiries/'.$submission->id, $name, 'local');
        UnderwriterDocument::query()->create([
            'brand_id' => $quotation->brand_id,
            'underwriter_submission_id' => $submission->id,
            'quotation_id' => $quotation->id,
            'uploaded_by' => auth()->id(),
            'original_name' => $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime' => $mime,
            'size' => $file->getSize() ?: 0,
        ]);
        $activity->record($quotation, 'submission.document', 'Correspondence was stored on the underwriter enquiry.', $quotation->customer_id, [
            'email_sent' => false,
            'original_name' => $file->getClientOriginalName(),
        ]);

        return back()->with('status', 'Correspondence stored for this enquiry.');
    }

    public function downloadDocument(Quotation $quotation, UnderwriterSubmission $submission, UnderwriterDocument $document): StreamedResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($submission->quotation_id === $quotation->id, 404);
        abort_unless($document->underwriter_submission_id === $submission->id && $document->quotation_id === $quotation->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->original_name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function export(Quotation $quotation, UnderwriterSubmission $submission, UnderwriterSubmissionService $submissions): Response
    {
        $this->authorize('view', $quotation);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($this->workflow->usesUnderwriterPanel($quotation), 404);
        abort_unless($submission->quotation_id === $quotation->id, 404);

        return response($submissions->export($submission), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$quotation->reference.'-submission.txt"',
        ]);
    }

    private function guard(Quotation $quotation): void
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($this->workflow->usesUnderwriterPanel($quotation), 404);
    }

    private function owned(Quotation $quotation, UnderwriterSubmission $submission): void
    {
        $this->guard($quotation);
        abort_unless($submission->quotation_id === $quotation->id, 404);
    }
}
