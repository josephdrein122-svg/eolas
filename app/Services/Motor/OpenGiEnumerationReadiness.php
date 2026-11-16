<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;

/**
 * Live Open GI Motor lists that must be stored before getQuote.
 * An empty lookup stays visible. It is not treated as a finished question.
 */
class OpenGiEnumerationReadiness
{
    public function __construct(
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesSettings $settings,
    ) {}

    /**
     * @return list<string>
     */
    public function blockers(Brand $brand): array
    {
        if ($this->settings->environment() !== 'live') {
            return [];
        }

        $blockers = [];

        foreach ($this->requiredLists() as $item) {
            if ($this->available($brand, $item['list'], $item['path'])) {
                continue;
            }

            $blockers[] = $item['label'].' uses '.$item['list'].' on '.$item['path'].'. The Live list is not stored, so a Live quotation is not sent.';
        }

        return $blockers;
    }

    /**
     * @return list<string>
     */
    public function notes(Brand $brand): array
    {
        if ($this->settings->environment() !== 'live') {
            return [];
        }

        $notes = [];

        foreach ($this->conditionalLists() as $item) {
            if ($this->available($brand, $item['list'], $item['path'])) {
                continue;
            }

            $notes[] = $item['label'].' uses '.$item['list'].' on '.$item['path'].'. The Live list is not stored. An answer cannot be sent until that list is retrieved.';
        }

        return $notes;
    }

    private function available(Brand $brand, string $list, string $path): bool
    {
        if ($path !== '' && $this->enumerations->providerFieldOptions($brand, 'Motor', $path) !== []) {
            return true;
        }

        return $list !== '' && $this->enumerations->providerOptions($brand, 'Motor', $list) !== [];
    }

    /**
     * Schema-optional questions that stay on the Open GI form.
     * A Live quotation stays blocked while their lists are empty.
     *
     * @return list<array{label: string, list: string, path: string}>
     */
    private function requiredLists(): array
    {
        return [
            ['label' => 'Title', 'list' => 'uQRTL', 'path' => 'Person/Title'],
            ['label' => 'Gender', 'list' => 'UQR25', 'path' => 'Person/Gender'],
            ['label' => 'Licence country', 'list' => 'UQR43', 'path' => 'Person/LicCountry'],
            ['label' => 'Licence duration unit', 'list' => 'UQR29', 'path' => 'Person/LicUnit'],
            ['label' => 'Residency duration unit', 'list' => 'UQR29', 'path' => 'Person/ResUnit'],
            ['label' => 'No-claims bonus country', 'list' => 'UQR43', 'path' => 'Vehicle/NCBCountry'],
            ['label' => 'No-claims bonus type', 'list' => 'UQR44', 'path' => 'Vehicle/NCBType'],
            ['label' => 'No-claims bonus protection', 'list' => 'UQR19', 'path' => 'Vehicle/NCBProtected'],
        ];
    }

    /**
     * Conditional questions. An unanswered value is omitted. An answer without a stored code stays blocked.
     *
     * @return list<array{label: string, list: string, path: string}>
     */
    private function conditionalLists(): array
    {
        return [
            ['label' => 'Claim type', 'list' => 'UQR18', 'path' => 'Person/Incident/ClmType'],
            ['label' => 'Conviction offence', 'list' => 'UQR15', 'path' => 'Person/Conviction/OffenceCode'],
            ['label' => 'Alarm fitted by', 'list' => 'UQR37', 'path' => 'Vehicle/AlarmSecurityFitted'],
            ['label' => 'Immobiliser fitted by', 'list' => 'UQR37', 'path' => 'Vehicle/ImmobSecurityFitted'],
            ['label' => 'Tracker fitted by', 'list' => 'UQR37', 'path' => 'Vehicle/TrackerSecurityFitted'],
        ];
    }
}
