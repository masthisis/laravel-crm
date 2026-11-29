<?php

namespace App\Services\Intake;

use App\Models\LeadLegacyCursor;
use App\Models\UtmLink;
use App\Services\Leads\LeadCaptureService;
use App\Services\Legacy\LegacyUtmReader;
use App\Services\Legacy\Repositories\LegacyUserRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * UTM dashboard links and their leads. Links are mirrored by id cursor
 * (they never change). A visit becomes a `utm_link` lead once it is
 * identified (phone form, sign-up, login or order). Identification is an
 * UPDATE with no auto-updated column, so new identifications are found
 * by an identified_at window over visits of the last N days.
 */
class UtmLinkSync
{
    public const SOURCE = 'utm_link';

    public function __construct(
        private readonly LegacyUtmReader $reader,
        private readonly LeadCaptureService $capture,
        private readonly LegacyUserRepository $users,
        private readonly int $overlapMinutes = 5,
        // shortcut: only visits created in the last N days are watched for a late identification (the utm_visitor cookie lives 30 days); raise it if the cookie life grows.
        private readonly int $visitWindowDays = 30,
    ) {}

    /** Copy new dashboard links; returns how many were copied. */
    public function syncLinks(int $chunk = 1000): int
    {
        if (! $this->reader->available()) {
            return 0;
        }

        $cursor = LeadLegacyCursor::query()->firstOrCreate(['adapter' => 'poll:utm_links'], ['last_origin_id' => 0]);
        $rows = $this->reader->dashboardLinksAfter((int) $cursor->last_origin_id, $chunk);

        foreach ($rows as $row) {
            UtmLink::query()->updateOrCreate(['legacy_id' => (int) $row->id], [
                'display_name' => $row->display_name,
                'destination_url' => $row->destination_url,
                'generated_url' => $row->generated_url,
                'utm_source' => $row->utm_source,
                'utm_medium' => $row->utm_medium,
                'utm_campaign' => $row->utm_campaign,
                'utm_term' => $row->utm_term,
                'utm_content' => $row->utm_content,
                'utm_id' => $row->utm_id,
                'legacy_created_at' => self::tehran($row->created_at),
            ]);
        }

        if ($rows->isNotEmpty()) {
            $cursor->fill(['last_origin_id' => (int) $rows->last()->id, 'copied' => $cursor->copied + $rows->count()])->save();
        }

        return $rows->count();
    }

    /**
     * Backfill: identified visits with id > $afterId.
     *
     * @return array{processed: int, last_id: int, done: bool}
     */
    public function importVisitsChunk(int $afterId, int $chunk = 500): array
    {
        if (! $this->reader->available()) {
            return ['processed' => 0, 'last_id' => $afterId, 'done' => true];
        }

        $rows = $this->reader->identifiedVisitsAfter($afterId, $chunk);
        $this->captureVisits($rows);

        return ['processed' => $rows->count(), 'last_id' => $rows->isEmpty() ? $afterId : (int) $rows->last()->id, 'done' => $rows->count() < $chunk];
    }

    /** One window pass: visits identified since the last mark (minus overlap). */
    public function pollIdentified(int $pageSize = 500): int
    {
        if (! $this->reader->available()) {
            return 0;
        }

        $cursor = LeadLegacyCursor::query()->firstOrCreate(['adapter' => 'poll:utm_visits'], ['last_origin_id' => 0]);
        // utm_record times are UTC.
        $until = now('UTC');
        $createdSince = $until->copy()->subDays($this->visitWindowDays);
        $from = Carbon::createFromTimestamp(max((int) $cursor->last_origin_id, $createdSince->timestamp), 'UTC')->subMinutes($this->overlapMinutes);

        $page = [];
        $seen = $this->reader->eachIdentifiedSince($createdSince, $from, $pageSize, function (object $row) use (&$page, $pageSize) {
            $page[] = $row;
            if (count($page) === $pageSize) {
                $this->captureVisits(collect($page));
                $page = [];
            }
        });
        $this->captureVisits(collect($page));

        $cursor->fill(['last_origin_id' => $until->timestamp])->save();

        return $seen;
    }

    /** @param  Collection<int, object>  $rows */
    private function captureVisits(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        // A visit identified by account has no phone of its own: one batched user lookup per page.
        $userIds = $rows->filter(fn (object $r) => blank($r->phone) && (int) $r->user_id > 0)->map(fn (object $r) => (int) $r->user_id)->values()->all();
        $users = $this->users->findByIds($userIds);

        foreach ($rows as $row) {
            $user = $users[(int) $row->user_id] ?? null;
            $payload = [
                'link_id' => (int) $row->link_id,
                'identification_type' => $row->identification_type,
                'utm_source' => $row->utm_source,
                'utm_medium' => $row->utm_medium,
                'utm_campaign' => $row->utm_campaign,
                'utm_term' => $row->utm_term,
                'utm_content' => $row->utm_content,
                'utm_id' => $row->utm_id,
                'landing_path' => $row->landing_path,
                'referrer' => $row->referrer,
                'visited_at' => self::tehran($row->created_at)?->toDateTimeString(),
                'identified_at' => self::tehran($row->identified_at)?->toDateTimeString(),
            ];

            $this->capture->capture(self::SOURCE, [
                'phone' => filled($row->phone) ? $row->phone : ($user->phone ?? null),
                'name' => $user !== null ? (trim(($user->name ?? '').' '.($user->family ?? '')) ?: null) : null,
                'customer_id' => (int) $row->user_id > 0 ? (int) $row->user_id : null,
                'captured_at' => self::tehran($row->identified_at),
                'origin_ref' => (string) $row->id,
                'payload' => $payload,
            ]);
        }
    }

    /** A UTC legacy time as an app-timezone (Tehran) time. */
    private static function tehran(mixed $utc): ?Carbon
    {
        return blank($utc) ? null : Carbon::parse((string) $utc, 'UTC')->setTimezone(config('app.timezone'));
    }
}
