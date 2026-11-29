<?php

namespace App\Services\Leads;

use App\Models\LeadContact;
use App\Services\Legacy\Repositories\LegacyCommerceRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Copies what each lead bought (paid legacy orders) onto lead_contacts:
 * count, first/last purchase, what the last one was, and the first
 * purchase on or after the current owner's assignment (the conversion).
 * Runs for the contacts an invoice event touches and nightly for all
 * linked contacts; lead lists then read local columns only.
 */
class LegacyLeadPurchaseSync
{
    private const BATCH = 500;

    public function __construct(private readonly LegacyCommerceRepository $commerce) {}

    /** Sync every contact linked to an account. @return int contacts updated */
    public function syncAll(): int
    {
        $updated = 0;
        LeadContact::query()->whereNotNull('customer_id')->orderBy('id')
            ->chunkById(self::BATCH, function (Collection $contacts) use (&$updated) {
                $updated += $this->sync($contacts);
            });

        return $updated;
    }

    /**
     * One resumable batch of the full sync (the «خریدهای لیدها» import step).
     *
     * @return array{processed: int, last_id: int, done: bool}
     */
    public function syncAfter(int $afterId, int $limit = self::BATCH): array
    {
        $contacts = LeadContact::query()->whereNotNull('customer_id')->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get();
        $this->sync($contacts);

        return ['processed' => $contacts->count(), 'last_id' => (int) ($contacts->last()?->id ?? $afterId), 'done' => $contacts->count() < $limit];
    }

    /** Sync the contacts of one legacy account (after its invoice changed). */
    public function syncCustomer(int $customerId): int
    {
        return $this->sync(LeadContact::query()->where('customer_id', $customerId)->get());
    }

    /** @param  Collection<int, LeadContact>  $contacts */
    public function sync(Collection $contacts): int
    {
        $contacts = $contacts->filter(fn (LeadContact $c) => $c->customer_id !== null);
        if ($contacts->isEmpty()) {
            return 0;
        }

        $summaries = $this->commerce->purchaseSummaryForUsers($contacts->pluck('customer_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        foreach ($contacts as $contact) {
            $s = $summaries[(int) $contact->customer_id] ?? null;
            $afterAssignment = $s === null || $contact->owner_assigned_at === null ? null
                : collect($s['paid_dates'])->map(fn ($d) => Carbon::parse($d))->filter(fn (Carbon $d) => $d->gte($contact->owner_assigned_at))->min();

            $contact->forceFill([
                'paid_orders_count' => $s['paid_orders'] ?? 0,
                'first_purchase_at' => $s['first_paid_at'] ?? null,
                'last_purchase_at' => $s['last_paid_at'] ?? null,
                'last_purchase_items' => $s['last_items'] ?? null,
                'purchased_after_assignment_at' => $afterAssignment,
                'purchases_synced_at' => now(),
            ])->save();
        }

        return $contacts->count();
    }
}
