<?php

namespace App\Http\Controllers;

use App\Enums\ESignPackStatus;
use App\Models\Document;
use App\Models\ESignAccessToken;
use App\Models\ESignPack;
use App\Services\Underwriting\ESignSigning;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ESignReviewController extends Controller
{
    public function __construct(private ESignSigning $signing) {}

    public function show(Request $request, string $token): View
    {
        $this->secure($request);
        $access = $this->openToken($token);

        if (! $access instanceof ESignAccessToken || ! $this->signing->customerCanOpen($access)) {
            return view('esign.unavailable', [
                'reason' => $this->signing->unavailableReason($access),
                'title' => 'Document review',
            ]);
        }

        if ($request->session()->get('esign.access') !== $access->id) {
            $request->session()->regenerate();
            $request->session()->put('esign.access', $access->id);
        }

        $this->signing->admit($access, (string) $request->ip(), (string) $request->userAgent());
        $pack = $this->signing->pack($access);

        return view('esign.review', [
            'token' => $token,
            'pack' => $pack,
            'review' => $this->signing->customerReview($pack, $token),
            'title' => 'Review and Accept Your Insurance Proposal',
            'quoteLogo' => 'brand/all-sport.png',
            'quoteLogoAlt' => 'All Sport Insurance',
            'brandColour' => $pack->quotation?->brand?->primary_colour ?: '#1f4b5a',
        ]);
    }

    public function verify(Request $request, string $token): RedirectResponse
    {
        $this->secure($request);

        return redirect()->route('esign.review', ['token' => $token]);
    }

    public function document(Request $request, string $token, string $document): StreamedResponse
    {
        $this->secure($request);
        $access = $this->openToken($token);

        if (! $access instanceof ESignAccessToken || $request->session()->get('esign.access') !== $access->id || ! $this->signing->customerCanOpen($access)) {
            abort(404);
        }

        try {
            $file = $this->signing->document($access, $document);
        } catch (ValidationException) {
            abort(404);
        }

        $name = str_ends_with(strtolower($file->name), '.pdf') || $file->mime === 'image/png'
            ? $file->name
            : $file->name.'.pdf';

        return Storage::disk($file->disk)->response(
            $file->path,
            $name,
            ['Content-Type' => $file->mime ?: 'application/pdf'],
            $request->query('view') === '1' ? 'inline' : 'attachment',
        );
    }

    public function acceptance(Request $request): StreamedResponse
    {
        $this->secure($request);
        $grant = $request->session()->get('esign.acceptance');

        if (! is_array($grant) || (int) ($grant['expires'] ?? 0) < now()->getTimestamp()) {
            abort(404);
        }

        $pack = ESignPack::query()->withoutGlobalScopes()->find($grant['pack_id'] ?? null);
        $documentId = is_string($grant['document_id'] ?? null) ? $grant['document_id'] : '';

        if (! $pack instanceof ESignPack || $pack->status !== ESignPackStatus::Signed || $pack->signed_document_id !== $documentId) {
            abort(404);
        }

        $file = Document::query()->withoutGlobalScopes()->whereKey($documentId)->where('brand_id', $pack->brand_id)->first();

        if (! $file instanceof Document || $file->disk !== 'local' || str_contains($file->path, '..')) {
            abort(404);
        }

        return Storage::disk($file->disk)->download($file->path, 'Signed Insurance Proposal Acceptance.pdf');
    }

    public function sign(Request $request, string $token): View
    {
        $this->secure($request);
        $access = $this->authorisedToken($request, $token);
        $validated = $request->validate([
            'reviewed_proposal' => ['accepted'],
            'reviewed_statement' => ['accepted'],
            'reviewed_ipid' => ['accepted'],
            'declaration_accepted' => ['accepted'],
            'signatory_name' => ['required', 'string', 'min:2', 'max:120'],
            'signature' => ['required', 'string', 'max:600000'],
        ]);

        $pack = $this->signing->sign($access, $validated['signatory_name'], $validated['signature'], [
            'reviewed_proposal' => true,
            'reviewed_statement' => true,
            'reviewed_ipid' => true,
            'declaration_accepted' => true,
        ], (string) $request->ip());
        $request->session()->put('esign.acceptance', [
            'pack_id' => $pack->id,
            'document_id' => $pack->signed_document_id,
            'expires' => now()->addMinutes(30)->getTimestamp(),
        ]);
        $request->session()->forget('esign.access');
        $this->signing->recordCompletion($pack, (string) $request->ip());

        return view('esign.complete', [
            'pack' => $pack,
            'download' => route('esign.acceptance'),
            'localTest' => ($pack->evidence['local_test_acceptance'] ?? false) === true,
            'title' => 'Proposal accepted',
            'quoteLogo' => 'brand/all-sport.png',
            'quoteLogoAlt' => 'All Sport Insurance',
            'brandColour' => '#1f4b5a',
        ]);
    }

    public function correction(Request $request, string $token): View
    {
        $this->secure($request);
        $access = $this->authorisedToken($request, $token);
        $validated = $request->validate([
            'reason' => ['required', 'in:details_incorrect,assisted_signature'],
        ]);
        $pack = $this->signing->correct($access, $validated['reason'], (string) $request->ip());
        $request->session()->forget('esign.access');

        return view('esign.complete', [
            'pack' => $pack,
            'stopped' => true,
            'title' => 'Signing stopped',
            'quoteLogo' => 'brand/all-sport.png',
            'quoteLogoAlt' => 'All Sport Insurance',
            'brandColour' => '#1f4b5a',
        ]);
    }

    private function secure(Request $request): void
    {
        if (! app()->environment(['local', 'testing']) && ! $request->secure()) {
            abort(400, 'Use a secure connection.');
        }
    }

    private function openToken(string $token): ?ESignAccessToken
    {
        return $this->signing->locate($token);
    }

    private function authorisedToken(Request $request, string $token): ESignAccessToken
    {
        $access = $this->openToken($token);

        if (! $access instanceof ESignAccessToken || $request->session()->get('esign.access') !== $access->id || $access->verified_at === null || ! $this->signing->customerCanOpen($access)) {
            throw ValidationException::withMessages([
                'code' => 'Open the signing link before continuing.',
            ]);
        }

        return $access;
    }
}
