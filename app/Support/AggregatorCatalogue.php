<?php

namespace App\Support;

/**
 * Searchable names for a manually recorded aggregator quotation.
 */
class AggregatorCatalogue
{
    public function notListed(): string
    {
        return (string) config('aggregator_insurers.not_listed', 'Not Listed');
    }

    /**
     * @return list<array{name: string, search: string}>
     */
    public function options(): array
    {
        $options = [];

        foreach (config('aggregator_insurers.insurers', []) as $insurer) {
            $name = trim((string) ($insurer['name'] ?? ''));

            if ($name === '' || strcasecmp($name, $this->notListed()) === 0) {
                continue;
            }

            $aliases = array_filter(array_map(
                fn (mixed $alias): string => trim((string) $alias),
                is_array($insurer['aliases'] ?? null) ? $insurer['aliases'] : [],
            ));
            $options[$name] = [
                'name' => $name,
                'search' => strtolower($name.' '.implode(' ', $aliases)),
            ];
        }

        $listed = array_values($options);
        $listed[] = [
            'name' => $this->notListed(),
            'search' => strtolower($this->notListed()),
        ];

        return $listed;
    }

    public function contains(string $name): bool
    {
        foreach ($this->options() as $option) {
            if (strcasecmp($option['name'], trim($name)) === 0) {
                return true;
            }
        }

        return false;
    }

    public function isNotListed(string $name): bool
    {
        return strcasecmp(trim($name), $this->notListed()) === 0;
    }

    public function customNameFromNotes(?string $notes): ?string
    {
        if ($notes === null || trim($notes) === '') {
            return null;
        }

        if (preg_match('/insurer\s*:\s*([^\r\n.]{2,120})/iu', $notes, $match) !== 1) {
            return null;
        }

        $name = trim($match[1], " \t\"'");

        if ($name === '' || $this->isNotListed($name)) {
            return null;
        }

        return $name;
    }
}
