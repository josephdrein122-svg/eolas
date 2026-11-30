<?php

namespace App\Support;

use App\Models\UnderwriterContact;

/**
 * Resolves one active directory contact id per organisation name for the current brand.
 */
class UnderwriterContactLookup
{
    /** @var array<string, string>|null */
    private ?array $ids = null;

    public function idFor(string $insurer): ?string
    {
        $key = strtolower(trim($insurer));

        if ($key === '') {
            return null;
        }

        return $this->ids()[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function ids(): array
    {
        if ($this->ids !== null) {
            return $this->ids;
        }

        $this->ids = UnderwriterContact::query()
            ->select(['underwriter_contacts.id', 'underwriter_organisations.name'])
            ->join('underwriter_organisations', 'underwriter_organisations.id', '=', 'underwriter_contacts.underwriter_organisation_id')
            ->where('underwriter_contacts.status', 'active')
            ->where('underwriter_organisations.status', 'active')
            ->orderBy('underwriter_contacts.id')
            ->get()
            ->mapWithKeys(fn (UnderwriterContact $contact): array => [
                strtolower((string) $contact->getAttribute('name')) => (string) $contact->id,
            ])
            ->all();

        return $this->ids;
    }
}
