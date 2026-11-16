<?php

namespace App\Services\Quotes;

/**
 * A section is complete only when every required question that currently applies has an answer.
 */
class QuoteSectionCompletion
{
    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     */
    public function complete(array $fields, array $values): bool
    {
        $required = 0;

        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'hidden' || ! is_string($field['name'] ?? null)) {
                continue;
            }

            if (! $this->applies($field, $values) || ! $this->required($field, $values)) {
                continue;
            }

            $required++;

            if (trim((string) ($values[$field['name']] ?? '')) === '') {
                return false;
            }
        }

        return $required > 0;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array{0: int, 1: int}
     */
    public function counts(array $fields, array $values): array
    {
        $required = 0;
        $done = 0;

        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'hidden' || ! is_string($field['name'] ?? null)) {
                continue;
            }

            if (! $this->applies($field, $values) || ! $this->required($field, $values)) {
                continue;
            }

            $required++;

            if (trim((string) ($values[$field['name']] ?? '')) !== '') {
                $done++;
            }
        }

        return [$done, $required];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    private function applies(array $field, array $values): bool
    {
        $show = $field['show_when'] ?? null;

        if (! is_array($show) || ! isset($show['field'], $show['value'])) {
            return true;
        }

        return $this->answerShown($values[$show['field']] ?? '', (string) $show['value']);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    private function required(array $field, array $values): bool
    {
        foreach ($field['complete_rules'] ?? $field['rules'] ?? [] as $rule) {
            if ($rule === 'required') {
                return true;
            }

            if (is_string($rule) && str_starts_with($rule, 'required_if:')) {
                $parts = explode(',', substr($rule, strlen('required_if:')), 2);
                $other = $parts[0] ?? '';
                $expected = $parts[1] ?? '';

                if ($this->answerShown($values[$other] ?? '', $expected)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function answerShown(mixed $actual, string $expected): bool
    {
        $actual = is_string($actual) ? $actual : '';

        return $actual === $expected || ($expected === 'yes' && $actual === 'Y');
    }
}
