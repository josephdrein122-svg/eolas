<?php

namespace App\Communications;

use App\Models\TelephoneCall;

class NullTelephonyProvider implements TelephonyProvider
{
    public function place(TelephoneCall $call): array
    {
        return [
            'placed' => false,
            'message' => 'Telephony is not connected. The call was not placed.',
        ];
    }
}
