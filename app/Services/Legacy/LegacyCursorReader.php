<?php

namespace App\Services\Legacy;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Bounded, stateless paging over legacy tables. Callers own their
 * cursors and save them only after the rows are processed; a timeout
 * throws, so a cursor can never move past rows that were not read.
 */
class LegacyCursorReader
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return Collection<int, object> rows with id > $lastId, oldest first */
    public function afterId(string $table, int $lastId, int $limit): Collection
    {
        return $this->legacy->get(
            $this->legacy->table($table)->where('id', '>', $lastId)->orderBy('id')->limit($limit),
        );
    }

    /**
     * Every row whose $column = $value and whose $updateColumn falls in
     * [$from, $until], paged by (update time, id) so a busy window is
     * read to the end instead of being cut at one page. $createdSince
     * bounds the scan by the indexed creation `date` (the update columns
     * have no index on the big legacy tables).
     *
     * @param  callable(object): void  $each
     */
    public function eachChangedWithin(string $table, string $column, mixed $value, string $updateColumn, CarbonInterface $from, CarbonInterface $until, int $pageSize, callable $each, ?CarbonInterface $createdSince = null): int
    {
        $seen = 0;
        $afterUpdate = null;
        $afterId = 0;

        do {
            $query = $this->legacy->table($table)
                ->where($column, $value)
                ->where($updateColumn, '>=', $from->format('Y-m-d H:i:s'))
                ->where($updateColumn, '<=', $until->format('Y-m-d H:i:s'))
                ->when($createdSince !== null, fn ($q) => $q->where('date', '>=', $createdSince->format('Y-m-d H:i:s')))
                ->orderBy($updateColumn)->orderBy('id')
                ->limit($pageSize);

            if ($afterUpdate !== null) {
                $query->where(fn ($q) => $q->where($updateColumn, '>', $afterUpdate)
                    ->orWhere(fn ($q) => $q->where($updateColumn, $afterUpdate)->where('id', '>', $afterId)));
            }

            $rows = $this->legacy->get($query);
            foreach ($rows as $row) {
                $each($row);
                $seen++;
                $afterUpdate = $row->{$updateColumn};
                $afterId = (int) $row->id;
            }
        } while ($rows->count() === $pageSize);

        return $seen;
    }
}
