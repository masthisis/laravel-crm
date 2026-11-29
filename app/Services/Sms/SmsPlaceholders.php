<?php

namespace App\Services\Sms;

use App\Models\CrmDiscount;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/** The only slots a template may use. Links are deliberately absent (the provider forbids them). */
class SmsPlaceholders
{
    /** key => [Persian label, typed by the agent?] */
    public const ALLOWED = [
        'lead_name' => ['نام مشتری', false],
        'agent_name' => ['نام کارشناس', false],
        'agent_code' => ['کد کارشناس', false],
        'discount_code' => ['کد تخفیف', true],
    ];

    public const DISCOUNT_PATTERN = '/^[A-Za-z0-9_-]{2,30}$/';

    /** @return array<string, string> key => label */
    public static function labels(): array
    {
        return array_map(fn ($p) => $p[0], self::ALLOWED);
    }

    /** @return list<string> placeholder keys used as {key} in $text */
    public static function extract(string $text): array
    {
        preg_match_all('/\{([^{}]*)\}/u', $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Template save-time validation.
     *
     * @param  array<int, array{name?: ?string, placeholder?: ?string}>  $parameters
     * @return list<string> Persian error messages (empty = valid)
     */
    public static function validateTemplate(string $body, array $parameters): array
    {
        $errors = [];
        foreach (self::extract($body) as $key) {
            if (! isset(self::ALLOWED[$key])) {
                $errors[] = "متغیر «{{$key}}» مجاز نیست.";
            }
        }
        $names = [];
        foreach ($parameters as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $key = (string) ($row['placeholder'] ?? '');
            if ($name === '') {
                $errors[] = 'نام پارامتر پیامک خالی است.';
            } elseif (in_array($name, $names, true)) {
                $errors[] = "پارامتر «{$name}» تکراری است.";
            }
            $names[] = $name;
            if ($key === '') {
                $errors[] = "برای پارامتر «{$name}» متغیری انتخاب نشده است.";
            } elseif (! isset(self::ALLOWED[$key])) {
                $errors[] = "متغیر «{{$key}}» مجاز نیست.";
            }
        }

        return array_values(array_unique($errors));
    }

    /** Replace {key} with values; unknown/missing slots stay visible as {key}. */
    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{([^{}]*)\}/u', fn ($m) => (string) ($values[$m[1]] ?? $m[0]), $text);
    }

    /** null = fine, otherwise the Persian refusal. Unknown codes are allowed (logged); another agent's code is not. */
    public static function checkDiscountCode(?string $code, User $agent): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return 'کد تخفیف را وارد کنید.';
        }
        if (! preg_match(self::DISCOUNT_PATTERN, $code)) {
            return 'کد تخفیف فقط شامل حروف انگلیسی، عدد، خط تیره و زیرخط (۲ تا ۳۰ نویسه) باشد.';
        }
        $rows = CrmDiscount::query()->whereRaw('lower(code) = ?', [strtolower($code)])->pluck('operatorid');
        if ($rows->isEmpty()) {
            Log::info('sms: unknown discount code typed', ['code' => $code, 'agent_id' => $agent->id]);

            return null;
        }
        if ($rows->contains(fn ($op) => $op !== null && (int) $op === $agent->id)) {
            return null;
        }

        // Other agent's code is refused; an unowned (general) code is fine.
        return $rows->contains(fn ($op) => $op !== null) ? 'این کد تخفیف متعلق به کارشناس دیگری است.' : null;
    }
}
