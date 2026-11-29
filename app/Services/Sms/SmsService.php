<?php

namespace App\Services\Sms;

use App\Models\CrmDiscount;
use App\Models\CrmReferral;
use App\Models\CrmSmsMessage;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\Repositories\LegacyUserRepository;
use App\Support\PhoneNormalizer;
use App\Support\Roles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Template SMS for agents. The caller names a template, a lead and
 * (maybe) a typed discount code: it can never supply message text.
 */
class SmsService
{
    private SmsProvider $provider;

    public function __construct(?SmsProvider $provider = null)
    {
        $this->provider = $provider ?? new SmsIrProvider;
    }

    public function enabled(): bool
    {
        return filled(config('crm.sms.api_key')) && SmsTemplate::query()->where('is_active', true)->exists();
    }

    /** @return Collection<int, array{id: int, title: string, preview: string, needs_discount_code: bool, parts: int}> */
    public function templatesFor(User $agent): Collection
    {
        return SmsTemplate::query()->where('is_active', true)->orderBy('title')->get()->map(fn (SmsTemplate $t) => [
            'id' => $t->id,
            'title' => $t->title,
            'preview' => $t->body_preview,
            'needs_discount_code' => $t->needsDiscountCode(),
            'parts' => CrmSmsMessage::partsFor($t->body_preview),
        ]);
    }

    /** @return list<string> the agent's own codes that are valid today */
    public function discountSuggestions(User $agent): array
    {
        return CrmDiscount::query()->validToday()->where('operatorid', $agent->id)
            ->orderBy('code')->limit(50)->pluck('code')->unique()->values()->all();
    }

    /** Text as the lead will receive it. Unfilled slots stay visible as {key}. */
    public function render(SmsTemplate $template, string $leadName, User $agent, ?string $discountCode = null): string
    {
        return $template->previewWith([
            'lead_name' => $leadName,
            'agent_name' => (string) $agent->name,
            'agent_code' => (string) $agent->operatorCode(),
            'discount_code' => (string) $discountCode,
        ]);
    }

    /** @return array{ok: bool, message: string} */
    public function send(User $agent, int $templateId, string $phone, ?int $referralId, ?string $discountCode): array
    {
        if (! $this->enabled()) {
            return $this->no('ارسال پیامک فعال نیست.');
        }
        $template = SmsTemplate::query()->where('is_active', true)->find($templateId);
        if ($template === null) {
            return $this->no('این الگو فعال نیست.');
        }
        $canonical = PhoneNormalizer::canonical($phone);
        if ($canonical === null) {
            return $this->no('شماره موبایل معتبر نیست.');
        }

        // Ownership: my referral, or a customer file I may open.
        $referral = null;
        if ($referralId !== null) {
            $referral = CrmReferral::query()->find($referralId);
            if ($referral === null || PhoneNormalizer::canonical($referral->phone) !== $canonical
                || $agent->operatorCode() === null || $referral->reagent_code !== $agent->operatorCode()) {
                return $this->no('این مشتری به شما ارجاع داده نشده است.');
            }
        } elseif (! $this->mayOpenFile($agent, $canonical)) {
            return $this->no('این مشتری به شما ارجاع داده نشده است.');
        }

        if ($this->isBlocked($canonical)) {
            return $this->no('این مشتری مسدود است و پیامک دریافت نمی‌کند.');
        }

        $contact = LeadContact::query()->where('phone', $canonical)->first();
        $values = $this->resolve($template, $agent, $contact, $referral, $canonical, $discountCode);
        if (is_string($values)) {
            return $this->no($values);
        }

        return $this->dispatch($agent, $template, $canonical, $values, $referral?->id, $contact?->id, true);
    }

    /** Admin check of a template at the provider: no ownership, no duplicate guard; still logged. */
    public function sendTest(User $admin, SmsTemplate $template, string $mobile): array
    {
        $canonical = PhoneNormalizer::canonical($mobile);
        if (blank(config('crm.sms.api_key'))) {
            return $this->no('کلید سرویس پیامک تنظیم نشده است.');
        }
        if ($canonical === null) {
            return $this->no('شماره موبایل معتبر نیست.');
        }
        $sample = ['lead_name' => 'نمونه', 'agent_name' => (string) $admin->name, 'agent_code' => (string) ($admin->operatorCode() ?? '100'), 'discount_code' => 'TEST'];

        return $this->dispatch($admin, $template, $canonical, $sample, null, null, false);
    }

    /** @return array<string, string>|string values by placeholder, or a refusal message */
    private function resolve(SmsTemplate $template, User $agent, ?LeadContact $contact, ?CrmReferral $referral, string $canonical, ?string $discountCode): array|string
    {
        $used = array_unique(array_column($template->parameters ?? [], 'placeholder'));
        $values = [];
        foreach ($used as $key) {
            $value = match ($key) {
                'lead_name' => $this->leadName($contact, $referral, $canonical),
                'agent_name' => trim((string) $agent->name),
                'agent_code' => (string) $agent->operatorCode(),
                'discount_code' => trim((string) $discountCode),
                default => '',
            };
            if ($key === 'discount_code') {
                if ($error = SmsPlaceholders::checkDiscountCode($value, $agent)) {
                    return $error;
                }
            } elseif ($value === '') {
                return match ($key) {
                    'lead_name' => 'نام مشتری ثبت نشده است؛ نمی‌توان این الگو را ارسال کرد.',
                    'agent_code' => 'کد کارشناسی شما تعریف نشده است.',
                    default => 'مقدار «'.(SmsPlaceholders::labels()[$key] ?? $key).'» خالی است.',
                };
            }
            $values[$key] = $value;
        }

        return $values;
    }

    private function leadName(?LeadContact $contact, ?CrmReferral $referral, string $canonical): string
    {
        $join = fn (?string $a, ?string $b) => trim(trim((string) $a).' '.trim((string) $b));

        return $join($contact?->name, $contact?->family)
            ?: $join($referral?->name, $referral?->family)
            ?: trim((string) Customer::findByCanonicalPhone($canonical)?->name);
    }

    /** Same rule as the customer file: managers, the lead's owner, or a referral to my code. */
    private function mayOpenFile(User $agent, string $canonical): bool
    {
        if ($agent->hasAnyRole(Roles::managers())) {
            return true;
        }

        return LeadContact::query()->where('phone', $canonical)->where('owner_operator_id', $agent->id)->exists()
            || ($agent->operatorCode() !== null && CrmReferral::query()->where('phone', $canonical)->where('reagent_code', $agent->operatorCode())->exists());
    }

    private function isBlocked(string $canonical): bool
    {
        $v = PhoneNormalizer::variants($canonical);

        if (Customer::query()->where('blocked', true)
            ->where(fn ($q) => $q->whereIn('phone', $v)->orWhereIn('phone2', $v)->orWhereIn('phone3', $v))->exists()) {
            return true;
        }

        // The live account decides, like the customer file: a block set later in the platform never reaches the
        // local copy (no poll watches it). Legacy unreachable → the local copy is all there is.
        try {
            return collect(app(LegacyUserRepository::class)->findAllByPhone($canonical))->contains(fn (object $u) => (int) ($u->blocked ?? 0) === 1);
        } catch (LegacyDisabled|LegacyQueryTimeout) {
            return false;
        }
    }

    /** @param array<string, string> $values */
    private function dispatch(User $agent, SmsTemplate $template, string $canonical, array $values, ?int $referralId, ?int $contactId, bool $guarded): array
    {
        $body = SmsPlaceholders::fill($template->body_preview, $values);
        $parameters = array_map(fn (array $p) => ['name' => $p['name'], 'value' => (string) ($values[$p['placeholder']] ?? '')], $template->parameters ?? []);

        // The agent's row is the lock: duplicate and daily-cap checks cannot race for the same agent.
        $message = DB::transaction(function () use ($agent, $template, $canonical, $guarded, $referralId, $contactId, $body, $parameters) {
            DB::table('users')->where('id', $agent->id)->lockForUpdate()->first();

            if ($guarded) {
                $recent = CrmSmsMessage::query()->where('phone', $canonical)->where('sms_template_id', $template->id)
                    ->where('status', '!=', 'failed')->where('created_at', '>=', now()->subDay())->exists();
                if ($recent) {
                    return 'همین پیامک در ۲۴ ساعت گذشته برای این مشتری ارسال شده است.';
                }
                $today = CrmSmsMessage::query()->where('operator_id', $agent->id)->where('status', '!=', 'failed')
                    ->where('created_at', '>=', now()->startOfDay())->count();
                if ($today >= (int) config('crm.sms.daily_limit', 200)) {
                    return 'سقف ارسال پیامک امروز شما پر شده است.';
                }
            }

            return CrmSmsMessage::create([
                'phone' => $canonical,
                'operator_id' => $agent->id,
                'referral_id' => $referralId,
                'lead_contact_id' => $contactId,
                'sms_template_id' => $template->id,
                'provider_template_id' => $template->provider_template_id,
                'body' => $body,
                'parts' => CrmSmsMessage::partsFor($body),
                'variables' => array_column($parameters, 'value', 'name'),
                'status' => 'pending',
            ]);
        });

        if (is_string($message)) {
            return $this->no($message);
        }

        $result = $this->provider->send('0'.$canonical, $template->provider_template_id, $parameters);
        $message->update([
            'status' => $result->status,
            'provider_status' => $result->providerStatus,
            'provider_reference' => $result->messageId,
            'error' => $result->error,
            'sent_at' => $result->status === 'sent' ? now() : null,
        ]);

        return match ($result->status) {
            'sent' => ['ok' => true, 'message' => 'پیامک ارسال شد.'],
            default => $this->no($result->error ?? 'ارسال پیامک ناموفق بود.'),
        };
    }

    /** @return array{ok: bool, message: string} */
    private function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
