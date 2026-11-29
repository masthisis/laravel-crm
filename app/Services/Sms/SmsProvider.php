<?php

namespace App\Services\Sms;

interface SmsProvider
{
    /**
     * Send one template message.
     *
     * @param  list<array{name: string, value: string}>  $parameters
     */
    public function send(string $mobile, int $templateId, array $parameters): SmsResult;
}
