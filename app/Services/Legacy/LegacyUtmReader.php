<?php

namespace App\Services\Legacy;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Reads the UtmService tables (utm_link, utm_record, source_attribution).
 * Only dashboard links count: links created automatically from traffic
 * (origin 'automatic') are left out. Times in these tables are UTC.
 */
class LegacyUtmReader
{
    public const VISIT_COLUMNS = ['r.id', 'r.link_id', 'r.user_id', 'r.phone', 'r.utm_source', 'r.utm_medium', 'r.utm_campaign', 'r.utm_term',
        'r.utm_content', 'r.utm_id', 'r.landing_path', 'r.referrer', 'r.identification_type', 'r.created_at', 'r.identified_at'];

    public function __construct(private readonly LegacyGateway $legacy) {}

    public function available(): bool
    {
        return $this->legacy->hasTable('utm_link') && $this->legacy->hasTable('utm_record');
    }

    /** @return Collection<int, object> dashboard links with id > $lastId, oldest first */
    public function dashboardLinksAfter(int $lastId, int $limit): Collection
    {
        return $this->legacy->get($this->legacy->table('utm_link')
            ->select(['id', 'display_name', 'destination_url', 'generated_url', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'created_at'])
            ->where('origin', 'dashboard')->where('id', '>', $lastId)->orderBy('id')->limit($limit));
    }

    /** @return Collection<int, object> identified visits of dashboard links with id > $lastId (backfill) */
    public function identifiedVisitsAfter(int $lastId, int $limit): Collection
    {
        return $this->legacy->get($this->visits()->where('r.id', '>', $lastId)->orderBy('r.id')->limit($limit));
    }

    /**
     * Visits identified in [$from, now], paged by id. Bounded by the indexed
     * created_at: a visit is identified within the visitor cookie's life.
     *
     * @param  callable(object): void  $each
     */
    public function eachIdentifiedSince(CarbonInterface $createdSince, CarbonInterface $from, int $pageSize, callable $each): int
    {
        $seen = 0;
        $afterId = 0;
        do {
            $rows = $this->legacy->get($this->visits()
                ->where('r.created_at', '>=', $createdSince->format('Y-m-d H:i:s'))
                ->where('r.identified_at', '>=', $from->format('Y-m-d H:i:s'))
                ->where('r.id', '>', $afterId)->orderBy('r.id')->limit($pageSize));
            foreach ($rows as $row) {
                $each($row);
                $seen++;
                $afterId = (int) $row->id;
            }
        } while ($rows->count() === $pageSize);

        return $seen;
    }

    /**
     * Visits per link (identified or not), for one page of links.
     *
     * @param  list<int>  $linkIds
     * @return array<int, int>
     */
    public function visitCounts(array $linkIds): array
    {
        if ($linkIds === [] || ! $this->available()) {
            return [];
        }

        return $this->legacy->get($this->legacy->table('utm_record')->selectRaw('link_id, COUNT(*) AS visits')
            ->whereIn('link_id', $linkIds)->groupBy('link_id'))
            ->mapWithKeys(fn (object $row) => [(int) $row->link_id => (int) $row->visits])->all();
    }

    /** The organic first / last touch written for a lead row (UtmService::attributeLead), if any. */
    public function attributionFor(string $originTable, int $originId): ?object
    {
        if (! $this->legacy->hasTable('source_attribution')) {
            return null;
        }

        return $this->legacy->first($this->legacy->table('source_attribution')
            ->where('origin_table', $originTable)->where('origin_id', $originId)->orderByDesc('id'));
    }

    private function visits(): Builder
    {
        return $this->legacy->table('utm_record as r')
            ->join('utm_link as l', 'l.id', '=', 'r.link_id')
            ->where('l.origin', 'dashboard')
            ->whereNotNull('r.identified_at')
            ->select(self::VISIT_COLUMNS);
    }
}
