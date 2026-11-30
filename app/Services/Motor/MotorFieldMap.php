<?php

namespace App\Services\Motor;

/**
 * Field-by-field Private Car mapping. A path is confirmed from HostedQuoteRiskMotor.xsd.
 * A confirmed path is not a confirmed provider code, and a schema-valid document is not a rating authorisation.
 */
class MotorFieldMap
{
    /**
     * @return list<array{question: string, stored: string, path: string, format: string, list: string, validation: string, when: string, status: string}>
     */
    public function rows(): array
    {
        return [
            $this->row('Registration', 'registration', 'Vehicle/Registration', 'Text', 'None', 'Nullable, max 12', 'Always', 'Confirmed. Emitted when present.'),
            $this->row('Make', 'make', 'Vehicle/Make', 'Open GI short code', 'UQR26', 'Verified vtCode when UQR26 has been retrieved', 'Always', 'Verified as element text. Vehicle/Make names UQR26 and has no ABI list, so abiCode is not written. A typed make without a stored short code blocks the rating request.'),
            $this->row('Vehicle ABI code', 'vehicle_abi_code', 'Vehicle/ABICode', 'Text', 'None', 'Verified lookup code', 'When a verified code exists', 'The schema marks ABICode optional, but UAT error 3011 rejected a request that omitted it: no car code was entered. A stored verified code is written. A model name is not copied into it, and a missing code blocks the rating request.'),
            $this->row('Doors', 'open_gi_vehicle.doors', 'Vehicle/Doors', 'Text', 'None', 'One digit from the confirmed Open GI specification', 'When that specification is confirmed', 'Confirmed. The door count is taken from the confirmed getVehicleSpecs record. A registration snapshot is not used.'),
            $this->row('Vehicle type', 'open_gi_vehicle.type', 'Vehicle/Type', 'Text', 'None', 'The confirmed specification type', 'When that specification is confirmed', 'Confirmed. The schema describes Type as the vehicle subtype. The confirmed specification type is written. The body style and the model name are not copied into it.'),
            $this->row('Transmission', 'open_gi_vehicle.transmission_type', 'Vehicle/Transmission', 'Code list ABI 110', 'UQR42', 'A retrieved ABI code', 'When UQR42 has been retrieved', 'Not written. The confirmed specification says Automatic as text. Transmission requires ABI list 110, and UQR42 is not stored. The word is not used as a code.'),
            $this->row('Seats', 'seats', 'Vehicle/Seats', 'Text', 'None', 'Integer from 1 to 9', 'When answered', 'Confirmed. Written from the saved seat count. A confirmed registration snapshot supplies the count when the answer is still blank.'),
            $this->row('Overnight postcode', 'overnight_postcode', 'Vehicle/OvernightPostCode', 'Text', 'None', 'Nullable, max 12', 'When answered', 'Confirmed. Written as the saved postcode.'),
            $this->row('No-claims protection', 'ncb_protected', 'Vehicle/NCBProtected', 'Code list ABI 100', 'UQR19', 'A retrieved ABI code', 'When answered', 'Verified when the stored selection has an ABI code. The question uses the same yes and no list as the other ABI 100 questions.'),
            $this->row('No-claims country', 'ncb_country', 'Vehicle/NCBCountry', 'Code list ABI 32', 'UQR43', 'A retrieved ABI code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR43 is stored. The text UK is not written. A Live quotation is not sent while the list is empty.'),
            $this->row('No-claims type', 'ncb_type', 'Vehicle/NCBType', 'Code list ABI 15', 'UQR44', 'A retrieved ABI code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR44 is stored. Private Hire from the taxi request is not copied. A Live quotation is not sent while the list is empty.'),
            $this->row('Title', 'title', 'Person/Title', 'Open GI short code', 'uQRTL', 'A retrieved vt code', 'When the field list is stored', 'Shown on Open GI with a configuration message until uQRTL has values. A typed title is not written. Guide v29 section 3.2 puts the short code in the element text. A Live quotation is not sent while the list is empty.'),
            $this->row('Gender', 'gender', 'Person/Gender', 'Code list ABI 5', 'UQR25', 'A retrieved ABI code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR25 is stored. No gender is assumed. A Live quotation is not sent while the list is empty.'),
            $this->row('Licence country', 'licence_country', 'Person/LicCountry', 'Code list ABI 32', 'UQR43', 'A retrieved ABI code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR43 is stored. GB is not assumed from a full licence. A Live quotation is not sent while the list is empty.'),
            $this->row('Licence held', 'licence_held', 'Person/LicHeld', 'Text', 'None', 'Integer from 0 to 80', 'When answered', 'Confirmed. Written as the number of licence units.'),
            $this->row('Licence duration unit', 'licence_unit', 'Person/LicUnit', 'Open GI short code', 'UQR29', 'A retrieved vt code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR29 is stored. The unit is not invented. A Live quotation is not sent while the list is empty.'),
            $this->row('UK residency period', 'residency_period', 'Person/ResPeriod', 'Text', 'None', 'Integer from 0 to 120', 'When the proposer was not born in the UK', 'Confirmed when answered. The question says to answer it only when the proposer was not born in the UK.'),
            $this->row('Residency duration unit', 'residency_unit', 'Person/ResUnit', 'Open GI short code', 'UQR29', 'A retrieved vt code', 'When the field list is stored', 'Shown on Open GI with a configuration message until UQR29 is stored. The taxi sample Years is not copied. A Live quotation is not sent while the list is empty.'),
            $this->row('Security device', 'has_security', 'Vehicle/HasSecurity', 'Code list ABI 100', 'UQR19', 'A retrieved ABI code', 'When answered', 'Optional. The same yes and no list as the other ABI 100 questions. Written only when that code is stored.'),
            $this->row('Alarm fitted by', 'alarm_fitted', 'Vehicle/AlarmSecurityFitted', 'Code list ABI 77', 'UQR37', 'A retrieved ABI code', 'When answered', 'Optional. Shown with a configuration message until UQR37 is stored. No security code is invented.'),
            $this->row('Immobiliser fitted by', 'immobiliser_fitted', 'Vehicle/ImmobSecurityFitted', 'Code list ABI 77', 'UQR37', 'A retrieved ABI code', 'When answered', 'Optional. Shown with a configuration message until UQR37 is stored. No security code is invented.'),
            $this->row('Tracker fitted by', 'tracker_fitted', 'Vehicle/TrackerSecurityFitted', 'Code list ABI 77', 'UQR37', 'A retrieved ABI code', 'When answered', 'Optional. Shown with a configuration message until UQR37 is stored. No security code is invented.'),
            $this->row('Relationship to proposer', 'relationship_to_proposer', 'Person/RelationshipToProp', 'Code list ABI 19', 'UQR13', 'A retrieved ABI code', 'For an additional driver', 'Not written for the proposer. The schema says this is populated for drivers other than the proposer. This risk has no additional driver, and UQR13 has no stored values.'),
            $this->row('Vehicle value', 'vehicle_value', 'Vehicle/EstimatedValue', 'Text', 'None', 'Nullable number', 'Always', 'Confirmed. Emitted as the stored number.'),
            $this->row('Engine size', 'engine_size', 'Vehicle/EngineSize', 'Text', 'None', 'Nullable integer', 'Always', 'Confirmed. Emitted as text.'),
            $this->row('Fuel', 'fuel', 'Vehicle/FuelType', 'Code list', 'UQR32', 'Verified provider descriptions when that broker has retrieved UQR32', 'Always', $this->storedListStatus()),
            $this->row('Registered owner', 'owner', 'Vehicle/Owner', 'Code list ABI 27', 'UQR08', 'Verified provider descriptions when that broker has retrieved UQR08', 'Always', $this->storedListStatus()),
            $this->row('Registered keeper', 'keeper', 'Vehicle/Keeper', 'Code list ABI 27', 'UQR08', 'Verified provider descriptions when that broker has retrieved UQR08', 'Always', $this->storedListStatus()),
            $this->row('Vehicle usage', 'usage', 'Separate Person questions', 'ABI list 100 on each path', 'UQR19 on each path', 'Earlier local choice', 'Always', 'Unverified. Social, commuting and business are not one element. The stored choice stays until the separate questions are confirmed.'),
            $this->row('Commuting', 'commuting', 'Person/Commuting', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Personal business', 'personal_business', 'Person/PersonalBus', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Employer business', 'employer_business', 'Person/EmpBus', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Another person\'s business', 'another_business', 'Person/AnothersBus', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Carriage of goods', 'carriage_of_goods', 'Person/CarriageOfGoods', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Extended use', 'extended_use', 'Person/ExtendedUse', 'Code list ABI 100', 'UQR19', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. A code from another usage path is not used.'),
            $this->row('Permitted drivers', 'permitted_drivers', 'Vehicle/PermittedDrivers', 'Code list ABI 134', 'UQR01', 'The field lookup for this path', 'Always', 'Verified when this path has its own ABI code. The schema comment says this is mandatory on the first driver.'),
            $this->row('Model', 'model', 'None', 'No element', 'None', 'Text', 'Always', 'Kept on the quotation. The Motor schema has no Model element. It is not copied into Vehicle/ABICode.'),
            $this->row('Daytime location', 'daytime_parking', 'None', 'No element', 'None', 'Local choice', 'Always', 'The schema has no daytime location. The answer is saved and is not sent.'),
            $this->row('Overnight parking', 'overnight_parking', 'Vehicle/NightLocation', 'Code list ABI 15', 'UQR33', 'Verified provider descriptions when that broker has retrieved UQR33', 'Always', $this->storedListStatus()),
            $this->row('Annual mileage', 'annual_mileage', 'None', 'No combined element', 'None', 'Nullable integer', 'Always', 'Private and business mileage are separate. This total is omitted.'),
            $this->row('Private mileage', 'private_mileage', 'Person/PrivateMileage', 'Integer', 'None', 'Nullable integer', 'Always', 'Confirmed. Emitted as an integer.'),
            $this->row('Business mileage', 'business_mileage', 'Person/BusinessMileage', 'Integer', 'None', 'Nullable integer', 'Always', 'Confirmed. Emitted as an integer.'),
            $this->row('Occupation', 'occupation', 'Person/Occupation/OccType', 'Code list ABI 55', 'UQR35', 'Verified provider descriptions when that broker has retrieved UQR35', 'Always', 'Verified when the stored selection has an ABI code. Guide v29 writes OccType abiCode and does not write vt. A list retrieved by name does not return ABI codes, and an answered occupation without one blocks the rating request.'),
            $this->row('Employment status', 'employment_status', 'Person/Occupation/EmpStat', 'Code list ABI 56', 'UQR07', 'Verified provider descriptions when that broker has retrieved UQR07', 'Always', $this->storedListStatus()),
            $this->row('Employer\'s business', 'employer_business_type', 'Person/Occupation/BusType', 'Code list ABI 11', 'UQR38', 'A retrieved ABI code from Person/Occupation/BusType', 'When the proposer is employed or in business', 'Verified when the stored selection has an ABI code from that field list. A free-text industry note is not copied into it. An employed proposer without it blocks the rating request. The code is not invented.'),
            $this->row('Full-time occupation', 'occupation_full_time', 'Person/Occupation/FullPart', 'Code list ABI 100', 'UQR19', 'A retrieved ABI code from Person/Occupation/FullPart', 'When the proposer is employed or in business', 'Verified when the stored selection has an ABI code from that field list. An employed proposer without it blocks the rating request. Yes is not assumed.'),
            $this->row('Marital status', 'marital_status', 'Person/MaritalStatus', 'Code list ABI 6', 'UQR17', 'Verified provider descriptions when that broker has retrieved UQR17', 'Always', $this->storedListStatus()),
            $this->row('Licence type', 'licence_type', 'Person/LicType', 'Code list ABI 20', 'UQR05', 'Verified provider descriptions when that broker has retrieved UQR05', 'Always', $this->storedListStatus()),
            $this->row('Licence held from', 'licence_date', 'Person/LicDate', 'dd/mm/yyyy', 'None', 'Date', 'Always', 'Written as dd/mm/yyyy. The historical Hosted eQuotes sample uses 01/09/1994, and CoverDate documents dd/mm/yyyy. The LicDate annotation does not repeat the format.'),
            $this->row('No claims bonus', 'ncb_years', 'Vehicle/NCBYears', 'Text', 'None', 'Nullable integer, 0 to 30', 'Always', 'Confirmed. Emitted as text.'),
            $this->row('Vehicle modified', 'vehicle_modified', 'Vehicle/Modified', 'Code list ABI 100', 'UQR19', 'Verified Yes and No when that broker has retrieved UQR19', 'Always', $this->storedListStatus()),
            $this->row('Modification details', 'modification_details', 'Vehicle/Modification/Description', 'Open GI short code', 'UQR99', 'Verified provider descriptions when that broker has retrieved UQR99', 'vehicle_modified is yes', 'Verified as element text. Guide v29 section 3.2 puts the Open GI short code in the element. vtCode is written and an ABI code is not invented.'),
            $this->row('Insurance refused', 'insurance_refused', 'Policy/InsRefused', 'Code list ABI 100', 'UQR19', 'Verified Yes and No when that broker has retrieved UQR19', 'Always', $this->storedListStatus()),
            $this->row('Insurance cancelled', 'insurance_cancelled', 'Policy/InsCancelled', 'Code list ABI 100', 'UQR19', 'Verified Yes and No when that broker has retrieved UQR19', 'Always', $this->storedListStatus()),
            $this->row('Medical condition', 'medical_condition', 'Person/Medical', 'Separate coded questions', 'ABI 100, UQR46 or UQR36', 'Yes or no', 'When a condition is disclosed', 'Unverified. No answer leaves the optional Medical group out. A Yes disclosure needs ArmDisease, AutosOnly, DiabAttacks, DiabControl, DVLAAdvisable, DVLAAdvised, DVLALicenceIssued, EyeDisease, HandControls, HearingDisease, LegDisease, MultipleDisabilities, WheelKnob, WhichArm and WhichLeg. Those paths have not been retrieved, so a Yes stays blocked.'),
            $this->row('Medical details', 'medical_details', 'Person/Medical', 'No free-text element', 'Several', 'Text, shown after Yes', 'medical_condition is yes', 'Unverified. The medical group has no free-text element. An answered note blocks the rating request.'),
            $this->row('Convictions', 'convictions', 'Person/HasConvictions', 'Code list ABI 100', 'UQR19', 'Verified Yes and No when that broker has retrieved UQR19', 'Always', $this->storedListStatus()),
            $this->row('Conviction date', 'conviction_date', 'Person/Conviction/ConvictionDate', 'Text, format not stated', 'None', 'Date, shown after Yes', 'convictions is yes', 'Unverified. The guide risk sample does not show this date format. An answered date blocks the rating request.'),
            $this->row('Conviction details', 'conviction_details', 'Person/Conviction/OffenceCode', 'Open GI short code', 'UQR15', 'Verified provider descriptions when that broker has retrieved UQR15', 'convictions is yes', 'Verified as element text. Guide v29 section 3.2 puts the Open GI short code in the element. vtCode is written and an ABI code is not invented.'),
            $this->row('Claims', 'claims', 'Person/HasAccidents', 'Code list ABI 100', 'UQR19', 'Verified Yes and No when that broker has retrieved UQR19', 'Always', $this->storedListStatus()),
            $this->row('Claim date', 'claim_date', 'Person/Incident/ClaimDate', 'Text, format not stated', 'None', 'Date, shown after Yes', 'claims is yes', 'Unverified. The guide risk sample does not show this date format. An answered date blocks the rating request.'),
            $this->row('Claim value', 'claim_value', 'Person/Incident/ClaimValue', 'Text', 'None', 'Number, shown after Yes', 'claims is yes', 'Confirmed as text. Emitted when a claim is recorded.'),
            $this->row('Additional driver', 'additional_drivers', 'Risk/Person', 'Up to five Person elements', 'UQR13 for relationship', 'Name and date of birth', 'When entered', 'Unverified. A combined name is not split into FirstName and Surname. RelationshipToProp uses ABI list 19 and UQR13, which has not been retrieved. A recorded additional driver blocks the rating request.'),
            $this->row('Licence number', 'licence_number', 'None', 'No element', 'None', 'Text', 'Always', 'Unverified. The Motor schema has no licence-number element. An answered number blocks the rating request.'),
            $this->row('Industry', 'industry', 'None', 'No documented element', 'None', 'Text', 'Always', 'Unverified. No industry element is documented. An answered industry blocks the rating request.'),
            $this->row('Sporting profession', 'sporting_profession', 'None', 'No documented element', 'None', 'Text', 'Always', 'Kept on the quotation. A named profession is not written because the Motor schema has no element for it. It does not block a diagnostic UAT request, and it does not change the occupation.'),
            $this->row('Other sporting profession', 'sporting_profession_other', 'None', 'No documented element', 'None', 'Text, shown after Other', 'sporting_profession is other', 'Kept on the quotation. The custom profession is not written because the Motor schema has no element for it.'),
            $this->row('Team / club', 'team_club', 'None', 'No documented element', 'None', 'Text', 'All Sport only', 'Kept on the All Sport quotation. The club or team is not written because the Motor schema has no element for it, and it does not change the rating request.'),
            $this->row('Claim type', 'claim_details', 'Person/Incident/ClmType', 'Code list ABI 22', 'UQR18', 'Verified provider descriptions when that broker has retrieved the claim-type field list', 'claims is yes', 'Verified when the stored selection has an ABI code from Person/Incident/ClmType. Free text is not a claim type. An answered note without an ABI code blocks the rating request.'),
            $this->row('Previous insurer', 'previous_insurer', 'Person/DrvHistPolicy/DrvHistInsurer', 'Text', 'None', 'Text, max 120', 'When answered', 'Confirmed. DrvHistInsurer is a string: who insured the vehicle. The saved name is written. It is not an ABI code.'),
            $this->row('Previously insured', 'ever_insured', 'Policy/EverInsured', 'Code list ABI 100', 'UQR19', 'A retrieved ABI code', 'When answered', 'Optional. The same yes and no list as the other ABI 100 questions. Written only when that code is stored.'),
            $this->row('Underwriting disclosures', 'disclosures', 'None', 'No documented element', 'None', 'Text', 'Always', 'Unverified. Free text has no documented element. An answered note blocks the rating request.'),
            $this->row('Date of birth', 'date_of_birth', 'Person/DateOfBirth', 'dd/mm/yyyy', 'None', 'Date on the customer or the risk', 'Always', 'Verified from the Guide v29 risk sample 01/05/1966. Emitted as dd/mm/yyyy.'),
            $this->row('Cover', 'cover_type', 'Vehicle/CoverType', 'Code list ABI 2', 'UQR30', 'Verified provider descriptions when that broker has retrieved UQR30', 'Always', $this->storedListStatus()),
            $this->row('Voluntary excess', 'voluntary_excess', 'Policy/VolExcess', 'Text', 'None', 'Nullable number', 'Always', 'Confirmed. Emitted as the stored number.'),
            $this->row('Policy start date', 'inception_date', 'Policy/CoverDate', 'dd/mm/yyyy', 'None', 'Nullable date', 'Always', 'Confirmed. Emitted as dd/mm/yyyy.'),
            $this->row('Vehicles in the household', 'household_vehicles', 'Policy/TotalVehiclesInHousehold', 'Text', 'None', 'Integer from 1 to 20', 'When answered', 'Confirmed. Optional. Written as the saved count.'),
        ];
    }

    private function storedListStatus(): string
    {
        return 'Verified when the stored selection has an ABI code. Guide v29 section 3.1 writes abiCode and does not require vt. A list retrieved by name does not return ABI codes. An answered value without an ABI code blocks the rating request.';
    }

    /**
     * @return array{question: string, stored: string, path: string, format: string, list: string, validation: string, when: string, status: string}
     */
    private function row(string $question, string $stored, string $path, string $format, string $list, string $validation, string $when, string $status): array
    {
        return [
            'question' => $question,
            'stored' => $stored,
            'path' => $path,
            'format' => $format,
            'list' => $list,
            'validation' => $validation,
            'when' => $when,
            'status' => $status,
        ];
    }
}
