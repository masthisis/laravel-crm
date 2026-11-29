<?php

namespace App\Services\Sms;

/** Outcome of one provider call. status: sent | failed | unknown (unknown = may or may not have been delivered; never retry blindly). */
final readonly class SmsResult
{
    public function __construct(
        public string $status,
        public ?string $providerStatus = null,
        public ?string $messageId = null,
        public ?string $error = null,
    ) {}
}
