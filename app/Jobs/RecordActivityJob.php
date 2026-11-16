<?php

namespace App\Jobs;

use App\Models\Activity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;

class RecordActivityJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 15, 30];

    /**
     * @param  array<string, mixed>  $properties
     */
    public function __construct(
        public string $brandId,
        public ?string $customerId,
        public string $event,
        public string $description,
        public string $subjectType,
        public string $subjectId,
        public array $properties,
        public ?string $causerId,
    ) {}

    public function handle(): void
    {
        [$description, $properties] = $this->fitted($this->description, $this->properties);

        try {
            $this->store($description, $properties);
        } catch (QueryException $exception) {
            if (! $this->tooLong($exception)) {
                throw $exception;
            }

            [$description, $properties] = $this->fitted($this->description, $properties);
            $this->store('The full activity text is stored in properties.', $properties);
        }
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function fitted(string $description, array $properties): array
    {
        if (mb_strlen($description) <= 255) {
            return [$description, $properties];
        }

        if (! array_key_exists('detail', $properties)) {
            $properties['detail'] = $description;
        } else {
            $properties['description_full'] = $description;
        }

        return ['The full activity text is stored in properties.', $properties];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function store(string $description, array $properties): void
    {
        Activity::withoutGlobalScopes()->create([
            'brand_id' => $this->brandId,
            'customer_id' => $this->customerId,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'event' => $this->event,
            'description' => $description,
            'properties' => $properties,
            'causer_id' => $this->causerId,
            'occurred_at' => now(),
        ]);
    }

    private function tooLong(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, '1406') || str_contains($message, 'Data too long') || str_contains($message, 'right truncated');
    }
}
