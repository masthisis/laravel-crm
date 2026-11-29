<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * One entry of a reference list (see the crm_code_lists migration), e.g.
 * list "order_status", code "2", label «پرداخت شده». Lists are read through
 * a cache that any edit clears.
 */
class CrmCodeList extends Model
{
    protected $fillable = ['list', 'code', 'label', 'alias', 'sort'];

    protected static function booted(): void
    {
        $flush = fn (CrmCodeList $row) => Cache::forget('crm-code-list:'.$row->list);
        static::saved($flush);
        static::deleted($flush);
    }

    /** @return array<int|string, array{label: ?string, alias: ?string}> code => entry, in list order (numeric codes are int keys) */
    public static function entries(string $list): array
    {
        return Cache::rememberForever('crm-code-list:'.$list, fn () => self::query()->where('list', $list)->orderBy('sort')->orderBy('id')
            ->get(['code', 'label', 'alias'])->mapWithKeys(fn (self $r) => [$r->code => ['label' => $r->label, 'alias' => $r->alias]])->all());
    }

    /** @return array<int|string, string> code => label */
    public static function labels(string $list): array
    {
        return array_map(fn (array $e) => (string) $e['label'], self::entries($list));
    }

    public static function label(string $list, int|string|null $code, ?string $fallback = null): ?string
    {
        return self::entries($list)[(string) $code]['label'] ?? $fallback;
    }

    /** @return list<int> the codes of a rule list (e.g. statuses that count as a purchase) */
    public static function codes(string $list): array
    {
        return array_map('intval', array_keys(self::entries($list)));
    }
}
