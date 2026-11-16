<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Models\Brand;

/**
 * Motor lists named by HostedQuoteRiskMotor.xsd.
 * The request format is getList by list name. The values themselves are not in the schema.
 */
class MotorEnumerationCatalogue
{
    /**
     * @return list<array{vt_name: string, abi: ?string, label: string, field_path: string, fixture_name: ?string}>
     */
    public function targets(): array
    {
        return [
            ['vt_name' => 'UQR08', 'abi' => '27', 'label' => 'Vehicle owner and keeper', 'field_path' => 'Vehicle/Owner', 'fixture_name' => null],
            ['vt_name' => 'UQR33', 'abi' => '15', 'label' => 'Overnight vehicle location', 'field_path' => 'Vehicle/NightLocation', 'fixture_name' => null],
            ['vt_name' => 'UQR30', 'abi' => '2', 'label' => 'Cover type', 'field_path' => 'Vehicle/CoverType', 'fixture_name' => null],
            ['vt_name' => 'UQR32', 'abi' => '109', 'label' => 'Fuel type', 'field_path' => 'Vehicle/FuelType', 'fixture_name' => null],
            ['vt_name' => 'UQR35', 'abi' => '55', 'label' => 'Occupation', 'field_path' => 'Person/Occupation/OccType', 'fixture_name' => 'uQR35'],
            ['vt_name' => 'UQR07', 'abi' => '56', 'label' => 'Employment status', 'field_path' => 'Person/Occupation/EmpStat', 'fixture_name' => null],
            ['vt_name' => 'UQR05', 'abi' => '20', 'label' => 'Licence type', 'field_path' => 'Person/LicType', 'fixture_name' => null],
            ['vt_name' => 'UQR17', 'abi' => '6', 'label' => 'Marital status', 'field_path' => 'Person/MaritalStatus', 'fixture_name' => null],
            ['vt_name' => 'UQR19', 'abi' => '100', 'label' => 'Yes or no disclosures', 'field_path' => 'Vehicle/Modified', 'fixture_name' => null],
            ['vt_name' => 'UQR15', 'abi' => null, 'label' => 'Offence code', 'field_path' => 'Person/Conviction/OffenceCode', 'fixture_name' => null],
            ['vt_name' => 'UQR18', 'abi' => '22', 'label' => 'Claim type', 'field_path' => 'Person/Incident/ClmType', 'fixture_name' => null],
            ['vt_name' => 'UQR28', 'abi' => null, 'label' => 'Incident type', 'field_path' => 'Person/Incident/IncidentType', 'fixture_name' => null],
            ['vt_name' => 'UQR99', 'abi' => '86', 'label' => 'Modification description', 'field_path' => 'Vehicle/Modification/Description', 'fixture_name' => null],
            ['vt_name' => 'UQR26', 'abi' => null, 'label' => 'Vehicle make', 'field_path' => 'Vehicle/Make', 'fixture_name' => null],
            ['vt_name' => 'uQRTL', 'abi' => null, 'label' => 'Title', 'field_path' => 'Person/Title', 'fixture_name' => null],
        ];
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->targets(), 'vt_name');
    }

    /**
     * @return array{vt_name: string, abi: ?string, label: string, field_path: string, fixture_name: ?string}|null
     */
    public function find(string $listName): ?array
    {
        foreach ($this->targets() as $target) {
            if ($target['vt_name'] === $listName) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @return list<array{vt_name: string, abi: ?string, label: string, field_path: string, fixture_name: ?string, request: string, values_stored: bool, fixture_stored: bool}>
     */
    public function status(Brand $brand, HostedQuotesEnumerationService $enumerations): array
    {
        $rows = [];

        foreach ($this->targets() as $target) {
            $rows[] = [
                ...$target,
                'request' => 'getListByName',
                'values_stored' => $enumerations->providerOptions($brand, 'Motor', $target['vt_name']) !== [],
                'fixture_stored' => is_string($target['fixture_name'])
                    && $enumerations->activeOptions($brand, 'Motor', $target['fixture_name']) !== []
                    && $enumerations->providerOptions($brand, 'Motor', $target['fixture_name']) === [],
            ];
        }

        return $rows;
    }

    /**
     * Prepared one-list retrievals. This reports stored provider values and does not request them.
     *
     * @return list<array{vt_name: string, label: string, retrieved: bool, count: int, refreshed_at: ?string, status: string, error: ?string, values: list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>}>
     */
    public function retrievalQueue(Brand $brand, HostedQuotesEnumerationService $enumerations): array
    {
        $rows = [];

        foreach (HostedQuotesSingleUsePermit::QUEUE as $name) {
            $target = $this->find($name);
            $summary = $enumerations->providerSummary($brand, 'Motor', $name);
            $rows[] = [
                'vt_name' => $name,
                'label' => is_array($target) ? $target['label'] : $name,
                'retrieved' => $summary['retrieved'],
                'count' => $summary['count'],
                'refreshed_at' => $summary['refreshed_at'],
                'status' => $summary['status'],
                'error' => $summary['error'],
                'values' => $summary['values'],
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function pendingRetrievals(): array
    {
        return array_values(array_filter(
            HostedQuotesSingleUsePermit::QUEUE,
            fn (string $name): bool => $name !== 'UQR08',
        ));
    }
}
