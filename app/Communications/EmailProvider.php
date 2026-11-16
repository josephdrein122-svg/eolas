<?php

namespace App\Communications;

use App\Models\EmailMessage;

interface EmailProvider
{
    /**
     * @return array{sent: bool, message: string}
     */
    public function send(EmailMessage $message): array;
}
