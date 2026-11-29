<?php

namespace App\Services\Legacy;

use App\Models\CrmDiscount;
use App\Models\CrmOncall;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Collection;

/**
 * Copies the legacy call queue (rayan_oncalls) and agent discount codes
 * (rayan_discount) into crm_oncalls / crm_discounts. A legacy operator
 * (rayan_crmoperator.id) is the local user with the same extension.
 */
class LegacyReferenceSync
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** legacy operator id => local user id (operators without a user are absent). @return array<int, int> */
    public function operatorMap(): array
    {
        $users = User::query()->whereNotNull('exten')->pluck('id', 'exten');
        $map = [];
        foreach ($this->legacy->get($this->legacy->table('rayan_crmoperator')->select(['id', 'exten'])) as $op) {
            $exten = trim((string) $op->exten);
            if ($exten !== '' && $exten !== '0' && isset($users[$exten])) {
                $map[(int) $op->id] = (int) $users[$exten];
            }
        }

        return $map;
    }

    /**
     * Insert-only: a row's outcome is set locally afterwards, so a copied
     * row is never rewritten. Unmapped operators keep operator_id 0 until relinkOncalls().
     *
     * @param  Collection<int, object>  $rows
     */
    public function copyOncalls(Collection $rows): void
    {
        $map = $this->operatorMap();
        $now = now();
        $payload = $rows->map(fn (object $r) => [
            'legacy_id' => (int) $r->id,
            'phone' => PhoneNormalizer::canonical(is_string($r->phone) ? $r->phone : null) ?? mb_substr((string) $r->phone, 0, 20),
            'operator_id' => $map[(int) $r->operator_id] ?? 0,
            'legacy_operator_id' => $r->operator_id !== null ? (int) $r->operator_id : null,
            'category' => $r->category !== null ? mb_substr((string) $r->category, 0, 100) : null,
            'status' => is_numeric($r->status) ? (int) $r->status : null,
            'queued_at' => $r->date,
            'created_at' => $r->date ?? $now,
            'updated_at' => $r->date_update ?? $now,
        ])->all();

        CrmOncall::query()->insertOrIgnore($payload); // idempotent on legacy_id
    }

    /** Link rows copied before their operator had a user. */
    public function relinkOncalls(): void
    {
        foreach ($this->operatorMap() as $legacyId => $userId) {
            CrmOncall::query()->where('operator_id', 0)->where('legacy_operator_id', $legacyId)->update(['operator_id' => $userId]);
        }
    }

    /**
     * Upsert (codes are edited in legacy). operatorid is the local user, null when unmapped;
     * an owner chosen in the CRM (owner_set_locally) is never overwritten.
     *
     * @param  Collection<int, object>  $rows
     */
    public function upsertDiscounts(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $map = $this->operatorMap();
        $now = now();
        $payload = $rows->map(fn (object $r) => [
            'legacy_id' => (int) $r->id,
            'code' => mb_substr(trim((string) $r->code), 0, 100),
            'operatorid' => $map[(int) $r->operatorid] ?? null,
            'is_active' => (bool) ($r->is_active ?? true),
            'starts_at' => $this->legacyDate($r->startdate ?? null),
            'ends_at' => $this->legacyDate($r->enddate ?? null),
            'created_at' => $r->date ?? $now,
            'updated_at' => $now,
        ])->all();

        $local = CrmDiscount::query()->where('owner_set_locally', true)->whereIn('legacy_id', array_column($payload, 'legacy_id'))
            ->pluck('legacy_id')->flip();
        [$kept, $synced] = collect($payload)->partition(fn (array $row) => $local->has($row['legacy_id']));

        if ($synced->isNotEmpty()) {
            CrmDiscount::query()->upsert($synced->values()->all(), ['legacy_id'], ['code', 'operatorid', 'is_active', 'starts_at', 'ends_at', 'updated_at']);
        }
        if ($kept->isNotEmpty()) {
            CrmDiscount::query()->upsert($kept->values()->all(), ['legacy_id'], ['code', 'is_active', 'starts_at', 'ends_at', 'updated_at']);
        }
    }

    /** Legacy zero/empty dates (0000-00-00) mean "no limit". */
    private function legacyDate(mixed $value): ?string
    {
        $v = trim((string) $value);

        return $v === '' || str_starts_with($v, '0000') ? null : $v;
    }
}
