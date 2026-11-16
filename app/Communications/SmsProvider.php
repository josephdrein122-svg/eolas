<?php

namespace App\Communications;

use App\Models\SmsMessage;

interface SmsProvider
{
    /**
     * @return array{sent: bool, message: string}
     */
    public function send(SmsMessage $message): array;
}
