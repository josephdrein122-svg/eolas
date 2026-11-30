<?php

namespace App\Integrations\OpenGi;

use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\OpenGiFieldCheck;
use App\Models\OpenGiTransfer;
use App\Models\Quotation;
use App\Services\Commercial\QuotedCustomerPrice;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;

/**
 * Additional create-apm fields for the comprehensive transfer.
 *
 * The production message is unchanged. A probe starts from that XML and
 * appends only the fields chosen for that test. An Open GI code is written
 * only when one stored list row matches. Nothing here is marked verified
 * because an accepted response does not prove the field was stored.
 */
class OpenGiExpandedMapping
{
    public const VERIFIED = 'implemented_verified';

    public const AWAITING_UAT = 'implemented_awaiting_uat';

    public const AWAITING_ENUMERATION = 'awaiting_enumeration';

    public const AWAITING_DEFINITION = 'awaiting_field_definition';

    public const NOT_CAPTURED = 'not_captured';

    public const NOT_RETURNED = 'not_returned_by_nvt';

    public const UNSUPPORTED = 'unsupported_or_readonly';

    public const MAPPING_REVISION = 'comprehensive-send';

    public function __construct(
        private OpenGiInterchangeMessage $messages,
        private OpenGiEnumerationMapper $enumerations,
        private OpenGiFieldRegistry $registry,
        private QuotedCustomerPrice $prices,
    ) {}

    /**
     * @return array{catalogue: array<string, int>, counts: array<string, int>, rows: list<array<string, mixed>>, nvt: list<array<string, string>>, relationship: string}
     */
    public function assess(Quotation $quotation): array
    {
        $rows = $this->rows($quotation);

        return [
            'catalogue' => $this->catalogue(),
            'counts' => $this->counts($rows),
            'rows' => $rows,
            'nvt' => $this->nvtFields(),
            'relationship' => 'NVT returns an insurer name in RSS_INSURER and a scheme name in RSS_SCHEMENAME. Neither is an Open GI insurer code or scheme code. p.py/INSURER was rejected and stays off every message. CF/ins.scheme is not filled from the NVT scheme. NEGX/insurer is written only when the selected insurer name matches one INSC description stored for this brand.',
        ];
    }

    /**
     * @param  array<string, mixed>  $production
     * @param  list<string>  $frames
     * @param  list<string>  $paths
     * @param  list<string>  $exclude
     * @return array{xml: string, envelope: string, submitted: list<array<string, string>>, note: string}
     */
    public function probe(Quotation $quotation, array $production, array $frames, array $paths, bool $includeUnverified, array $exclude = []): array
    {
        $xml = (string) ($production['xml'] ?? '');
        $submitted = [];

        if ($includeUnverified) {
            foreach ($this->rows($quotation) as $row) {
                if ($row['writable'] !== true) {
                    continue;
                }

                $path = $row['frame'].'/'.$row['field'];

                if (in_array($path, $exclude, true)) {
                    continue;
                }

                $frameChosen = in_array($row['frame'], $frames, true);
                $fieldChosen = in_array($path, $paths, true);

                if ($frameChosen || $fieldChosen) {
                    $submitted[] = $row;
                }
            }
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        if ($xml !== '' && $dom->loadXML($xml) === true) {
            $grouped = [];

            foreach ($submitted as $row) {
                $grouped[$row['frame']][$row['field']] = $row['value'];
            }

            foreach ($grouped as $frame => $fields) {
                $this->append($dom, $frame, $fields);
            }

            $xml = $dom->saveXML($dom->documentElement) ?: $xml;
        }

        return [
            'xml' => $xml,
            'envelope' => $this->messages->wrap($xml, (string) ($production['branch'] ?? '')),
            'submitted' => array_map(fn (array $row): array => [
                'path' => $row['frame'].'/'.$row['field'],
                'frame' => $row['frame'],
                'field' => $row['field'],
                'label' => $row['label'],
                'saved' => $row['saved'],
                'value' => $row['value'],
                'list' => $row['list'],
                'note' => $row['note'],
                'table' => (string) ($row['table'] ?? ''),
                'matched_description' => (string) ($row['matched_description'] ?? ''),
                'mapping_source' => (string) ($row['mapping_source'] ?? ''),
                'mapping_status' => (string) ($row['mapping_status'] ?? ''),
            ], $submitted),
            'note' => $includeUnverified
                ? 'This preview adds the prepared fields and keeps PC/own.ncb. It has not been sent. The comprehensive transfer sends this XML. An accepted response would not prove each field was stored.'
                : 'Unverified mappings are excluded. The preview is the standard transfer.',
        ];
    }

    /**
     * @param  list<array<string, string>>  $submitted
     * @param  list<array{path: string, frame: string, field: string, value: string, error: string}>  $rejections
     */
    public function record(OpenGiTransfer $transfer, array $submitted, string $apiState, array $rejections = []): void
    {
        $byPath = [];

        foreach ($rejections as $rejection) {
            if ($rejection['path'] !== '') {
                $byPath[$rejection['path']][] = $rejection;
            }
        }

        $seen = [];

        foreach ($submitted as $row) {
            $path = $row['frame'].'/'.$row['field'];
            $seen[$path] = true;
            $this->storeCheck($transfer, $row['frame'], $row['field'], $row['value'], $row['list'], $apiState, $byPath[$path] ?? []);
        }

        foreach ($byPath as $path => $matches) {
            if (isset($seen[$path])) {
                continue;
            }

            $this->storeCheck($transfer, $matches[0]['frame'], $matches[0]['field'], $matches[0]['value'], '', $apiState, $matches);
        }
    }

    /**
     * @param  list<array{path: string, frame: string, field: string, value: string, error: string}>  $matches
     */
    private function storeCheck(OpenGiTransfer $transfer, string $frame, string $field, string $value, string $list, string $apiState, array $matches): void
    {
        $error = $matches[0]['error'] ?? '';
        $note = match ($apiState) {
            'rejected' => $error !== ''
                ? $error.' Submitted value: '.($value !== '' ? $value : 'blank').'. The restricted transfer was not sent.'
                : 'Open GI rejected the transfer. This field was submitted as '.($value !== '' ? $value : 'blank').'. The restricted transfer was not sent.',
            'unknown' => 'The transfer outcome is unknown and needs reconciliation. This field was submitted as '.($value !== '' ? $value : 'blank').'. It was not sent again.',
            default => 'An accepted Open GI response does not show that this field was stored.',
        };

        OpenGiFieldCheck::query()->create([
            'brand_id' => $transfer->brand_id,
            'quotation_id' => $transfer->quotation_id,
            'open_gi_transfer_id' => $transfer->id,
            'frame' => $frame,
            'field' => $field,
            'submitted_value' => $value,
            'enumeration' => $list !== '' ? $list : null,
            'api_state' => $apiState,
            'note' => $note,
        ]);
    }

    /**
     * Programme status. A quotation can still lack the saved value.
     *
     * @return array<string, int>
     */
    public function catalogue(): array
    {
        $counts = [
            self::VERIFIED => count(array_filter(
                $this->registry->entries(),
                fn (array $row): bool => $row['enabled'] === true,
            )),
            self::AWAITING_UAT => 0,
            self::AWAITING_ENUMERATION => 0,
            self::AWAITING_DEFINITION => 0,
            self::NOT_CAPTURED => 0,
            self::NOT_RETURNED => 0,
            self::UNSUPPORTED => 0,
        ];

        foreach ($this->definitions() as $definition) {
            $counts[$definition['bucket']]++;
        }

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public function counts(array $rows): array
    {
        $counts = [
            self::VERIFIED => count(array_filter(
                $this->registry->entries(),
                fn (array $row): bool => $row['enabled'] === true,
            )),
            self::AWAITING_UAT => 0,
            self::AWAITING_ENUMERATION => 0,
            self::AWAITING_DEFINITION => 0,
            self::NOT_CAPTURED => 0,
            self::NOT_RETURNED => 0,
            self::UNSUPPORTED => 0,
        ];

        foreach ($rows as $row) {
            $bucket = (string) $row['bucket'];

            if (array_key_exists($bucket, $counts)) {
                $counts[$bucket]++;
            }
        }

        return $counts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Quotation $quotation): array
    {
        $quotation->loadMissing(['latestVersion', 'product']);
        $values = $this->values($quotation);
        $selection = $this->selection($quotation);
        $snapshot = is_array($selection?->snapshot) ? $selection->snapshot : [];
        $rows = [];

        foreach ($this->definitions() as $definition) {
            $rows[] = $this->present($quotation, $definition, $values, $selection, $snapshot);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function present(Quotation $quotation, array $definition, array $values, ?InsurerQuoteSelection $selection, array $snapshot): array
    {
        $saved = $this->saved($definition, $values, $selection, $snapshot, $quotation);
        $value = '';
        $list = (string) ($definition['list'] ?? '');
        $note = (string) $definition['note'];
        $bucket = (string) $definition['bucket'];
        $matchedDescription = '';
        $mappingSource = '';
        $mappingStatus = '';
        $options = [];

        if ($definition['kind'] === 'enumeration' && $saved !== '' && $list !== '') {
            $resolved = $this->enumerations->resolve(
                $quotation,
                $list,
                $saved,
                $definition['nvt'],
                (string) $definition['label'],
                false,
                (bool) ($definition['exact'] ?? false),
                (bool) ($definition['brand_only'] ?? false),
            );
            $value = $resolved['code'];
            $note = $resolved['note'] !== '' ? $resolved['note'] : $note;
            $bucket = $value !== '' ? self::AWAITING_UAT : self::AWAITING_ENUMERATION;
            $matchedDescription = (string) ($resolved['description'] ?? '');
            $mappingSource = (string) ($resolved['source'] ?? '');
            $mappingStatus = (string) ($resolved['status'] ?? '');
            $options = ($definition['exact'] ?? false) === true && is_array($resolved['options'] ?? null)
                ? $resolved['options']
                : [];
        } elseif ($definition['kind'] === 'enumeration' && $saved !== '' && $list === '') {
            $bucket = self::AWAITING_ENUMERATION;
            $note = $definition['label'].' is saved as '.$saved.'. No Open GI list name is confirmed, so it was not written.';
        } elseif (in_array($definition['kind'], ['text', 'integer', 'date', 'money'], true) && $saved !== '') {
            $value = $saved;
            $bucket = self::AWAITING_UAT;
        } elseif ($saved === '' && $definition['kind'] !== 'none') {
            $bucket = $definition['empty'];
        }

        if ($definition['frame'] === 'PC' && $definition['field'] === 'hire') {
            [$saved, $value, $bucket, $note] = $this->usageFlag($values, 'public', $list, $quotation, $note);
        }

        if ($definition['frame'] === 'PC' && $definition['field'] === 'private.hire') {
            [$saved, $value, $bucket, $note] = $this->usageFlag($values, 'private', $list, $quotation, $note);
        }

        if ($definition['frame'] === 'PC' && $definition['field'] === 'accconv') {
            [$saved, $value, $bucket, $note] = $this->indicator($values, ['accidents', 'convictions', 'claims'], $list, $quotation, 'Accidents or convictions');
        }

        if ($definition['field'] === 'tran.ref' && $value !== '' && mb_strlen($value) > 6) {
            $note = 'Open GI keeps six characters. '.$value.' is sent as '.$this->shortReference($value).'. The full NVT reference stays on the quotation.';
            $value = $this->shortReference($value);
        }

        if ($definition['field'] === 'model' && $value !== '' && mb_strlen($value) > 20) {
            $note = 'Open GI keeps 20 characters. '.$value.' is sent as '.mb_substr($value, 0, 20).'. The full model stays in Eòlas.';
            $value = mb_substr($value, 0, 20);
        }

        return [
            'frame' => $definition['frame'],
            'field' => $definition['field'],
            'label' => $definition['label'],
            'bucket' => $bucket,
            'saved' => $saved,
            'value' => $value,
            'list' => $value !== '' && $list !== '' ? $list : '',
            'table' => $list,
            'matched_description' => $matchedDescription,
            'mapping_source' => $mappingSource,
            'mapping_status' => $mappingStatus,
            'options' => $options,
            'note' => $note,
            'writable' => $bucket === self::AWAITING_UAT && $value !== '',
        ];
    }

    private function shortReference(string $reference): string
    {
        return mb_substr($reference, 0, 6);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function usageFlag(array $values, string $hire, string $list, Quotation $quotation, string $note): array
    {
        $usage = strtolower($this->answer($values, ['usage']));
        $matches = $hire === 'public'
            ? str_contains($usage, 'public')
            : str_contains($usage, 'private');

        if ($usage === '') {
            return ['', '', self::NOT_CAPTURED, $note];
        }

        if (! $matches) {
            return [$this->answer($values, ['usage']), '', self::AWAITING_ENUMERATION, 'Vehicle usage is saved. This flag is used only for '.$hire.' hire, and no Open GI code is confirmed, so it was not written.'];
        }

        if ($list === '') {
            return [$this->answer($values, ['usage']), '', self::AWAITING_ENUMERATION, 'Vehicle usage is saved. No Open GI code is confirmed for this element, so it was not written.'];
        }

        $resolved = $this->enumerations->resolve($quotation, $list, $this->answer($values, ['usage']), null, 'Vehicle usage', false);

        if ($resolved['code'] === '') {
            return [$this->answer($values, ['usage']), '', self::AWAITING_ENUMERATION, $resolved['note']];
        }

        return [$this->answer($values, ['usage']), $resolved['code'], self::AWAITING_UAT, $resolved['note']];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function indicator(array $values, array $keys, string $list, Quotation $quotation, string $label): array
    {
        $answers = [];

        foreach ($keys as $key) {
            $text = strtolower($this->answer($values, [$key]));

            if ($text !== '') {
                $answers[$key] = $text;
            }
        }

        if ($answers === []) {
            return ['', '', self::NOT_CAPTURED, $label.' is not captured. Individual records are not sent.'];
        }

        $yes = array_filter($answers, fn (string $answer): bool => in_array($answer, ['yes', 'y'], true));
        $no = array_filter($answers, fn (string $answer): bool => in_array($answer, ['no', 'n'], true));
        $saved = implode(', ', $answers);

        if ($list === '' || (count($yes) === 0 && count($no) !== count($answers))) {
            return [$saved, '', self::AWAITING_ENUMERATION, $label.' is saved. No Open GI yes or no code is confirmed, so it was not written.'];
        }

        $resolved = $this->enumerations->resolve($quotation, $list, $yes === [] ? 'no' : 'yes', null, $label, false);

        if ($resolved['code'] === '') {
            return [$saved, '', self::AWAITING_ENUMERATION, $resolved['note']];
        }

        return [$saved, $resolved['code'], self::AWAITING_UAT, $resolved['note'].' Individual records are not sent.'];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $snapshot
     */
    private function saved(array $definition, array $values, ?InsurerQuoteSelection $selection, array $snapshot, Quotation $quotation): string
    {
        return match ($definition['source']) {
            'answer' => $this->cast($definition['kind'], $this->answer($values, $definition['keys'])),
            'insurer_premium' => $this->money($snapshot['total'] ?? null),
            'open_gi_adjustment' => $this->openGiAdjustment($selection, $snapshot),
            'net_premium' => $this->money($snapshot['pre_ipt_premium'] ?? null),
            'original_premium' => $this->originalPremium($snapshot),
            'quoted_date' => $selection?->selected_at?->timezone(config('app.timezone'))->format('d/m/Y') ?? '',
            'quoted_by' => trim((string) config('integrations.providers.open_gi_interchange.exec')),
            'insurer_name' => trim((string) ($selection?->insurer_name ?? '')),
            'tran_ref' => $this->text($snapshot['quote_reference'] ?? null),
            'transaction_type' => 'New Business',
            'webref' => trim((string) $quotation->reference),
            default => '',
        };
    }

    /**
     * Discount or increase for NEGX/charge.amt. The broker fee stays in Eòlas.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function openGiAdjustment(?InsurerQuoteSelection $selection, array $snapshot): string
    {
        $option = $selection?->option;

        if ($option instanceof InsurerQuoteOption) {
            $shown = $this->prices->display($option);
            $price = is_array($shown['price'] ?? null) ? $shown['price'] : [];

            return $this->signedAdjustment(
                $this->money($price['commission_discount'] ?? null),
                $this->money($price['broker_charge'] ?? null),
                $this->money($option->agent_fee_adjustment),
            );
        }

        $adjustment = is_array($snapshot['adjustment'] ?? null) ? $snapshot['adjustment'] : [];

        return $this->signedAdjustment($this->money($adjustment['commission_discount'] ?? null), '0.00', '0.00');
    }

    private function signedAdjustment(string $discount, string $increase, string $fee): string
    {
        $discountAmount = BigDecimal::of($discount !== '' ? $discount : '0');
        $increaseAmount = BigDecimal::of($increase !== '' ? $increase : '0');
        $feeAmount = $fee !== '' && BigDecimal::of($fee)->isPositive() ? BigDecimal::of($fee) : BigDecimal::zero();
        $commercialIncrease = $increaseAmount->minus($feeAmount);

        if ($commercialIncrease->isNegative()) {
            $commercialIncrease = BigDecimal::zero();
        }

        $net = $commercialIncrease->minus($discountAmount);

        if ($net->isZero()) {
            return '';
        }

        return (string) $net->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function originalPremium(array $snapshot): string
    {
        $premium = $this->money($snapshot['total'] ?? null);
        $gross = $this->money($snapshot['gross_premium'] ?? null);

        if ($gross === '' || $gross === $premium) {
            return '';
        }

        return $gross;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function definitions(): array
    {
        $uat = fn (string $frame, string $field, string $label, string $kind, array $keys, string $note, string $empty = self::NOT_CAPTURED): array => [
            'frame' => $frame, 'field' => $field, 'label' => $label, 'bucket' => self::AWAITING_UAT,
            'kind' => $kind, 'keys' => $keys, 'list' => null, 'nvt' => null, 'source' => 'answer', 'note' => $note, 'empty' => $empty,
        ];
        $enum = fn (string $frame, string $field, string $label, array $keys, ?string $list, ?string $nvt, string $note, bool $exact = false, bool $brandOnly = false): array => [
            'frame' => $frame, 'field' => $field, 'label' => $label, 'bucket' => self::AWAITING_ENUMERATION,
            'kind' => 'enumeration', 'keys' => $keys, 'list' => $list, 'nvt' => $nvt, 'source' => 'answer', 'note' => $note, 'empty' => self::NOT_CAPTURED,
            'exact' => $exact, 'brand_only' => $brandOnly,
        ];
        $held = fn (string $frame, string $field, string $label, string $bucket, string $note): array => [
            'frame' => $frame, 'field' => $field, 'label' => $label, 'bucket' => $bucket,
            'kind' => 'none', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'none', 'note' => $note, 'empty' => $bucket,
        ];
        $money = fn (string $frame, string $field, string $label, string $source, string $note, string $empty): array => [
            'frame' => $frame, 'field' => $field, 'label' => $label, 'bucket' => self::AWAITING_UAT,
            'kind' => 'money', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => $source, 'note' => $note, 'empty' => $empty,
        ];

        return [
            $uat('PC', 'postcode', 'Driver postcode', 'text', ['postcode'], 'The saved correspondence postcode. p.cm/PCODE remains the production field.'),
            $uat('PC', 'ukdate', 'UK residency date', 'date', ['uk_resident_since', 'resident_date'], 'Written only when a residency date is saved. A yes answer to residency since birth does not invent a date.'),
            $enum('PC', 'homeowner', 'Home ownership', ['homeowner'], null, null, 'Home ownership is captured for private car. No Open GI list is confirmed.'),
            $enum('PC', 'status', 'Employment status', ['employment_status'], 'UQR07', null, 'Written only when one stored UQR07 description matches.'),
            $enum('PC', 'ft.occup', 'Full-time occupation', ['occupation_code', 'occupation'], 'UQR35', 'Occupation', 'The deprecated occupation element is not used. An NVT occupation code is not sent unless one UQR35 description matches.'),
            $enum('PC', 'ft.bus.cat', 'Business category', ['employers_business', 'employer_business_type', 'employment_code'], 'field:Person/Occupation/BusType', 'Employer', 'Written only when one stored business-category description matches. The NVT employer code is not sent.'),
            $enum('PC', 'drivertitle', 'Driver title', ['title'], 'uQRTL', null, 'Written only when one stored uQRTL description matches. p.cm/TITLE remains the production field.'),
            $enum('PC', 'marital.status', 'Marital status', ['marital_status'], 'UQR17', 'MaritalStatus', 'Written only when one stored UQR17 description matches. p.cm/MAR remains the production field.'),
            $enum('PC', 'licence', 'Driving licence type', ['licence_type'], 'field:Person/LicType', 'LicenceType', 'Written only when one stored licence description matches. Full UK manual and full UK automatic both use the stored Full code. The NVT code is not sent on its own.'),
            $enum('PC', 'licence.country', 'Driving licence country', ['licence_country'], null, null, 'Licence country is captured for private car. No Open GI list is confirmed.'),
            $uat('PC', 'dateobt', 'Date licence obtained', 'date', ['licence_date'], 'The saved driving-test or licence date.'),
            $held('PC', 'drivlicnoned', 'Driving licence number', self::AWAITING_DEFINITION, 'The licence number is captured. The frame report only gives the truncated alias drivlicnoned, so it is not sent.'),
            [
                'frame' => 'PC', 'field' => 'bopostcode', 'label' => 'Base office postcode', 'bucket' => self::NOT_CAPTURED,
                'kind' => 'text', 'keys' => ['base_office_postcode'], 'list' => null, 'nvt' => null, 'source' => 'answer',
                'note' => 'The mapping is ready, but taxi and private car do not ask for a base-office postcode.', 'empty' => self::NOT_CAPTURED,
            ],
            $enum('PC', 'hire', 'Public hire', ['usage'], null, null, 'Used when the saved vehicle usage is public hire. No Open GI code is confirmed.'),
            $enum('PC', 'private.hire', 'Private hire', ['usage'], null, null, 'Used when the saved vehicle usage is private hire. No Open GI code is confirmed.'),
            $enum('PC', 'commuting', 'Commuting', ['commuting'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'personal.bsness', 'Personal business use', ['personal_business'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'anothers.bsness', 'Another business use', ['another_business'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'carriageofgoods', 'Carriage of goods', ['carriage_of_goods'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'emp.business', 'Employer business use', ['employer_business'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'ncb.country', 'No-claims country', ['ncb_country'], null, null, 'No-claims country is captured for private car. No Open GI list is confirmed. This is not PC/ncb.type.'),
            $enum('PC', 'accconv', 'Accidents or convictions indicator', ['accidents', 'convictions', 'claims'], 'field:Person/HasAccidents', null, 'Written as the stored yes or no indicator. Yes when any saved answer is yes, and no when every saved answer is no. Individual records are not sent.'),
            $enum('PC', 'nonmotorconvs', 'Non-motor convictions', ['non_rta_convictions'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('PC', 'inscancelled', 'Insurance cancelled', ['insurance_cancelled'], 'field:Policy/InsCancelled', null, 'Written only when the saved yes or no matches the stored Open GI answer.'),
            $enum('PC', 'termsapplied', 'Terms applied', ['terms_applied'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $held('PC', 'refusedinsuranc', 'Insurance refused', self::AWAITING_DEFINITION, 'The answer is captured. The frame report truncates the element name, so it is not sent.'),
            $held('PC', 'increasedpremiu', 'Increased premium', self::AWAITING_DEFINITION, 'The frame report truncates the element name. The declaration is not sent.'),
            $held('PC', 'additional-drivers', 'Additional drivers', self::AWAITING_DEFINITION, 'Additional drivers are captured. No repeating create-apm frame was supplied.'),
            $held('PC', 'claims', 'Claims', self::AWAITING_DEFINITION, 'Claim answers are captured. No repeating create-apm frame was supplied.'),
            $held('PC', 'accidents', 'Accidents', self::AWAITING_DEFINITION, 'Accident answers are captured. No repeating create-apm frame was supplied.'),
            $held('PC', 'convictions', 'Convictions', self::AWAITING_DEFINITION, 'Conviction answers are captured. No repeating create-apm frame was supplied.'),
            $held('PC', 'penalty-points', 'Penalty points', self::AWAITING_DEFINITION, 'No create-apm element for penalty points was supplied.'),
            $held('PC', 'medical', 'Medical conditions', self::AWAITING_DEFINITION, 'Medical answers are captured. No create-apm element was supplied.'),
            $held('PC', 'restrictions', 'Driving restrictions', self::AWAITING_DEFINITION, 'No create-apm element for driving restrictions was supplied.'),
            $held('PC', 'previous-insurer', 'Previous insurance', self::AWAITING_DEFINITION, 'Previous insurer is captured for private car. No create-apm element was supplied.'),
            $held('PC', 'security', 'Vehicle security', self::AWAITING_DEFINITION, 'Alarm, immobiliser and tracker answers are captured. No create-apm element name was supplied.'),
            $held('PC', 'occupation', 'Deprecated occupation', self::UNSUPPORTED, 'The frame report marks occupation as deprecated. ft.occup is the candidate and is used only when UQR35 matches.'),
            $held('PC', 'driver.status', 'Driving status', self::NOT_CAPTURED, 'Eòlas does not ask for a separate driving status.'),
            $held('PC', 'disabled', 'Disabled', self::NOT_CAPTURED, 'Eòlas does not capture this answer. No is not assumed.'),
            $held('PC', 'number.of.tests', 'Driving tests', self::NOT_CAPTURED, 'Eòlas does not capture the number of driving tests.'),
            $held('PC', 'pt.occup', 'Part-time occupation', self::NOT_CAPTURED, 'Eòlas does not capture a part-time occupation.'),
            $held('PC', 'pt.bus.cat', 'Part-time business category', self::NOT_CAPTURED, 'Eòlas does not capture a part-time business category.'),
            $held('PC', 'pt.emp.status', 'Part-time employment status', self::NOT_CAPTURED, 'Eòlas does not capture a part-time employment status.'),
            $held('PC', 'ncbdate', 'No-claims base date', self::NOT_CAPTURED, 'No NCB base date is captured. The years shown on the main NCB field of a verified transfer came from PC/own.ncb.'),
            $held('PC', 'ncbprej', 'No-claims prejudiced', self::NOT_CAPTURED, 'Eòlas does not capture a prejudiced no-claims answer. Protected NCB is the separate verified field CF/protected.bonus.'),
            $held('PC', 'other.vehicles', 'Other vehicles', self::NOT_CAPTURED, 'Eòlas does not capture another vehicle for this transfer. PC/own.ncb is the working main NCB years field and is not reused here.'),

            $uat('CF', 'years.ncb', 'Main vehicle no-claims years', 'integer', ['ncb_years'], 'The frame report calls this the main vehicle years. A completed transfer echoed PC/own.ncb instead, and the Open GI screen showed those years on the main NCB field. The comprehensive transfer leaves this out so own.ncb is not removed or duplicated.'),
            $uat('CF', 'make', 'Vehicle make', 'text', ['make'], 'The saved manufacturer.'),
            $uat('CF', 'model', 'Vehicle model', 'text', ['model'], 'The saved model. Open GI keeps 20 characters. A longer model is shortened in the transfer and the full model stays in Eòlas.'),
            $uat('CF', 'engine.size', 'Engine capacity', 'integer', ['engine_size'], 'Engine capacity in cc.'),
            $enum('CF', 'fuel', 'Fuel type', ['fuel'], 'UQR32', null, 'Written only when one stored UQR32 description matches. The NVT fuel text is not sent on its own.'),
            $enum('CF', 'gears', 'Transmission', ['transmission'], 'field:Vehicle/Transmission', null, 'Written only when one stored transmission description matches.'),
            $uat('CF', 'value', 'Vehicle value', 'money', ['vehicle_value', 'estimated_value'], 'The saved vehicle value, without a currency symbol.'),
            $uat('CF', 'seats', 'Number of seats', 'integer', ['seats'], 'The saved number of seats.'),
            $uat('CF', 'doors', 'Number of doors', 'integer', ['doors'], 'Written when the saved risk or vehicle lookup stored a door count.'),
            $enum('CF', 'body', 'Vehicle body', ['body'], 'QR47', null, 'Written only when one QR47 description stored for this brand matches the saved body exactly. The vehicle description is not sent.', true, true),
            $uat('CF', 'purchasedate', 'Vehicle purchase date', 'date', ['purchase_date'], 'The saved purchase date.'),
            $enum('CF', 'modified', 'Vehicle modifications', ['vehicle_modified'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list. Modification details are not sent as free text.'),
            $enum('CF', 'parking', 'Overnight parking', ['overnight_parking', 'kept_overnight'], 'UQR33', 'VehicleKeptNight', 'Written only when one stored UQR33 description matches.'),
            $enum('CF', 'cover', 'Cover level', ['cover_type', 'cover_required'], 'UQR30', 'CoverType', 'Written only when one stored UQR30 description matches.'),
            $uat('CF', 'vol.xs', 'Voluntary excess', 'money', ['voluntary_excess'], 'The voluntary excess saved on the risk. This is not the policy excess.'),
            $held('CF', 'compxs', 'Compulsory excess', self::NOT_RETURNED, 'NVT scheme rows return RSS_POLXS as the policy excess and do not return a separate compulsory excess. RSS_POLXS is not written here.'),
            $held('CF', 'ins.scheme', 'Insurer scheme', self::UNSUPPORTED, 'RSS_SCHEMENAME and any stored scheme id are NVT values. They are not written to CF/ins.scheme.'),
            $held('CF', 'class.of.use', 'Class of use', self::AWAITING_DEFINITION, 'The PC frame has separate use flags. No confirmed CF/class.of.use value table was supplied.'),
            $held('CF', 'car.code', 'Open GI vehicle identifier', self::AWAITING_DEFINITION, 'The NVT ABI code is not an Open GI car code. No Open GI vehicle identifier is stored, so car.code is not sent. Make, model and the other saved vehicle facts can be sent as their own fields.'),
            $held('CF', 'type', 'Vehicle type', self::AWAITING_DEFINITION, 'No confirmed CF/type value is stored separately from the model description.'),
            $held('CF', 'date.made', 'Date made', self::NOT_CAPTURED, 'The year of manufacture is saved. A manufacture date is not, so date.made is not filled with 1 January.'),
            $enum('CF', 'lhd', 'Left-hand drive', ['left_hand_drive'], null, null, 'A yes or no answer is not turned into an Open GI code. Right-hand drive is not inverted into this field.'),
            $enum('CF', 'ever.insured', 'Ever held insurance', ['ever_insured'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $uat('CF', 'current.insurer', 'Last insurer', 'text', ['previous_insurer', 'current_insurer'], 'The saved previous insurer name. It is not an Open GI insurer code.'),
            $held('CF', 'previouspayment', 'Previous insurance payment', self::NOT_CAPTURED, 'Eòlas does not capture the previous insurance payment.'),
            $held('CF', 'yearstenure', 'Years tenure', self::NOT_CAPTURED, 'Eòlas does not capture years with the previous insurer.'),
            $held('CF', 'drivers', 'Drivers', self::AWAITING_DEFINITION, 'No confirmed CF/drivers value was supplied. Additional drivers stay off the message until a repeating frame is confirmed.'),
            $held('CF', 'no.named', 'Number of named drivers', self::NOT_CAPTURED, 'Eòlas does not store a named-driver count for this transfer.'),
            $held('CF', 'windscreen', 'Windscreen', self::NOT_CAPTURED, 'Eòlas does not capture a windscreen cover answer.'),
            $held('CF', 'term', 'Policy term', self::NOT_CAPTURED, 'Eòlas does not capture a policy term separately from the cover date.'),
            $held('CF', 'step.back', 'Step back', self::NOT_CAPTURED, 'Eòlas does not capture a step-back answer.'),
            $enum('CF', 'alarm.type', 'Alarm type', ['alarm_type', 'alarm_make'], null, null, 'An alarm answer is not sent until an Open GI list is confirmed.'),
            $enum('CF', 'alarm.fitted', 'Alarm fitted', ['alarm_fitted', 'has_security'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('CF', 'immob.type', 'Immobiliser type', ['immobiliser_type', 'immobiliser_make'], null, null, 'An immobiliser answer is not sent until an Open GI list is confirmed.'),
            $enum('CF', 'immob.fitted', 'Immobiliser fitted', ['immobiliser_fitted'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('CF', 'tracker.type', 'Tracker type', ['tracker_type', 'tracker_make'], null, null, 'A tracker answer is not sent until an Open GI list is confirmed.'),
            $enum('CF', 'tracker.fitted', 'Tracker fitted', ['tracker_fitted'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),
            $enum('CF', 'abs', 'ABS', ['abs'], null, null, 'A yes or no answer is not turned into an Open GI code without a confirmed list.'),

            $money('NEGX', 'premium', 'Insurer premium', 'insurer_premium', 'The selected insurer premium. This is not the customer total after an Eòlas broker charge.', self::NOT_RETURNED),
            $money('NEGX', 'tran.value', 'Transaction value', 'insurer_premium', 'Open GI rejected a premium without this amount as a zero transaction value. The historical export used the same amount as premium. The customer total is not used.', self::NOT_RETURNED),
            $money('NEGX', 'charge.amt', 'Discount or increase', 'open_gi_adjustment', 'The selected discount is sent as a negative fee and an increase as a positive fee. The broker fee stays in Eòlas and is not sent. A zero adjustment is left out.', self::NOT_CAPTURED),
            $money('NEGX', 'net.premium', 'Net premium', 'net_premium', 'Written only when a premium before IPT was stored. It is not calculated by subtracting IPT from the scheme premium.', self::NOT_RETURNED),
            $money('NEGX', 'original.prem', 'Original premium', 'original_premium', 'Written only when the stored gross premium is a different amount from the scheme premium.', self::NOT_RETURNED),
            [
                'frame' => 'NEGX', 'field' => 'quoted', 'label' => 'Quoted date', 'bucket' => self::AWAITING_UAT,
                'kind' => 'date', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'quoted_date',
                'note' => 'The date the insurer was selected in Eòlas.', 'empty' => self::NOT_CAPTURED,
            ],
            [
                'frame' => 'NEGX', 'field' => 'quotedby', 'label' => 'Quoted by', 'bucket' => self::AWAITING_UAT,
                'kind' => 'text', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'quoted_by',
                'note' => 'The configured Open GI executive initials. Nothing is invented when that setting is empty.', 'empty' => self::NOT_CAPTURED,
            ],
            [
                'frame' => 'NEGX', 'field' => 'insurer', 'label' => 'Selected insurer', 'bucket' => self::AWAITING_ENUMERATION,
                'kind' => 'enumeration', 'keys' => [], 'list' => 'INSC', 'nvt' => null, 'source' => 'insurer_name',
                'exact' => true, 'brand_only' => true,
                'note' => 'Written only when the selected NVT insurer name matches one INSC description stored for this brand. The NVT name is not sent, and p.py/INSURER stays off.', 'empty' => self::NOT_RETURNED,
            ],
            [
                'frame' => 'NEGX', 'field' => 'tran.ref', 'label' => 'NVT quotation reference', 'bucket' => self::AWAITING_UAT,
                'kind' => 'text', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'tran_ref',
                'note' => 'Open GI keeps the first six characters. The full NVT reference stays on the quotation and is not used as the unique prospect identifier.', 'empty' => self::NOT_RETURNED,
            ],
            [
                'frame' => 'NEGX', 'field' => 'tran.type', 'label' => 'Transaction type', 'bucket' => self::AWAITING_UAT,
                'kind' => 'text', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'transaction_type',
                'note' => 'New business quotations use the verified value New Business.', 'empty' => self::NOT_CAPTURED,
            ],
            $held('NEGX', 'le.option', 'Legal expenses option', self::NOT_RETURNED, 'NVT does not return a selected legal-expenses option on the scheme row. No is not assumed.'),
            $held('NEGX', 'addons', 'Add-ons', self::NOT_RETURNED, 'Optional cover is returned once for the panel in Content.AddOns. A scheme row does not say which add-on was selected, so addons is not set to No.'),
            $held('NEGX', 'KEY', 'NEGX record key', self::UNSUPPORTED, 'Open GI allocates this key.'),

            [
                'frame' => 'EC', 'field' => 'webref', 'label' => 'Eòlas quotation reference', 'bucket' => self::AWAITING_UAT,
                'kind' => 'text', 'keys' => [], 'list' => null, 'nvt' => null, 'source' => 'webref',
                'note' => 'The Eòlas quotation reference. The NVT reference stays on the quotation and is not overwritten.', 'empty' => self::NOT_CAPTURED,
            ],
            $money('EC', 'premium', 'Insurer premium', 'insurer_premium', 'The same selected scheme premium as NEGX/premium. It is not a second amount.', self::NOT_RETURNED),
            $held('EC', 'aggregator', 'Aggregator', self::NOT_CAPTURED, 'No aggregator identity is confirmed for this transfer. The historical Riviera_Requestor value is not used.'),
            $held('EC', 'ocpregistered', 'OCP registered', self::NOT_CAPTURED, 'Eòlas does not capture this answer. No is not assumed.'),
            $held('EC', 'KEY', 'EC record key', self::UNSUPPORTED, 'Open GI allocates this key.'),
            $held('p.py', 'INSURER', 'Policy insurer code', self::UNSUPPORTED, 'Open GI rejected insurer names and NVT scheme codes for this element.'),
        ];
    }

    /**
     * @return list<array{nvt: string, stored: string, open_gi: string, meaning: string}>
     */
    public function nvtFields(): array
    {
        return [
            ['nvt' => 'RSS_INSURER', 'stored' => 'insurer name', 'open_gi' => 'NEGX/insurer through INSC', 'meaning' => 'NVT insurer name. Open GI receives an INSC code only when this brand has one exact description match.'],
            ['nvt' => 'RSS_SCHEMENAME', 'stored' => 'scheme name', 'open_gi' => 'Not CF/ins.scheme', 'meaning' => 'Scheme name. It is not an Open GI scheme code.'],
            ['nvt' => 'RSS_REFERENCE', 'stored' => 'external reference and snapshot quote_reference', 'open_gi' => 'NEGX/tran.ref', 'meaning' => 'NVT quotation reference. EC/webref is the Eòlas reference.'],
            ['nvt' => 'RSS_PREMIUM', 'stored' => 'premium, total and gross_premium', 'open_gi' => 'NEGX/premium and EC/premium', 'meaning' => 'Scheme premium. It is also stored as gross because NVT does not return a separate gross amount.'],
            ['nvt' => 'RSS_INSPREMTAX', 'stored' => 'ipt', 'open_gi' => 'No confirmed element', 'meaning' => 'Insurance premium tax. It is not subtracted to invent a net premium.'],
            ['nvt' => 'RSS_FEE', 'stored' => 'fees', 'open_gi' => 'No confirmed element', 'meaning' => 'One fee amount. It is not split into broker and insurer fees.'],
            ['nvt' => 'RSS_VOLXS', 'stored' => 'voluntary excess', 'open_gi' => 'CF/vol.xs', 'meaning' => 'Voluntary excess. The risk answer is used when it is saved.'],
            ['nvt' => 'RSS_POLXS', 'stored' => 'policy excess', 'open_gi' => 'Not CF/compxs', 'meaning' => 'Policy excess. A separate compulsory excess is not in the scheme row.'],
            ['nvt' => 'RS_PREMIUM', 'stored' => 'Not stored as an insurer quote', 'open_gi' => 'Not used', 'meaning' => 'The panel aggregate. It is excluded so it is not added to the scheme premium.'],
            ['nvt' => 'VRS_PREMIUM', 'stored' => 'Not stored as an insurer quote', 'open_gi' => 'Not used', 'meaning' => 'The vehicle copy of the panel aggregate.'],
            ['nvt' => 'Content.AddOns', 'stored' => 'Panel add-ons when the reader keeps them', 'open_gi' => 'Not NEGX/addons', 'meaning' => 'Name, code, included, premium and description for the whole panel. Not a selected scheme add-on.'],
            ['nvt' => 'No commission element', 'stored' => 'Not returned', 'open_gi' => 'Not used', 'meaning' => 'An Eòlas commission discount is not NVT commission.'],
            ['nvt' => 'No payment-option element', 'stored' => 'Not returned', 'open_gi' => 'Not used', 'meaning' => 'Instalments and deposit are not in the scheme row.'],
            ['nvt' => 'No total-payable element', 'stored' => 'Customer total is calculated in Eòlas', 'open_gi' => 'Not added to NEGX/tran.value', 'meaning' => 'An Eòlas broker charge can make the customer total differ from the insurer premium. NEGX/tran.value uses the insurer premium.'],
            ['nvt' => 'Any other RSS_ value', 'stored' => 'response_data.source on the insurer option', 'open_gi' => 'Not mapped until its meaning is known', 'meaning' => 'Kept from the scheme row instead of being discarded. The NVT request is unchanged.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     */
    private function answer(array $values, array $keys): string
    {
        foreach ($keys as $key) {
            $text = $this->text($values[$key] ?? null);

            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private function cast(string $kind, string $value): string
    {
        return match ($kind) {
            'date' => $this->date($value),
            'integer' => preg_match('/^\d+$/', $value) === 1 ? $value : '',
            'money' => $this->money($value),
            'text', 'enumeration' => $value,
            default => '',
        };
    }

    private function date(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $iso = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($iso instanceof DateTimeImmutable) {
            return $iso->format('d/m/Y');
        }

        $shown = DateTimeImmutable::createFromFormat('!d/m/Y', $value);

        return $shown instanceof DateTimeImmutable ? $shown->format('d/m/Y') : '';
    }

    private function money(mixed $value): string
    {
        $text = str_replace([',', '£', ' '], '', $this->text($value));

        if ($text === '' || ! is_numeric($text)) {
            return '';
        }

        return number_format((float) $text, 2, '.', '');
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Quotation $quotation): array
    {
        $proposal = $quotation->latestVersion?->proposal_data;
        $proposal = is_array($proposal) ? $proposal : [];
        $risk = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $snapshot = is_array($proposal['motor_risk']['vehicle_lookup_snapshot'] ?? null)
            ? $proposal['motor_risk']['vehicle_lookup_snapshot']
            : [];

        if ($quotation->product?->code === 'taxi') {
            foreach ($proposal['answers'] ?? [] as $section) {
                if (is_array($section)) {
                    $risk = array_merge($section, $risk);
                }
            }
        }

        $snapshots = [$snapshot];
        $encoded = $risk['vehicle_lookup_snapshot'] ?? null;

        if (is_string($encoded) && $encoded !== '') {
            $decoded = json_decode($encoded, true);

            if (is_array($decoded)) {
                $snapshots[] = $decoded;
            }
        }

        foreach (['doors', 'body', 'purchase_date', 'left_hand_drive'] as $key) {
            if ($this->text($risk[$key] ?? null) !== '') {
                continue;
            }

            foreach ($snapshots as $item) {
                if ($this->text($item[$key] ?? null) !== '') {
                    $risk[$key] = $item[$key];

                    break;
                }
            }
        }

        return $risk;
    }

    private function selection(Quotation $quotation): ?InsurerQuoteSelection
    {
        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->with('option')
            ->latest('selected_at')
            ->first();

        return $selection instanceof InsurerQuoteSelection ? $selection : null;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function append(DOMDocument $dom, string $frame, array $fields): void
    {
        $policy = $dom->getElementsByTagName('apmpolicy')->item(0);

        if (! $policy instanceof DOMElement) {
            return;
        }

        $node = null;

        foreach ($policy->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === $frame) {
                $node = $child;
                break;
            }
        }

        if (! $node instanceof DOMElement) {
            $node = $dom->createElement($frame);
            $policy->appendChild($node);
        }

        foreach ($fields as $name => $value) {
            $element = $dom->createElement($name);
            $element->appendChild($dom->createTextNode($value));
            $node->appendChild($element);
        }
    }
}
