<?php

namespace App\Integrations\OpenGi;

/**
 * Product-aware inventory of Open GI create-apm fields.
 *
 * A field is enabled only when a working create-apm message has accepted it.
 * Exported frames and frame-report names stay in the inventory and are not written.
 */
class OpenGiFieldRegistry
{
    public const VERIFIED = 'verified_writable';

    public const UNTESTED = 'documented_untested';

    public const EXPORT_ONLY = 'observed_in_export_only';

    public const NAME_UNVERIFIED = 'exact_field_name_requires_verification';

    public const ENUMERATION = 'enumeration_mapping_required';

    public const SYSTEM = 'read_only_or_system_managed';

    public const DEPRECATED = 'deprecated';

    public const REJECTED = 'rejected_by_open_gi';

    public const MISSING = 'missing_documentation';

    /**
     * @param  list<array{label: string, result: string}>  $transferFields
     * @return array{verified: int, populated: int, held: int, held_fields: list<array{path: string, status: string, reason: string}>}
     */
    public function summary(string $product, string $xml): array
    {
        $rows = $this->forProduct($product);
        $verified = array_values(array_filter($rows, fn (array $row): bool => $row['enabled'] === true));
        $populated = array_values(array_filter(
            $verified,
            fn (array $row): bool => str_contains($xml, '<'.$row['field'].'>'),
        ));
        $held = array_values(array_filter($rows, fn (array $row): bool => $row['enabled'] !== true));

        return [
            'verified' => count($verified),
            'populated' => count($populated),
            'held' => count($held),
            'held_fields' => array_map(fn (array $row): array => [
                'path' => $row['frame'].'/'.$row['field'],
                'status' => $row['status'],
                'reason' => $row['reason'],
            ], $held),
        ];
    }

    /**
     * @return list<array{product: string, eolas: string, frame: string, field: string, type: string, list: ?string, enabled: bool, status: string, reason: string}>
     */
    public function forProduct(string $product): array
    {
        return array_values(array_filter(
            $this->entries(),
            fn (array $row): bool => $row['product'] === 'motor' || $row['product'] === $product,
        ));
    }

    public function enabled(string $frame, string $field): bool
    {
        foreach ($this->entries() as $row) {
            if ($row['frame'] === $frame && $row['field'] === $field) {
                return $row['enabled'];
            }
        }

        return false;
    }

    /**
     * @return list<array{product: string, eolas: string, frame: string, field: string, type: string, list: ?string, enabled: bool, status: string, reason: string}>
     */
    public function entries(): array
    {
        $verified = fn (string $product, string $eolas, string $frame, string $field, string $type, ?string $list, string $reason): array => $this->row($product, $eolas, $frame, $field, $type, $list, true, self::VERIFIED, $reason);
        $held = fn (string $product, string $eolas, string $frame, string $field, string $status, string $reason, ?string $list = null): array => $this->row($product, $eolas, $frame, $field, $list === null ? 'text' : 'enumeration', $list, false, $status, $reason);

        return [
            $verified('motor', 'reference', 'p.cm', 'refno', 'text', null, 'Present in the working create-apm prospect. Left empty until Open GI allocates it.'),
            $verified('motor', 'customer_name', 'p.cm', 'NAME', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'first_name', 'p.cm', 'FORENAMES', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'title', 'p.cm', 'TITLE', 'enumeration', 'uQRTL', 'Written only when the saved answer matches one uQRTL description.'),
            $verified('motor', 'address_line_1', 'p.cm', 'ADDR1', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'address_line_2', 'p.cm', 'ADDR2', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'city', 'p.cm', 'ADDR3', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'postcode', 'p.cm', 'PCODE', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'phone', 'p.cm', 'TEL', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'email', 'p.cm', 'EMAIL', 'text', null, 'Accepted on the working create-apm prospect.'),
            $verified('motor', 'date_of_birth', 'p.cm', 'DOB', 'date', null, 'Accepted on the working create-apm prospect. Format d/m/Y.'),
            $verified('motor', 'marital_status', 'p.cm', 'MAR', 'enumeration', 'UQR17', 'Written from the NVT description matched to UQR17.'),
            $verified('motor', 'gender', 'p.cm', 'SEX', 'enumeration', 'UQR25', 'Written from the saved gender matched to UQR25.'),
            $verified('motor', 'executive', 'p.cm', 'EXEC', 'text', null, 'Taken from the Open GI configuration when present.'),
            $verified('motor', 'policy_type', 'p.py', 'Ptype', 'text', null, 'TX for taxi. Private car uses the confirmed non-TX policy type.'),
            $verified('motor', 'executive', 'p.py', 'EXEC', 'text', null, 'Taken from the Open GI configuration when present.'),
            $verified('motor', 'gender', 'PC', 'sex', 'enumeration', 'UQR25', 'Same UQR25 code as p.cm/SEX.'),
            $verified('motor', 'customer_name', 'PC', 'name', 'text', null, 'Accepted on the working create-apm message.'),
            $verified('motor', 'date_of_birth', 'PC', 'birthdate', 'date', null, 'Accepted on the working create-apm message. Format d/m/Y.'),
            $verified('motor', 'private_mileage', 'PC', 'private.mileage', 'integer', null, 'Accepted on the working taxi create-apm message.'),
            $verified('motor', 'business_mileage', 'PC', 'business.mileage', 'integer', null, 'Accepted on the working taxi create-apm message.'),
            $verified('motor', 'ncb_earned_on', 'PC', 'ncb.type', 'enumeration', 'UQR44', 'Written from the NVT no-claims type matched to UQR44.'),
            $verified('motor', 'first_name', 'PC', 'forenames', 'text', null, 'Accepted on the working create-apm message.'),
            $verified('motor', 'last_name', 'PC', 'surname', 'text', null, 'Accepted on the working create-apm message.'),
            $verified('taxi', 'licensing_authority', 'PC', 'llauthority', 'enumeration', 'QRCA', 'Open GI rejected NVT code 738. The QRCA code is sent instead.'),
            $verified('motor', 'ncb_years', 'PC', 'own.ncb', 'integer', null, 'Present in the working create-apm message. A completed transfer echoed own.ncb, and the Open GI PC screen showed those years on the main NCB field. The other-vehicle NCB fields stayed blank. This mapping stays.'),
            $verified('motor', 'overnight_postcode', 'CF', 'rated.postcode', 'text', null, 'Accepted on the working create-apm message.'),
            $verified('motor', 'ncb_protected', 'CF', 'protected.bonus', 'enumeration', 'UQR19', 'Written from Yes or No matched to UQR19.'),
            $verified('motor', 'inception_date', 'CF', 'cover.date', 'date', null, 'Accepted on the working create-apm message. Format d/m/Y.'),
            $verified('motor', 'registration', 'CF', 'reg', 'text', null, 'Accepted on the working create-apm message.'),
            $verified('motor', 'owner', 'CF', 'owner', 'enumeration', 'UQR08', 'Written from the NVT keeper description matched to UQR08.'),
            $verified('motor', 'keeper', 'CF', 'keeper', 'enumeration', 'UQR08', 'Written from the NVT keeper description matched to UQR08.'),

            $held('motor', 'insurer_name', 'p.py', 'INSURER', self::REJECTED, 'Open GI rejected both the insurer name and the NVT scheme code for P.PY/INSURER.'),
            $held('motor', 'mobile', 'p.cm', 'MOBILE', self::MISSING, 'No confirmed create-apm element for a second telephone is in the working message or the supplied examples.'),
            $held('motor', 'company_name', 'p.cm', 'COMPANY', self::MISSING, 'No confirmed create-apm company element was supplied.'),

            $held('motor', 'title', 'PC', 'drivertitle', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when one uQRTL description matches. The older verified builder still writes p.cm/TITLE.', 'uQRTL'),
            $held('motor', 'marital_status', 'PC', 'marital.status', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when one UQR17 description matches. p.cm/MAR remains the verified builder field.', 'UQR17'),
            $held('motor', 'postcode', 'PC', 'postcode', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer. p.cm/PCODE remains the verified builder field.'),
            $held('motor', 'resident_date', 'PC', 'ukdate', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'disabled', 'PC', 'disabled', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'homeowner', 'PC', 'homeowner', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'smoker', 'PC', 'smoker', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'drinker', 'PC', 'drinker', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'driver_status', 'PC', 'driver.status', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'employment_status', 'PC', 'status', self::ENUMERATION, 'UQR07 is the employment-status list. The comprehensive transfer writes a code only when the saved status matches one description.', 'UQR07'),
            $held('motor', 'occupation', 'PC', 'ft.occup', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer when one UQR35 description matches. The deprecated occupation element is not also sent.', 'UQR35'),
            $held('motor', 'occupation', 'PC', 'occupation', self::DEPRECATED, 'The frame report marks occupation as deprecated. ft.occup is the candidate and is not yet confirmed.'),
            $held('motor', 'employers_business', 'PC', 'ft.bus.cat', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when one stored business-category description matches.'),
            $held('motor', 'part_time_status', 'PC', 'pt.emp.status', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'part_time_occupation', 'PC', 'pt.occup', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'part_time_business', 'PC', 'pt.bus.cat', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'licence_type', 'PC', 'licence', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer. Full uses the stored licence code. The NVT code is not sent on its own.', 'UQR05'),
            $held('motor', 'licence_country', 'PC', 'licence.country', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'licence_date', 'PC', 'dateobt', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when a licence date is saved.'),
            $held('motor', 'driving_tests', 'PC', 'number.of.tests', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'licence_number', 'PC', 'drivlicnoned', self::NAME_UNVERIFIED, 'The frame report gives a truncated alias. The full create-apm element name is not confirmed.'),
            $held('motor', 'pass_plus', 'PC', 'passplus', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'mylicence_consent', 'PC', 'mylicdvrcnsnt', self::NAME_UNVERIFIED, 'The frame report gives a truncated alias. The full create-apm element name is not confirmed.'),
            $held('motor', 'business_mileage', 'PC', 'business.miles', self::UNTESTED, 'A shorter alias. business.mileage is the element already accepted, so the alias is not also sent.'),
            $held('motor', 'commuting', 'PC', 'commuting', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'personal_business', 'PC', 'personal.bsness', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'another_business', 'PC', 'anothers.bsness', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'carriage_of_goods', 'PC', 'carriageofgoods', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'soliciting', 'PC', 'soliciting', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('taxi', 'usage', 'PC', 'hire', self::UNTESTED, 'Named in the PC frame report for public hire. Not present in a confirmed create-apm message.'),
            $held('taxi', 'usage', 'PC', 'private.hire', self::UNTESTED, 'Named in the PC frame report for private hire. Not present in a confirmed create-apm message.'),
            $held('motor', 'employer_business', 'PC', 'emp.business', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('taxi', 'licensing_authority', 'PC', 'LocalLicensingAuthority', self::UNTESTED, 'The longer name was not accepted. PC/llauthority is the working element.'),
            $held('taxi', 'base_office_postcode', 'PC', 'bopostcode', self::UNTESTED, 'The shorter alias is named in the frame report. It is not in a confirmed create-apm message.'),
            $held('motor', 'ncb_protected', 'PC', 'ncbprej', self::UNTESTED, 'Named in the PC frame report. Protection is already written to the confirmed CF/protected.bonus element.'),
            $held('motor', 'ncb_date', 'PC', 'ncbdate', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'ncb_country', 'PC', 'ncb.country', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'other_vehicles', 'PC', 'other.vehicles', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'own_vehicle', 'PC', 'own.vehicle', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'own_vehicle_type', 'PC', 'ownvehicletype', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'own_insurer', 'PC', 'own.insurer', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'other_vehicle_ncb_date', 'PC', 'ownvehncbdate', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'company_vehicle', 'PC', 'company.vehicle', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'company_private', 'PC', 'company.private', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'company_ncb', 'PC', 'company.ncb', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'company_date_end', 'PC', 'companydateend', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'company_ncb_date', 'PC', 'compvehncbdate', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'accidents_or_convictions', 'PC', 'accconv', self::UNTESTED, 'The yes or no indicator was accepted on the comprehensive create-apm transfer. Individual accident and conviction records still have no confirmed repeating frame.'),
            $held('motor', 'non_motor_convictions', 'PC', 'nonmotorconvs', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'insurance_cancelled', 'PC', 'inscancelled', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when the saved yes or no matches the stored indicator.'),
            $held('motor', 'insurance_refused', 'PC', 'refusedinsuranc', self::NAME_UNVERIFIED, 'The frame report truncates this name. The full create-apm element is not confirmed.'),
            $held('motor', 'terms_applied', 'PC', 'termsapplied', self::UNTESTED, 'Named in the PC frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'increased_premium', 'PC', 'increasedpremiu', self::NAME_UNVERIFIED, 'The frame report truncates this name. The full create-apm element is not confirmed.'),
            $held('motor', 'ncb_years', 'CF', 'years.ncb', self::UNTESTED, 'The frame report calls this the main vehicle no-claims years. The completed transfer did not send it, and the main NCB years were still populated from PC/own.ncb. The comprehensive transfer leaves it out so the working field is not duplicated.'),
            $held('motor', 'vehicle_code', 'CF', 'car.code', self::MISSING, 'An Open GI vehicle identifier is not the same as the NVT or ABI code. No confirmed car.code source is stored.'),
            $held('motor', 'make', 'CF', 'make', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer.'),
            $held('motor', 'model', 'CF', 'model', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer. Open GI keeps 20 characters. A longer model is shortened in the transfer and the full model stays in Eòlas.'),
            $held('motor', 'engine_size', 'CF', 'engine.size', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer.'),
            $held('motor', 'fuel', 'CF', 'fuel', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer when one UQR32 description matches. Hybrid is not guessed.', 'UQR32'),
            $held('motor', 'transmission', 'CF', 'gears', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer when one stored transmission description matches.'),
            $held('motor', 'body', 'CF', 'body', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer. QR47 supplies the body code. A description such as 4 Door Saloon maps to S. The raw description is not sent.', 'QR47'),
            $held('motor', 'vehicle_type', 'CF', 'type', self::UNTESTED, 'Named in the CF frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'doors', 'CF', 'doors', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer.'),
            $held('motor', 'seats', 'CF', 'seats', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer.'),
            $held('motor', 'vehicle_value', 'CF', 'value', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer.'),
            $held('motor', 'left_hand_drive', 'CF', 'lhd', self::UNTESTED, 'Named in the CF frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'purchase_date', 'CF', 'purchasedate', self::UNTESTED, 'Named in the CF frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'modified', 'CF', 'modified', self::UNTESTED, 'Named in the CF frame report. Not present in a confirmed create-apm message.'),
            $held('motor', 'parking', 'CF', 'parking', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer. Driveway uses the UQR33 code d. The NVT code is not sent.', 'UQR33'),
            $held('motor', 'cover', 'CF', 'cover', self::ENUMERATION, 'Accepted on the comprehensive create-apm transfer when one UQR30 description matches.', 'UQR30'),
            $held('motor', 'voluntary_excess', 'CF', 'vol.xs', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer when a voluntary excess is saved.'),
            $held('motor', 'compulsory_excess', 'CF', 'compxs', self::UNTESTED, 'Documented as a legacy compulsory excess field. The selected quotation excess is not written here until the writable destination is confirmed.'),
            $held('motor', 'scheme', 'CF', 'ins.scheme', self::MISSING, 'An NVT scheme code is not an Open GI scheme code. No confirmed writable scheme element exists.'),
            $held('motor', 'additional_drivers', 'PC', 'additional-drivers', self::MISSING, 'Individual drivers need a confirmed repeating frame. PC/accconv does not carry those records.'),
            $held('motor', 'claims', 'PC', 'claims', self::MISSING, 'Individual claims need a confirmed repeating frame. None was supplied for create-apm.'),
            $held('motor', 'convictions', 'PC', 'convictions', self::MISSING, 'Individual convictions need a confirmed repeating frame. None was supplied for create-apm.'),

            $held('motor', 'selected_insurer', 'NEGX', 'insurer', self::ENUMERATION, 'Open GI rejected the NVT insurer name for NEGX/insurer and named the INSC value table. The NVT name is not an insurer code. A code is written only when one INSC description stored for this brand matches the selected insurer exactly. p.py/INSURER stays off.', 'INSC'),
            $held('motor', 'premium', 'NEGX', 'premium', self::EXPORT_ONLY, 'Accepted on the comprehensive create-apm transfer. The value is the selected insurer premium, not the customer total.'),
            $held('motor', 'transaction_value', 'NEGX', 'tran.value', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer. It uses the selected insurer premium. Open GI rejected a premium sent without it.'),
            $this->row('motor', 'transaction_type', 'NEGX', 'tran.type', 'text', null, false, self::UNTESTED, 'Accepted on the comprehensive create-apm transfer as the literal New Business.'),
            $held('motor', 'net_premium', 'NEGX', 'net.premium', self::EXPORT_ONLY, 'Seen in a historical export. Net premium is not confirmed as a create-apm input and is not invented.'),
            $held('motor', 'original_premium', 'NEGX', 'original.prem', self::EXPORT_ONLY, 'Seen in a historical export. It is not treated as interchangeable with premium.'),
            $held('motor', 'quotation_reference', 'EC', 'webref', self::EXPORT_ONLY, 'Accepted on the comprehensive create-apm transfer. The value is the Eòlas quotation reference. Open GI kept the full length.'),
            $held('motor', 'premium', 'EC', 'premium', self::EXPORT_ONLY, 'Accepted on the comprehensive create-apm transfer. The value is the selected insurer premium.'),
            $held('motor', 'finance_provider', 'BFD', 'p.fp', self::EXPORT_ONLY, 'Seen in a historical finance export. No finance arrangement is created by this transfer.'),
            $this->row('motor', 'record_key', 'NEGX', 'KEY', 'identifier', null, false, self::SYSTEM, 'Open GI allocates this key. It is never generated by Eòlas.'),
            $this->row('motor', 'record_key', 'EC', 'KEY', 'identifier', null, false, self::SYSTEM, 'Open GI allocates this key. It is never generated by Eòlas.'),
            $this->row('motor', 'record_key', 'BFD', 'KEY', 'identifier', null, false, self::SYSTEM, 'Open GI allocates this key. It is never generated by Eòlas.'),
            $this->row('motor', 'end_of_record', 'PC', 'endofrecord', 'marker', null, false, self::SYSTEM, 'An internal record marker. It is not written.'),
            $this->row('motor', 'end_of_record', 'CF', 'endofrecord', 'marker', null, false, self::SYSTEM, 'An internal record marker. It is not written.'),
            $held('motor', 'previous_premium_load', 'PC', 'old.premload', self::MISSING, 'Named in the PC frame report. No saved source is mapped, so it is not sent.'),
            $held('motor', 'previous_compulsory_excess', 'PC', 'old.compxs', self::MISSING, 'Named in the PC frame report. No saved source is mapped, so it is not sent.'),
            $held('motor', 'previous_compulsory_excess_type', 'PC', 'old.compxstype', self::MISSING, 'Named in the PC frame report. No saved source is mapped, so it is not sent.'),
            $held('motor', 'origin', 'PC', 'origin', self::MISSING, 'Named in the PC frame report. No confirmed list or saved source is mapped.'),
            $held('motor', 'business_mileage_alias', 'PC', 'business.mileag', self::DEPRECATED, 'Truncated alias of business.mileage. The accepted element is sent instead.'),
            $held('motor', 'personal_business_alias', 'PC', 'personal.busine', self::DEPRECATED, 'Truncated alias of personal.bsness. The alias is not also sent.'),
            $held('motor', 'another_business_alias', 'PC', 'anothers.busine', self::DEPRECATED, 'Truncated alias of anothers.bsness. The alias is not also sent.'),
            $held('motor', 'carriage_of_goods_alias', 'PC', 'carriage.of.goo', self::DEPRECATED, 'Truncated alias of carriageofgoods. The alias is not also sent.'),
            $held('motor', 'own_vehicle_type_alias', 'PC', 'own.vehicle.typ', self::DEPRECATED, 'Truncated alias of ownvehicletype. The alias is not also sent.'),
            $held('motor', 'company_date_alias', 'PC', 'company.date.en', self::DEPRECATED, 'Truncated alias of companydateend. The alias is not also sent.'),
            $held('motor', 'own_vehicle_ncb_date_alias', 'PC', 'own.veh.ncb.dat', self::DEPRECATED, 'Truncated alias of ownvehncbdate. The alias is not also sent.'),
            $held('motor', 'company_vehicle_ncb_alias', 'PC', 'company.veh.ncb', self::DEPRECATED, 'Truncated alias of compvehncbdate. The alias is not also sent.'),
            $held('motor', 'insurance_history_whose', 'PC', 'history.whose', self::MISSING, 'Named in the PC frame report. No confirmed writable use is mapped.'),
            $held('motor', 'insurance_history_policy', 'PC', 'history.pol', self::MISSING, 'Named in the PC frame report. No confirmed writable use is mapped.'),
            $held('motor', 'insurance_history_years', 'PC', 'history.yrsdriv', self::MISSING, 'Named in the PC frame report. No confirmed writable use is mapped.'),
            $held('motor', 'insurance_history_flag', 'PC', 'history.flag', self::MISSING, 'Named in the PC frame report. No confirmed writable use is mapped.'),
            $held('motor', 'insurance_history_insurer', 'PC', 'history.insurer', self::MISSING, 'Named in the PC frame report. No confirmed insurer code is mapped.'),
            $held('motor', 'insurance_history_date', 'PC', 'history.date.en', self::NAME_UNVERIFIED, 'The frame report truncates this name. The full element is not confirmed, so it is not sent.'),
            $held('motor', 'base_office_postcode_alias', 'PC', 'baseofficepostc', self::DEPRECATED, 'Truncated alias. bopostcode is the frame-report element and is sent only when a base postcode is saved.'),
            $held('motor', 'building_document', 'PC', 'bldocind', self::MISSING, 'Named in the PC frame report. No saved source is mapped.'),
            $held('motor', 'non_motor_convictions_alias', 'PC', 'nonmotorconvict', self::DEPRECATED, 'Truncated alias of nonmotorconvs. The alias is not also sent.'),
            $held('motor', 'insurance_cancelled_alias', 'PC', 'insurancecancel', self::DEPRECATED, 'Truncated alias of inscancelled. The accepted element is sent instead.'),
            $held('motor', 'penalties', 'PC', 'penalties', self::MISSING, 'Named in the PC frame report. Individual penalty records have no confirmed repeating frame.'),
            $held('motor', 'licence_number_alias', 'PC', 'drivinglicencen', self::DEPRECATED, 'Truncated alias. The licence number stays off the transfer until the full element name is confirmed.'),
            $held('motor', 'driving_qualification', 'PC', 'drivingqualific', self::NAME_UNVERIFIED, 'The frame report repeats this truncated name for the qualification trigger, type and date. Those are not sent until the full elements are confirmed.'),
            $held('motor', 'driving_qualification_trigger', 'PC', 'drivqualtrigger', self::NAME_UNVERIFIED, 'Named as a truncated qualification trigger. It is not sent.'),
            $held('motor', 'driving_qualification_type', 'PC', 'drivqualvt', self::NAME_UNVERIFIED, 'Named as a truncated qualification type. It is not sent.'),
            $held('motor', 'driving_qualification_date', 'PC', 'drivqualdateobt', self::NAME_UNVERIFIED, 'Named as a truncated qualification date. It is not sent.'),
            $held('motor', 'mylicence_driver', 'PC', 'mylicencedriver', self::NAME_UNVERIFIED, 'The frame report truncates this name. It is not sent.'),
            $held('motor', 'roi_driver_number', 'PC', 'roidrivernumber', self::MISSING, 'Named in the PC frame report. No ROI driver number is captured for this transfer.'),
            $held('motor', 'roi_verified', 'PC', 'roidnverified', self::MISSING, 'Named in the PC frame report. No ROI verification result is captured.'),
            $held('motor', 'roi_response', 'PC', 'roidnresponseco', self::NAME_UNVERIFIED, 'The frame report truncates this name. It is not sent.'),
            $held('motor', 'proposer', 'CF', 'proposer', self::MISSING, 'Named in the CF frame report. The prospect is already identified by p.cm. This element is not sent.'),
            $held('motor', 'scheme_alias', 'CF', 'scheme', self::DEPRECATED, 'Alias of ins.scheme. Neither is sent until an Open GI scheme mapping is confirmed.'),
            $held('motor', 'quoted_by', 'NEGX', 'quotedby', self::UNTESTED, 'Written only from the configured Open GI executive initials. A username is not sent.'),
            $held('motor', 'quotation_reference', 'NEGX', 'tran.ref', self::UNTESTED, 'Accepted on the comprehensive create-apm transfer. Open GI keeps six characters. The full NVT reference stays in Eòlas.'),
            $held('motor', 'broker_adjustment', 'NEGX', 'broker.adj', self::SYSTEM, 'Open GI rejected a discount written here. The discount is sent as a negative NEGX/charge.amt instead.'),
            $held('motor', 'charge_amount', 'NEGX', 'charge.amt', self::UNTESTED, 'A discount is sent as a negative amount and an increase as a positive amount. The broker fee recorded in Eòlas is not sent.'),
            $held('motor', 'legal_expenses', 'NEGX', 'le.option', self::MISSING, 'Returned by Open GI. No confirmed writable code is mapped from the selected quotation.'),
            $held('motor', 'addons', 'NEGX', 'addons', self::MISSING, 'No confirmed add-on code is mapped from the selected quotation.'),
            $held('motor', 'aggregator', 'EC', 'aggregator', self::MISSING, 'Not sent. A historical requestor name is not used as a default.'),
            $held('motor', 'ocp_registered', 'EC', 'ocpregistered', self::MISSING, 'Named for EC. No saved source is mapped, so it is not sent.'),
        ];
    }

    /**
     * @return array{product: string, eolas: string, frame: string, field: string, type: string, list: ?string, enabled: bool, status: string, reason: string}
     */
    private function row(string $product, string $eolas, string $frame, string $field, string $type, ?string $list, bool $enabled, string $status, string $reason): array
    {
        return [
            'product' => $product,
            'eolas' => $eolas,
            'frame' => $frame,
            'field' => $field,
            'type' => $type,
            'list' => $list,
            'enabled' => $enabled,
            'status' => $status,
            'reason' => $reason,
        ];
    }
}
