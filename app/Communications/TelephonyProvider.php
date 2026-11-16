<?php

namespace App\Communications;

use App\Models\TelephoneCall;

interface TelephonyProvider
{
    /**
     * @return array{placed: bool, message: string}
     */
    public function place(TelephoneCall $call): array;
}
