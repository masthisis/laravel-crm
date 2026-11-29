<?php

namespace App\Services\Customers;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * «ورود به‌جای کاربر» on the PWA (arm-invest, spec 07 §4.2). The CRM
 * asks the PWA API for a one-time link; the PWA logs the operator,
 * signs the user in and owns the token. The CRM stores only its audit row.
 */
class PwaImpersonationClient
{
    public function __construct(private readonly LegacyCustomerWriter $writer) {}

    public function configured(): bool
    {
        return filled(config('crm.pwa.url')) && filled(config('crm.pwa.api_url')) && filled(config('crm.pwa.impersonation_secret'));
    }

    /** @return string the URL to open in a new tab */
    public function link(User $operator, int $userId, string $phone, ?string $ip = null): string
    {
        if (! $operator->can('customers.impersonate')) {
            throw CustomerActionRefused::forbidden();
        }
        if (! $this->configured()) {
            throw new CustomerActionRefused('ورود به اپلیکیشن تنظیم نشده است (CUSTOMER_PWA_*).', 503);
        }

        try {
            $response = Http::timeout(8)->connectTimeout(4)->acceptJson()
                ->withHeaders(['X-Impersonation-Key' => (string) config('crm.pwa.impersonation_secret')])
                ->post(rtrim((string) config('crm.pwa.api_url'), '/').'/impersonation/links', [
                    'phone' => $phone,
                    'operator' => mb_substr($operator->name.' #'.$operator->id, 0, 100),
                ]);
        } catch (ConnectionException) {
            throw new CustomerActionRefused('اپلیکیشن در دسترس نیست.', 502);
        }

        if ($response->status() === 422) {
            throw new CustomerActionRefused('این کاربر در اپلیکیشن پیدا نشد یا مسدود است.', 422);
        }

        $path = $response->json('path');
        if (! $response->successful() || ! is_string($path) || ! str_starts_with($path, '/')) {
            throw new CustomerActionRefused('اپلیکیشن ورود را نپذیرفت.', 502);
        }

        $this->writer->audit($operator, $userId, 'impersonate', ['target' => 'pwa'], $ip);

        return rtrim((string) config('crm.pwa.url'), '/').$path;
    }
}
