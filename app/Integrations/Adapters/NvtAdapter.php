<?php

namespace App\Integrations\Adapters;

use App\Enums\IntegrationProvider;
use App\Integrations\AbstractIntegrationAdapter;

class NvtAdapter extends AbstractIntegrationAdapter
{
    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::Nvt;
    }
}
