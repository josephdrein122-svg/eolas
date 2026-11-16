<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;

/**
 * One in-memory UAT getList for one prepared Riviera Motor list.
 * It is not stored in the environment and does not enable other Open GI calls.
 */
class HostedQuotesSingleUsePermit
{
    /**
     * Lists that can be granted one at a time. Granting a list does not send the request.
     *
     * @var list<string>
     */
    public const QUEUE = ['UQR08', 'UQR33', 'UQR30', 'UQR05', 'UQR07', 'UQR17', 'UQR35', 'UQR32', 'UQR19', 'UQR15', 'UQR99', 'UQR26'];

    /**
     * Field paths approved for one Riviera UAT Motor getList each.
     *
     * @var list<string>
     */
    public const FIELD_PATHS = [
        'Vehicle/Owner',
        'Vehicle/Keeper',
        'Vehicle/CoverType',
        'Vehicle/FuelType',
        'Vehicle/NightLocation',
        'Person/LicType',
        'Person/Occupation/EmpStat',
        'Person/MaritalStatus',
        'Person/Occupation/OccType',
        'Vehicle/Modified',
        'Person/HasConvictions',
        'Person/HasAccidents',
        'Policy/InsRefused',
        'Policy/InsCancelled',
        'Person/Incident/ClmType',
        'Person/Commuting',
        'Person/PersonalBus',
        'Person/EmpBus',
        'Person/AnothersBus',
        'Person/CarriageOfGoods',
        'Person/ExtendedUse',
        'Vehicle/PermittedDrivers',
        'Person/Occupation/BusType',
        'Person/Occupation/FullPart',
    ];

    private bool $armed = false;

    private bool $consumed = false;

    private ?string $listName = null;

    private ?string $fieldPath = null;

    private ?string $operation = null;

    private ?string $brokerReferenceOverride = null;

    private ?string $vehicleMake = null;

    private ?string $vehicleModel = null;

    public function grantRivieraUqr08(HostedQuotesSettings $settings): void
    {
        $this->grantRivieraMotorList($settings, 'UQR08');
    }

    public function grantRivieraMotorList(HostedQuotesSettings $settings, string $listName): void
    {
        if (! in_array($listName, self::QUEUE, true)) {
            throw new HostedQuotesException('not_authorised', 'That list is not in the prepared Motor retrieval queue. No request was sent.');
        }

        if (! $settings->addressesMatch()) {
            throw new HostedQuotesException('not_authorised', 'The single-use lookup needs the WSDL and endpoint on the same Hosted eQuotes environment. No request was sent.');
        }

        if ($settings->externalCallsAuthorised() || $settings->enumerationRetrievalAuthorised()) {
            throw new HostedQuotesException('not_authorised', 'The broad Hosted eQuotes switches are on. The single-use lookup was not granted.');
        }

        if ($this->armed) {
            throw new HostedQuotesException('not_authorised', 'A single-use lookup is already armed. No further request was sent.');
        }

        $this->consumed = false;
        $this->operation = 'getList';
        $this->listName = $listName;
        $this->fieldPath = null;
        $this->brokerReferenceOverride = null;
        $this->armed = true;
    }

    /**
     * One Vehicle/Owner lookup that uses a caller-supplied BrokerReference.
     * The configured broker reference is not read or replaced.
     */
    public function grantRivieraOwnerDiagnostic(HostedQuotesSettings $settings, string $brokerReference): void
    {
        $brokerReference = trim($brokerReference);

        if ($brokerReference === '') {
            throw HostedQuotesException::brokerReferenceMissing();
        }

        $this->grantRivieraMotorField($settings, 'Vehicle/Owner');
        $this->brokerReferenceOverride = $brokerReference;
    }

    public function brokerReferenceOverride(): ?string
    {
        return $this->armed() ? $this->brokerReferenceOverride : null;
    }

    public function grantRivieraMotorField(HostedQuotesSettings $settings, string $fieldPath): void
    {
        if (! in_array($fieldPath, self::FIELD_PATHS, true)) {
            throw new HostedQuotesException('not_authorised', 'That field path is not in the approved Motor lookup list. No request was sent.');
        }

        $this->guardUat($settings, 'The single-use field lookup');

        $this->consumed = false;
        $this->operation = 'getListField';
        $this->listName = null;
        $this->fieldPath = $fieldPath;
        $this->brokerReferenceOverride = null;
        $this->armed = true;
    }

    public function grantRivieraMotorSchemes(HostedQuotesSettings $settings): void
    {
        $this->guardUat($settings, 'The single-use scheme lookup');

        $this->consumed = false;
        $this->listName = null;
        $this->fieldPath = null;
        $this->brokerReferenceOverride = null;
        $this->operation = 'getSchemes';
        $this->armed = true;
    }

    public function armed(): bool
    {
        return $this->armed && ! $this->consumed;
    }

    public function consumed(): bool
    {
        return $this->consumed;
    }

    public function grantVehicleModels(HostedQuotesSettings $settings, string $make): void
    {
        $this->guardUat($settings, 'The vehicle model lookup');
        $make = trim($make);

        if ($make === '') {
            throw new HostedQuotesException('not_authorised', 'The Open GI make code is missing. No request was sent.');
        }

        $this->consumed = false;
        $this->operation = 'getVehicleModels';
        $this->listName = null;
        $this->fieldPath = null;
        $this->vehicleMake = $make;
        $this->vehicleModel = null;
        $this->brokerReferenceOverride = null;
        $this->armed = true;
    }

    public function grantVehicleSpecs(HostedQuotesSettings $settings, string $make, string $model): void
    {
        $this->guardUat($settings, 'The vehicle specification lookup');
        $make = trim($make);
        $model = trim($model);

        if ($make === '' || $model === '') {
            throw new HostedQuotesException('not_authorised', 'The Open GI make and model are required. No request was sent.');
        }

        $this->consumed = false;
        $this->operation = 'getVehicleSpecs';
        $this->listName = null;
        $this->fieldPath = null;
        $this->vehicleMake = $make;
        $this->vehicleModel = $model;
        $this->brokerReferenceOverride = null;
        $this->armed = true;
    }

    public function allowsRetrieval(Brand $brand, string $listName): bool
    {
        return $this->armed() && $this->operation === 'getList' && $brand->code === 'RIV' && $this->listName === $listName;
    }

    public function allowsSchemes(Brand $brand, string $product): bool
    {
        return $this->armed() && $this->operation === 'getSchemes' && $brand->code === 'RIV' && $product === 'Motor';
    }

    public function allowsField(Brand $brand, string $product, string $fieldPath): bool
    {
        return $this->armed()
            && $this->operation === 'getListField'
            && $brand->code === 'RIV'
            && $product === 'Motor'
            && $this->fieldPath === $fieldPath;
    }

    public function allowsCall(Brand $brand, string $operation, string $product, string $requestXml): bool
    {
        if (! $this->armed()) {
            return false;
        }

        if ($this->operation === 'getVehicleModels' || $this->operation === 'getVehicleSpecs') {
            return $this->allowsVehicle($brand, $operation, $product, $requestXml);
        }

        if ($this->operation === 'getListField') {
            if (! is_string($this->fieldPath)) {
                return false;
            }

            foreach (self::FIELD_PATHS as $path) {
                if ($path !== $this->fieldPath && str_contains($requestXml, '<Field>'.$path.'</Field>')) {
                    return false;
                }
            }

            return $brand->code === 'RIV'
                && $operation === 'getList'
                && $product === 'Motor'
                && str_contains($requestXml, '<Field>'.$this->fieldPath.'</Field>')
                && str_contains($requestXml, '<Product>Motor</Product>')
                && str_contains($requestXml, '<RequestorID>')
                && str_contains($requestXml, '<BrokerReference>')
                && ($this->brokerReferenceOverride === null || str_contains($requestXml, '<BrokerReference>'.$this->brokerReferenceOverride.'</BrokerReference>'))
                && str_contains($requestXml, '<StyleID>0</StyleID>')
                && ! str_contains($requestXml, '<ListName>')
                && ! str_contains($requestXml, '<Quote');
        }

        if ($this->operation === 'getSchemes') {
            return $brand->code === 'RIV'
                && $operation === 'getSchemes'
                && $product === 'Motor'
                && str_contains($requestXml, '<Product>Motor</Product>')
                && str_contains($requestXml, '<Country>UK</Country>')
                && str_contains($requestXml, '<RequestorID>')
                && ! str_contains($requestXml, '<ListName>')
                && ! str_contains($requestXml, '<Field>')
                && ! str_contains($requestXml, '<BrokerReference>')
                && ! str_contains($requestXml, '<Quote');
        }

        if (! is_string($this->listName)) {
            return false;
        }

        $expected = '<ListName>'.$this->listName.'</ListName>';

        if (! str_contains($requestXml, $expected)) {
            return false;
        }

        foreach (self::QUEUE as $name) {
            if ($name !== $this->listName && str_contains($requestXml, '<ListName>'.$name.'</ListName>')) {
                return false;
            }
        }

        return $brand->code === 'RIV'
            && $operation === 'getList'
            && $product === 'Motor'
            && str_contains($requestXml, '<Product>Motor</Product>')
            && ! str_contains($requestXml, '<Field>')
            && ! str_contains($requestXml, '<BrokerReference>')
            && ! str_contains($requestXml, '<Country>')
            && ! str_contains($requestXml, '<StyleID>');
    }

    public function consume(): void
    {
        $this->armed = false;
        $this->consumed = true;
        $this->brokerReferenceOverride = null;
        $this->vehicleMake = null;
        $this->vehicleModel = null;
    }

    private function allowsVehicle(Brand $brand, string $operation, string $product, string $requestXml): bool
    {
        $account = config('integrations.providers.hosted_quotes.brands.'.$brand->code.'.account');
        $make = $this->vehicleMake ?? '';

        if ($account !== 'riviera_group' || $make === '' || $operation !== $this->operation || $product !== 'Motor') {
            return false;
        }

        $shape = str_contains($requestXml, '<Product>Motor</Product>')
            && str_contains($requestXml, '<RequestorID>')
            && str_contains($requestXml, '<Make>'.$make.'</Make>')
            && str_contains($requestXml, '<Country>UK</Country>')
            && ! str_contains($requestXml, '<Quote')
            && ! str_contains($requestXml, '<BrokerReference>')
            && ! str_contains($requestXml, '<ListName>')
            && ! str_contains($requestXml, '<Brand')
            && ! str_contains($requestXml, '<SelectList');

        if ($this->operation === 'getVehicleModels') {
            return $shape && ! str_contains($requestXml, '<Model>');
        }

        return $shape && str_contains($requestXml, '<Model>'.$this->vehicleModel.'</Model>');
    }

    public function revoke(): void
    {
        $this->armed = false;
        $this->consumed = true;
        $this->brokerReferenceOverride = null;
    }

    private function guardUat(HostedQuotesSettings $settings, string $label): void
    {
        if (! $settings->addressesMatch()) {
            throw new HostedQuotesException('not_authorised', $label.' needs the WSDL and endpoint on the same Hosted eQuotes environment. No request was sent.');
        }

        if ($settings->externalCallsAuthorised() || $settings->enumerationRetrievalAuthorised()) {
            throw new HostedQuotesException('not_authorised', 'The broad Hosted eQuotes switches are on. '.$label.' was not granted.');
        }

        if ($this->armed) {
            throw new HostedQuotesException('not_authorised', 'A single-use lookup is already armed. No further request was sent.');
        }
    }
}
