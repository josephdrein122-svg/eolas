<?php

namespace App\Communications;

use App\Models\EmailMessage;

class NullEmailProvider implements EmailProvider
{
    public function send(EmailMessage $message): array
    {
        return [
            'sent' => false,
            'message' => 'Email delivery is not connected. The message was not sent.',
        ];
    }
}
