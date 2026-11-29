<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** sms.ir "verify" (template) API; same request shape the legacy platform uses. */
class SmsIrProvider implements SmsProvider
{
    public function send(string $mobile, int $templateId, array $parameters): SmsResult
    {
        try {
            $response = Http::withHeaders(['Accept' => 'text/plain', 'x-api-key' => (string) config('crm.sms.api_key')])
                ->asJson()
                ->timeout(10)
                ->post(rtrim((string) config('crm.sms.base_url'), '/').'/v1/send/verify', [
                    'mobile' => $mobile,
                    'templateId' => $templateId,
                    'parameters' => $parameters,
                ]);
        } catch (ConnectionException $e) {
            // Timeout or dropped connection: the provider may have accepted it.
            return new SmsResult('unknown', 'connection', null, 'پاسخی از سرویس پیامک دریافت نشد؛ وضعیت نامشخص است.');
        }

        $code = (string) $response->status();

        return match (true) {
            $response->successful() => new SmsResult('sent', $code, ($id = $response->json('data.messageId')) !== null ? (string) $id : null),
            $response->status() === 429 => new SmsResult('failed', $code, null, 'سقف درخواست سرویس پیامک پر شده است؛ بعداً تلاش کنید.'),
            $response->serverError() => new SmsResult('unknown', $code, null, 'خطای سرویس پیامک؛ وضعیت نامشخص است.'),
            default => new SmsResult('failed', $code, null, (string) ($response->json('message') ?? 'ارسال پیامک رد شد.')),
        };
    }

    /**
     * Checks an API key by reading the account credit (sends nothing).
     *
     * @return array{ok: bool, message: string}
     */
    public function credit(string $apiKey, string $baseUrl): array
    {
        try {
            $response = Http::withHeaders(['Accept' => 'application/json', 'x-api-key' => $apiKey])
                ->timeout(10)->get(rtrim($baseUrl, '/').'/v1/credit');
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'سرویس پیامک در دسترس نیست.'];
        }

        return $response->successful()
            ? ['ok' => true, 'message' => 'کلید معتبر است؛ اعتبار حساب: '.number_format((float) $response->json('data'))]
            : ['ok' => false, 'message' => 'کلید پذیرفته نشد: '.(string) ($response->json('message') ?? $response->status())];
    }
}
