<?php

namespace App\Services\Motor;

/**
 * Facts read from HostedQuoteRiskMotor.xsd. This is not a Home schema and it
 * does not supply the list values themselves.
 */
class MotorSchemaReport
{
    /**
     * @return list<array{path: string, type: string, occurrence: string, list: string|null, abi_list: string|null, eolas: string|null, note: string}>
     */
    public function rows(): array
    {
        return [
            $this->row('Risk/Policy', 'Policy', 'Inside an unbounded choice', null, null, null, 'Policy is one branch of the Risk choice. It is not a separate required sibling of Person and Vehicle.'),
            $this->row('Risk/Person', 'Person', 'maxOccurs 5, inside the Risk choice', null, null, null, 'A risk can carry up to five Person elements.'),
            $this->row('Risk/Vehicle', 'Vehicle', 'Inside the Risk choice', null, null, null, 'Vehicle holds the car, its owner, keeper, cover and overnight location.'),
            $this->row('Vehicle/Registration', 'Registration', '0..1', null, null, 'registration', 'Present in the schema. The value is the registration text.'),
            $this->row('Vehicle/Make', 'VehicleMake', '0..1', 'UQR26', null, 'make', 'VehicleMake names UQR26 and has no ABI list. The lookup is prepared and has not been sent.'),
            $this->row('Vehicle/ABICode', 'ABICode', '0..1', null, null, null, 'An optional string for the vehicle ABI code. It is not a model name and it is not UQR26.'),
            $this->row('Vehicle/EstimatedValue', 'EstimatedValue', '0..1', null, null, 'vehicle_value', 'Present in the schema.'),
            $this->row('Vehicle/FuelType', 'FuelType', '0..1', 'UQR32', '109', 'fuel', 'List UQR32 is named by the schema. Its values are not stored.'),
            $this->row('Vehicle/EngineSize', 'EngineSize', '0..1', null, null, 'engine_size', 'Present in the schema.'),
            $this->row('Vehicle/Owner', 'Owner', '0..1', 'UQR08', '27', 'owner', 'The schema comment is "Who owns the vehicle". ABI list 27.'),
            $this->row('Vehicle/Keeper', 'Keeper', '0..1', 'UQR08', '27', 'keeper', 'The schema comment is "Who keeps the vehicle". ABI list 27.'),
            $this->row('Vehicle/NightLocation', 'NightLocation', '0..1', 'UQR33', '15', 'overnight_parking', 'The schema comment is where the vehicle is usually kept overnight.'),
            $this->row('Vehicle/CoverType', 'CoverType', '0..1', 'UQR30', '2', 'cover_type', 'ABI list 2.'),
            $this->row('Vehicle/NCBYears', 'NCBYears', '0..1', null, null, 'ncb_years', 'A string restriction. The NCB code lists are separate elements.'),
            $this->row('Vehicle/Modified', 'Modified', '0..1', 'UQR19', '100', null, 'Yes/no style list UQR19. Modification details are a repeating Modification element.'),
            $this->row('Person/Occupation/OccType', 'OccType', '0..1', 'UQR35', '55', 'occupation', 'The guide field path Person/Occupation/OccType matches this element.'),
            $this->row('Person/Occupation/EmpStat', 'EmpStat', '0..1', 'UQR07', '56', 'employment_status', 'ABI list 56.'),
            $this->row('Person/MaritalStatus', 'MaritalStatus', '0..1', 'UQR17', '6', 'marital_status', 'The question is present. List UQR17 has not been retrieved, so no code is offered.'),
            $this->row('Person/LicType', 'LicType', '0..1', 'UQR05', '20', 'licence_type', 'The licence element sits on Person. The exact Person path is LicType.'),
            $this->row('Person/PrivateMileage', 'PrivateMileage', '0..1', null, null, 'private_mileage', 'An integer. BusinessMileage is a separate element.'),
            $this->row('Person/BusinessMileage', 'BusinessMileage', '0..1', null, null, 'business_mileage', 'An integer. Annual mileage is not sent as either element.'),
            $this->row('Person/Medical', 'Medical', '0..1', null, null, null, 'Medical is a nested structure. The individual declarations are not mapped.'),
            $this->row('Policy/CoverDate', 'CoverDate', '0..1', null, null, 'inception_date', 'Cover time is a separate optional element.'),
            $this->row('Policy/InsRefused', 'InsRefused', '0..1', 'UQR19', '100', 'insurance_refused', 'The yes or no is saved. List UQR19 has not been retrieved, so it is not sent.'),
            $this->row('Policy/InsCancelled', 'InsCancelled', '0..1', 'UQR19', '100', 'insurance_cancelled', 'The yes or no is saved. List UQR19 has not been retrieved, so it is not sent.'),
            $this->row('Person/Conviction', 'Conviction', '0..unbounded on the repeating container', 'UQR15', null, 'convictions', 'OffenceCode uses list UQR15. The repeating path is not reduced to one text answer.'),
        ];
    }

    /**
     * @return list<string>
     */
    public function absent(): array
    {
        return [
            'No daytime location element was found. "Where is the vehicle kept during the day?" has no XML path.',
            'No scheme identifier or insurer panel is defined by the risk schema.',
            'List attributes name the ABI and VT lists. They do not contain the selectable values.',
            'The published HostedQuotes wrapper XSD is not this risk schema.',
        ];
    }

    /**
     * @return array{path: string, type: string, occurrence: string, list: string|null, abi_list: string|null, eolas: string|null, note: string}
     */
    private function row(string $path, string $type, string $occurrence, ?string $list, ?string $abiList, ?string $eolas, string $note): array
    {
        return [
            'path' => $path,
            'type' => $type,
            'occurrence' => $occurrence,
            'list' => $list,
            'abi_list' => $abiList,
            'eolas' => $eolas,
            'note' => $note,
        ];
    }
}
