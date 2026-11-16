<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesRequestXml;

/**
 * Field-path getList documents for Motor risk elements whose XSD type requires an ABI list.
 * Building this list does not send a request.
 */
class MotorAbiFieldRequests
{
    public function __construct(private HostedQuotesRequestXml $xml) {}

    /**
     * @return list<array{question: string, path: string, vt_name: string, abi_list: string, request: string}>
     */
    public function prepared(bool $requestorConfigured = true, bool $brokerConfigured = true): array
    {
        $requests = [];
        $requestor = $requestorConfigured ? '[configured]' : '[not configured]';
        $broker = $brokerConfigured ? '[configured]' : '[not configured]';

        foreach ($this->fields() as $field) {
            $requests[] = [
                ...$field,
                'request' => $this->xml->listByField($requestor, 'Motor', $field['path'], $broker),
            ];
        }

        return $requests;
    }

    /**
     * Paths taken from HostedQuoteRiskMotor.xsd codeListType restrictions that name an abiListName.
     * OffenceCode (UQR15) and modification Description (UQR99) have a vtName only, so they are not included.
     *
     * @return list<array{question: string, path: string, vt_name: string, abi_list: string}>
     */
    public function fields(): array
    {
        return [
            ['question' => 'Registered owner', 'path' => 'Vehicle/Owner', 'vt_name' => 'UQR08', 'abi_list' => '27'],
            ['question' => 'Registered keeper', 'path' => 'Vehicle/Keeper', 'vt_name' => 'UQR08', 'abi_list' => '27'],
            ['question' => 'Cover', 'path' => 'Vehicle/CoverType', 'vt_name' => 'UQR30', 'abi_list' => '2'],
            ['question' => 'Fuel', 'path' => 'Vehicle/FuelType', 'vt_name' => 'UQR32', 'abi_list' => '109'],
            ['question' => 'Overnight parking', 'path' => 'Vehicle/NightLocation', 'vt_name' => 'UQR33', 'abi_list' => '15'],
            ['question' => 'Licence type', 'path' => 'Person/LicType', 'vt_name' => 'UQR05', 'abi_list' => '20'],
            ['question' => 'Employment status', 'path' => 'Person/Occupation/EmpStat', 'vt_name' => 'UQR07', 'abi_list' => '56'],
            ['question' => 'Marital status', 'path' => 'Person/MaritalStatus', 'vt_name' => 'UQR17', 'abi_list' => '6'],
            ['question' => 'Occupation', 'path' => 'Person/Occupation/OccType', 'vt_name' => 'UQR35', 'abi_list' => '55'],
            ['question' => 'Vehicle modified', 'path' => 'Vehicle/Modified', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Convictions', 'path' => 'Person/HasConvictions', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Claims or accidents', 'path' => 'Person/HasAccidents', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Insurance refused', 'path' => 'Policy/InsRefused', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Insurance cancelled', 'path' => 'Policy/InsCancelled', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Claim type', 'path' => 'Person/Incident/ClmType', 'vt_name' => 'UQR18', 'abi_list' => '22'],
        ];
    }

    /**
     * Usage questions and permitted drivers. Each path has its own ABI list in the schema.
     * These are not included in the original prepared ABI batch.
     *
     * @return list<array{question: string, path: string, vt_name: string, abi_list: string}>
     */
    public function followUp(): array
    {
        return [
            ['question' => 'Commuting', 'path' => 'Person/Commuting', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Personal business', 'path' => 'Person/PersonalBus', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Employer business', 'path' => 'Person/EmpBus', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Another person\'s business', 'path' => 'Person/AnothersBus', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Carriage of goods', 'path' => 'Person/CarriageOfGoods', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Extended use', 'path' => 'Person/ExtendedUse', 'vt_name' => 'UQR19', 'abi_list' => '100'],
            ['question' => 'Permitted drivers', 'path' => 'Vehicle/PermittedDrivers', 'vt_name' => 'UQR01', 'abi_list' => '134'],
            ['question' => 'Employer\'s business', 'path' => 'Person/Occupation/BusType', 'vt_name' => 'UQR38', 'abi_list' => '11'],
            ['question' => 'Full-time occupation', 'path' => 'Person/Occupation/FullPart', 'vt_name' => 'UQR19', 'abi_list' => '100'],
        ];
    }
}
