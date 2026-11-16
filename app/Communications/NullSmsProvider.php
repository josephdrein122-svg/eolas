<?php

namespace App\Communications;

use App\Models\SmsMessage;

class NullSmsProvider implements SmsProvider
{
    public function send(SmsMessage $message): array
    {
        return [
            'sent' => false,
            'message' => 'SMS delivery is not connected. The message was not sent.',
        ];
    }
}
