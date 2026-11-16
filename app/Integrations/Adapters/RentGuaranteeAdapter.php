<?php

namespace App\Integrations\Adapters;

use App\Enums\IntegrationProvider;
use App\Integrations\AbstractIntegrationAdapter;

class RentGuaranteeAdapter extends AbstractIntegrationAdapter
{
    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::RentGuarantee;
    }
}
