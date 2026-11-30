<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Models\Insurer;
use App\Models\InsurerMatrixEntry;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Insurer choices for underwriting forms.
 * Demonstration catalogue records stay out of the list unless a scheme is already linked to one.
 */
class LinkableInsurers
{
    /**
     * @return list<array{value: string, label: string}>
     */
    public function options(?string $selectedId = null): array
    {
        $labels = InsurerMatrixEntry::query()
            ->orderBy('name')
            ->get(['name', 'insurer_label'])
            ->map(fn (InsurerMatrixEntry $entry): string => trim((string) ($entry->insurer_label ?: $entry->name)))
            ->filter()
            ->unique(fn (string $label): string => mb_strtolower($label))
            ->sort()
            ->values();

        $insurers = Insurer::query()->orderBy('name')->get();
        $options = [];
        $used = [];

        foreach ($labels as $label) {
            $matches = $insurers->filter(
                fn (Insurer $insurer): bool => strcasecmp($insurer->name, $label) === 0 && ! $this->isDemonstration($insurer),
            );

            if ($matches->count() === 1) {
                $insurer = $matches->first();
                $options[] = ['value' => $insurer->id, 'label' => $label];
                $used[$insurer->id] = true;

                continue;
            }

            $options[] = ['value' => 'label:'.$label, 'label' => $label];
        }

        foreach ($insurers as $insurer) {
            if (isset($used[$insurer->id])) {
                continue;
            }

            if ($this->isDemonstration($insurer) && $insurer->id !== $selectedId) {
                continue;
            }

            $options[] = ['value' => $insurer->id, 'label' => $insurer->name];
        }

        usort($options, fn (array $left, array $right): int => strcasecmp($left['label'], $right['label']));

        return $options;
    }

    public function resolve(?string $value, ?string $currentId = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (str_starts_with($value, 'label:')) {
            $label = trim(substr($value, 6));

            if (! $this->matrixHasLabel($label)) {
                throw ValidationException::withMessages([
                    'insurer_id' => 'Choose an insurer recorded on this broker’s matrix.',
                ]);
            }

            return $this->matchOrCreate($label)->id;
        }

        $insurer = Insurer::query()->find($value);

        if (! $insurer instanceof Insurer) {
            throw ValidationException::withMessages([
                'insurer_id' => 'Choose an insurer recorded for this broker.',
            ]);
        }

        if ($this->isDemonstration($insurer) && $insurer->id !== $currentId) {
            throw ValidationException::withMessages([
                'insurer_id' => 'Choose an insurer recorded for this broker.',
            ]);
        }

        return $insurer->id;
    }

    public function isDemonstration(Insurer $insurer): bool
    {
        return str_starts_with((string) $insurer->code, 'DEMO-')
            || str_starts_with(strtolower($insurer->name), 'demonstration ');
    }

    private function matrixHasLabel(string $label): bool
    {
        if ($label === '') {
            return false;
        }

        return InsurerMatrixEntry::query()
            ->get(['name', 'insurer_label'])
            ->contains(fn (InsurerMatrixEntry $entry): bool => strcasecmp(trim((string) ($entry->insurer_label ?: $entry->name)), $label) === 0);
    }

    private function matchOrCreate(string $label): Insurer
    {
        $matches = Insurer::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($label)])
            ->get()
            ->reject(fn (Insurer $insurer): bool => $this->isDemonstration($insurer));

        if ($matches->count() > 1) {
            throw ValidationException::withMessages([
                'insurer_id' => 'More than one insurer record uses that name. Choose the record directly.',
            ]);
        }

        if ($matches->count() === 1) {
            return $matches->first();
        }

        return Insurer::query()->create([
            'name' => $label,
            'code' => $this->code($label),
            'status' => RecordStatus::Active,
        ]);
    }

    private function code(string $label): string
    {
        $base = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii($label))));
        $base = substr($base !== '' ? $base : 'INSURER', 0, 16);
        $code = $base;
        $suffix = 2;

        while (Insurer::query()->where('code', $code)->exists()) {
            $code = substr($base, 0, 14).$suffix;
            $suffix++;
        }

        return $code;
    }
}
