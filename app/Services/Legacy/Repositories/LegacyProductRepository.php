<?php

namespace App\Services\Legacy\Repositories;

use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyQueryTimeout;
use Illuminate\Support\Facades\Cache;

/**
 * Products (rayan_product_child), read-only and cached: they change
 * rarely, and the CRM never edits them. rayan_product_child has no
 * usable price column (pass_price is shipping), so a product's price is
 * what the last paid invoice line charged for it.
 */
class LegacyProductRepository
{
    private const CACHE_KEY = 'crm:legacy:products';

    private const CACHE_SECONDS = 6 * 3600;

    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return array<int, array{id: int, name: string, active: bool, price: int|null}> keyed by id */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function () {
            $prices = $this->lastPaidPrices();

            return $this->legacy->get($this->legacy->table('rayan_product_child')->select(['id', 'name', 'status'])->orderBy('id'))
                ->mapWithKeys(fn (object $p) => [(int) $p->id => [
                    'id' => (int) $p->id,
                    'name' => trim((string) $p->name),
                    'active' => $p->status === 'true',
                    'price' => $prices[(int) $p->id] ?? null,
                ]])->all();
        });
    }

    public function name(int $id): ?string
    {
        return $this->all()[$id]['name'] ?? null;
    }

    /** @return array<int, string> id => name, for pickers */
    public function options(): array
    {
        return array_map(fn (array $p) => $p['name'], $this->all());
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<int, int> product id => one_price of its newest line on a paid invoice */
    private function lastPaidPrices(): array
    {
        $latest = $this->legacy->table('rayan_prefactor_sub as s')
            ->join('rayan_prefactor_group as g', 'g.id', '=', 's.prefactor_group')
            ->where('g.status', 2)
            ->groupBy('s.prodcut_id')
            ->selectRaw('MAX(s.id) as id');

        try {
            return $this->legacy->get($this->legacy->table('rayan_prefactor_sub')->select(['prodcut_id', 'one_price', 'price'])->whereIn('id', $latest))
                ->mapWithKeys(fn (object $l) => [(int) $l->prodcut_id => (int) preg_replace('/\D/', '', (string) ($l->one_price ?: $l->price))])
                ->all();
        } catch (LegacyQueryTimeout) {
            return []; // the catalog still loads; prices show as unknown until the next refresh
        }
    }
}
