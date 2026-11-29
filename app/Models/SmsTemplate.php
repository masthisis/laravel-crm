<?php

namespace App\Models;

use App\Services\Sms\SmsPlaceholders;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An admin-approved SMS: the provider owns the real text, `body_preview`
 * only mirrors it for preview/part count. Agents never supply text.
 *
 * @property int $provider_template_id
 * @property string $body_preview
 * @property array<int, array{name: string, placeholder: string}> $parameters
 */
class SmsTemplate extends Model
{
    protected $fillable = ['title', 'provider_template_id', 'body_preview', 'parameters', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['parameters' => 'array', 'is_active' => 'boolean', 'provider_template_id' => 'integer'];
    }

    /** @return HasMany<CrmSmsMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(CrmSmsMessage::class, 'sms_template_id');
    }

    public function needsDiscountCode(): bool
    {
        return in_array('discount_code', array_column($this->parameters ?? [], 'placeholder'), true);
    }

    public function isUsed(): bool
    {
        return $this->messages()->exists();
    }

    /** Preview text with unresolved slots shown as {name}. */
    public function previewWith(array $values = []): string
    {
        return SmsPlaceholders::fill($this->body_preview, $values);
    }
}
