<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/** A CRM lead type (the type a referral carries): its name on badges and its fallback commission rate. */
class CrmLeadType extends Model
{
    protected $fillable = ['slug', 'name', 'commission_percent', 'sort'];

    protected function casts(): array
    {
        return ['commission_percent' => 'float'];
    }

    protected static function booted(): void
    {
        $flush = fn () => Cache::forget('crm-lead-types');
        static::saved($flush);
        static::deleted($flush);
    }

    /** @return array<string, array{name: string, percent: ?float}> */
    private static function cached(): array
    {
        return Cache::rememberForever('crm-lead-types', fn () => self::query()->get()
            ->mapWithKeys(fn (self $t) => [$t->slug => ['name' => $t->name, 'percent' => $t->commission_percent]])->all());
    }

    /** The badge name; an unknown type shows its slug. */
    public static function nameOf(string $slug): string
    {
        return self::cached()[$slug]['name'] ?? $slug;
    }

    public static function percentOf(?string $slug): ?float
    {
        return $slug === null ? null : (self::cached()[$slug]['percent'] ?? null);
    }
}
