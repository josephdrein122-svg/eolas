<?php

namespace App\Services\EmailIntelligence;

use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads text-based PDF attachments. A figure stays provisional until a reviewer verifies it.
 */
class CorrespondencePdfPass
{
    public function __construct(
        private EmailFileParser $parser,
        private PdfQuoteFinder $finder,
        private CorrespondenceInterpreter $interpreter,
        private CorrespondenceObservation $observations,
    ) {}

    /**
     * @return array{files: int, scanned: int, annual_candidates: int, newly_priced: int}
     */
    public function run(): array
    {
        $counts = ['files' => 0, 'scanned' => 0, 'annual_candidates' => 0, 'newly_priced' => 0];
        $folder = $this->folder();

        if ($folder === null) {
            return $counts;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || strtolower($file->getExtension()) !== 'eml') {
                continue;
            }

            $raw = file_get_contents($file->getPathname());

            if (! is_string($raw)) {
                continue;
            }

            $counts = $this->add($counts, $this->applyRaw($raw));
        }

        return $counts;
    }

    /**
     * @return array{files: int, scanned: int, annual_candidates: int, newly_priced: int}
     */
    public function applyRaw(string $raw): array
    {
        $counts = ['files' => 0, 'scanned' => 0, 'annual_candidates' => 0, 'newly_priced' => 0];
        $lower = strtolower($raw);

        if (! str_contains($raw, '%PDF') && ! str_contains($lower, 'application/pdf') && ! str_contains($lower, '.pdf')) {
            return $counts;
        }

        $message = $this->parser->parseEml($raw);
        $email = ImportedEmail::query()->where('external_message_id', $message['external_message_id'])->first();

        if (! $email instanceof ImportedEmail) {
            return $counts;
        }

        return $this->apply($email, $raw);
    }

    /**
     * @return array{files: int, scanned: int, annual_candidates: int, newly_priced: int}
     */
    public function apply(ImportedEmail $email, string $raw): array
    {
        $counts = ['files' => 1, 'scanned' => 0, 'annual_candidates' => 0, 'newly_priced' => 0];
        $this->fillRisk($email);
        $annual = [];
        $evidence = [];

        foreach ($this->parser->pdfAttachments($raw) as $pdf) {
            $inspection = $this->finder->inspect($pdf['name'], $pdf['bytes']);

            if ($inspection['scanned']) {
                $counts['scanned']++;
                $evidence[] = ['attachment' => $pdf['name'], 'scanned' => true, 'kind' => 'scan'];
            }

            foreach ($inspection['candidates'] as $candidate) {
                $evidence[] = $candidate;

                if ($candidate['kind'] === 'annual') {
                    $annual[$candidate['amount']] = $candidate;
                    $counts['annual_candidates']++;
                }
            }
        }

        if ($evidence === []) {
            return $counts;
        }

        $amount = count($annual) === 1 ? (string) array_key_first($annual) : null;
        $result = $this->observations->recordFromPdf($email, $amount, $evidence);

        if ($result === 'priced') {
            $counts['newly_priced']++;
        }

        return $counts;
    }

    private function fillRisk(ImportedEmail $email): void
    {
        $response = HistoricalMarketResponse::query()->where('imported_email_id', $email->id)->first();
        $quote = $response?->quote;

        if ($quote === null || $response->confirmation === 'verified') {
            return;
        }

        $decision = $this->interpreter->interpret($email->subject, $email->body);
        $risk = is_array($quote->risk) ? $quote->risk : [];
        $changed = false;

        foreach (['sporting_profession', 'vehicle_value', 'vehicle', 'driver_age', 'driving_experience', 'ncb_years', 'annual_mileage', 'cover_type', 'business_use', 'claims', 'convictions', 'location_area'] as $field) {
            if (($risk[$field] ?? null) === null && ($decision[$field] ?? null) !== null) {
                $risk[$field] = $decision[$field];
                $changed = true;
            }
        }

        if ($changed) {
            $quote->forceFill(['risk' => $risk])->save();
        }
    }

    /**
     * @param  array{files: int, scanned: int, annual_candidates: int, newly_priced: int}  $counts
     * @param  array{files: int, scanned: int, annual_candidates: int, newly_priced: int}  $addition
     * @return array{files: int, scanned: int, annual_candidates: int, newly_priced: int}
     */
    private function add(array $counts, array $addition): array
    {
        foreach ($addition as $key => $value) {
            $counts[$key] += $value;
        }

        return $counts;
    }

    private function folder(): ?string
    {
        $configured = trim((string) config('eolas_ai.historical_mailbox', ''));

        if ($configured === '') {
            return null;
        }

        $path = str_starts_with($configured, '/') ? $configured : base_path($configured);
        $real = realpath($path);
        $public = realpath(public_path());

        if ($real === false || ! is_dir($real) || (is_string($public) && str_starts_with($real, $public))) {
            return null;
        }

        return $real;
    }
}
