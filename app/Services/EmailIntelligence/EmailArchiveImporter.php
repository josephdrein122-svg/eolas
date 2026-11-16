<?php

namespace App\Services\EmailIntelligence;

use App\Models\EmailImportBatch;
use App\Models\ImportedEmail;
use App\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class EmailArchiveImporter
{
    public function __construct(
        private EmailFileParser $parser,
        private EmailIntelligenceService $intelligence,
        private NullAttachmentScanner $scanner,
        private RetentionPolicy $retention,
    ) {}

    public function process(string $batchId): void
    {
        $batch = EmailImportBatch::query()->find($batchId);

        if (! $batch instanceof EmailImportBatch || $batch->stored_path === null) {
            return;
        }

        Context::add('brand_id', $batch->brand_id);
        $batch->forceFill(['status' => 'processing'])->save();
        $notes = [];
        $counts = [
            'uploaded' => 0,
            'processed' => 0,
            'classified' => 0,
            'needs_review' => 0,
            'duplicates' => 0,
            'unsupported' => 0,
            'errors' => 0,
        ];

        try {
            $files = $this->collectedFiles($batch->stored_path, $notes);
            $counts['uploaded'] = count($files);
            $actor = $batch->user_id ? User::query()->find($batch->user_id) : null;
            $days = $this->retention->periodDays();

            foreach ($files as $file) {
                $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

                if (! in_array($extension, ['eml', 'mbox'], true)) {
                    $counts['unsupported']++;
                    $notes[] = $file['name'].' was not imported. Outlook .msg and other formats are not parsed.';

                    continue;
                }

                $raw = Storage::disk('local')->get($file['path']);

                if (! is_string($raw)) {
                    $counts['errors']++;
                    $notes[] = $file['name'].' could not be read.';

                    continue;
                }

                if (strlen($raw) > (int) config('eolas_ai.import.max_message_bytes')) {
                    $counts['errors']++;
                    $notes[] = $file['name'].' is larger than the message limit.';

                    continue;
                }

                $scan = $this->scanner->scan($file['path']);
                if ($scan['status'] !== 'clean') {
                    $notes[] = $file['name'].': '.$scan['note'];
                }

                $messages = $extension === 'mbox' ? $this->parser->parseMbox($raw) : [$this->parser->parseEml($raw)];

                foreach ($messages as $message) {
                    if (trim((string) $message['body']) === '') {
                        $counts['errors']++;
                        $notes[] = $file['name'].' had no readable message body.';

                        continue;
                    }

                    $before = ImportedEmail::query()->count();
                    $stored = $this->intelligence->import($message, 'file', $actor instanceof User ? $actor : null);

                    if (ImportedEmail::query()->count() === $before) {
                        $counts['duplicates']++;
                    } else {
                        $counts['processed']++;
                        $counts['classified']++;
                        $counts['needs_review']++;

                        if ($days) {
                            $stored->forceFill(['retain_until' => now()->addDays($days)->toDateString()])->save();
                        }
                    }

                }
            }

            $batch->forceFill([
                ...$counts,
                'verified_records' => 0,
                'status' => 'completed',
                'notes' => array_values(array_unique($notes)),
            ])->save();
        } catch (\Throwable $exception) {
            $batch->forceFill([
                'status' => 'failed',
                'errors' => $counts['errors'] + 1,
                'notes' => array_merge($notes, ['The import stopped: '.$exception->getMessage()]),
            ])->save();
        }
    }

    /**
     * @param  list<string>  $notes
     * @return list<array{name: string, path: string}>
     */
    private function collectedFiles(string $directory, array &$notes): array
    {
        $files = [];

        foreach (Storage::disk('local')->files($directory) as $path) {
            $name = basename($path);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($extension === 'zip') {
                array_push($files, ...$this->extractZip($path, $directory, $notes));

                continue;
            }

            $files[] = ['name' => $name, 'path' => $path];
        }

        return array_slice($files, 0, (int) config('eolas_ai.import.max_files'));
    }

    /**
     * @param  list<string>  $notes
     * @return list<array{name: string, path: string}>
     */
    private function extractZip(string $path, string $directory, array &$notes): array
    {
        $absolute = Storage::disk('local')->path($path);
        $destination = $directory.'/unpacked-'.Str::ulid();
        Storage::disk('local')->makeDirectory($destination);
        $root = Storage::disk('local')->path($destination);
        $zip = new ZipArchive;

        if ($zip->open($absolute) !== true) {
            $notes[] = basename($path).' could not be opened as a ZIP archive.';

            return [];
        }

        $extracted = [];
        $total = 0;
        $limit = (int) config('eolas_ai.import.max_uncompressed_bytes');

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->getNameIndex($index);

            if (! is_string($entry) || str_ends_with($entry, '/')) {
                continue;
            }

            if ($this->unsafePath($entry)) {
                $notes[] = 'A ZIP entry was rejected because its path was not safe.';
                $zip->close();

                return [];
            }

            $stat = $zip->statIndex($index);
            $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            $total += $size;

            if ($total > $limit) {
                $notes[] = basename($path).' was rejected because the uncompressed size exceeds the limit.';
                $zip->close();

                return [];
            }

            $contents = $zip->getFromIndex($index);

            if (! is_string($contents)) {
                continue;
            }

            $safeName = Str::ulid().'-'.basename($entry);
            $relative = $destination.'/'.$safeName;
            Storage::disk('local')->put($relative, $contents);
            $written = Storage::disk('local')->path($relative);

            if (! str_starts_with($written, $root)) {
                Storage::disk('local')->delete($relative);
                $notes[] = 'A ZIP entry was rejected because it escaped the import folder.';
                $zip->close();

                return [];
            }

            $extracted[] = ['name' => basename($entry), 'path' => $relative];
        }

        $zip->close();

        return $extracted;
    }

    private function unsafePath(string $entry): bool
    {
        if (str_contains($entry, "\0") || str_starts_with($entry, '/') || str_contains($entry, '\\') || str_contains($entry, '..')) {
            return true;
        }

        return preg_match('/^[A-Za-z]:/', $entry) === 1;
    }
}
