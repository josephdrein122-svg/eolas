<?php

namespace App\Services\EmailIntelligence;

use App\Models\EmailImportBatch;
use App\Models\ImportedEmail;
use App\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class HistoricalFolderImporter
{
    public function __construct(
        private EmailFileParser $parser,
        private EmailIntelligenceService $intelligence,
        private CorrespondenceObservation $observations,
        private CorrespondencePdfPass $pdfs,
        private RetentionPolicy $retention,
    ) {}

    /**
     * @return array{discovered: int, parsed: int, duplicates: int, unsupported: int, errors: int}
     */
    public function import(?User $actor): array
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return ['discovered' => 0, 'parsed' => 0, 'duplicates' => 0, 'unsupported' => 0, 'errors' => 1];
        }

        $folder = $this->folder();

        if ($folder === null) {
            return ['discovered' => 0, 'parsed' => 0, 'duplicates' => 0, 'unsupported' => 0, 'errors' => 1];
        }

        $batch = EmailImportBatch::query()->create([
            'brand_id' => $brandId,
            'user_id' => $actor?->id,
            'status' => 'processing',
            'stored_path' => null,
            'notes' => ['historical-mailbox'],
        ]);

        $counts = ['discovered' => 0, 'parsed' => 0, 'duplicates' => 0, 'unsupported' => 0, 'errors' => 0];
        $files = $this->files($folder);
        $counts['discovered'] = count($files);
        $limit = (int) config('eolas_ai.mailbox_max_files', 2000);
        $days = $this->retention->periodDays();

        foreach (array_slice($files, 0, $limit) as $file) {
            $extension = strtolower($file->getExtension());

            if ($extension === 'msg' || $extension !== 'eml') {
                $counts['unsupported']++;

                continue;
            }

            $raw = file_get_contents($file->getPathname());

            if (! is_string($raw) || $raw === '') {
                $counts['errors']++;

                continue;
            }

            if (strlen($raw) > (int) config('eolas_ai.import.max_message_bytes')) {
                $counts['errors']++;

                continue;
            }

            $storedCopy = 'email-imports/'.$brandId.'/mailbox/'.hash('sha256', $raw).'.eml';

            if (! Storage::disk('local')->exists($storedCopy) && Storage::disk('local')->put($storedCopy, $raw) === false) {
                $counts['errors']++;

                continue;
            }

            try {
                $message = $this->parser->parseEml($raw);
            } catch (\Throwable) {
                $counts['errors']++;

                continue;
            }

            if (trim((string) ($message['body'] ?? '')) === '') {
                $counts['errors']++;

                continue;
            }

            $before = ImportedEmail::query()->count();
            $stored = $this->intelligence->import($message, 'file', $actor);

            $freshBody = mb_substr(trim((string) $message['body']), 0, 20000);

            if (ImportedEmail::query()->count() === $before) {
                $counts['duplicates']++;

                if ($stored->import_status === 'imported' && str_contains($freshBody, '£') && ! str_contains($stored->body, '£')) {
                    $stored->forceFill(['body' => $freshBody])->save();
                }
            } else {
                $counts['parsed']++;

                if ($days) {
                    $stored->forceFill(['retain_until' => now()->addDays($days)->toDateString()])->save();
                }
            }

            $this->observations->record($stored->refresh(), (bool) ($message['forwarded'] ?? false));
            $this->pdfs->apply($stored->refresh(), $raw);
        }

        if (count($files) > $limit) {
            $counts['errors']++;
        }

        $batch->forceFill([
            'status' => 'completed',
            'uploaded' => $counts['discovered'],
            'processed' => $counts['parsed'],
            'classified' => $counts['parsed'],
            'needs_review' => $counts['parsed'],
            'duplicates' => $counts['duplicates'],
            'unsupported' => $counts['unsupported'],
            'errors' => $counts['errors'],
            'notes' => ['historical-mailbox'],
        ])->save();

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

        if ($real === false || ! is_dir($real)) {
            return null;
        }

        if (is_string($public) && str_starts_with($real, $public)) {
            return null;
        }

        return $real;
    }

    /**
     * @return list<SplFileInfo>
     */
    private function files(string $folder): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = $file;
            }
        }

        usort($files, fn (SplFileInfo $left, SplFileInfo $right): int => strcmp($left->getPathname(), $right->getPathname()));

        return $files;
    }
}
