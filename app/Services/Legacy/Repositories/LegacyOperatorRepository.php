<?php

namespace App\Services\Legacy\Repositories;

use App\Services\Legacy\LegacyGateway;

/** CRM operators (rayan_crmoperator): names only — never username or password. */
class LegacyOperatorRepository
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /**
     * @param  list<int>  $ids
     * @return array<int, string> id => full name
     */
    public function namesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        return $this->legacy->get($this->legacy->table('rayan_crmoperator')->select(['id', 'name', 'family'])->whereIn('id', $ids))
            ->mapWithKeys(fn (object $o) => [(int) $o->id => trim($o->name.' '.$o->family)])->all();
    }
}
