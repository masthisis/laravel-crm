<?php

namespace App\Services\Leads;

use App\Models\LeadLegacyCursor;
use App\Models\LeadSource;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyLeadReader;
use App\Services\Legacy\LegacyLeadRegistry;
use RuntimeException;

/**
 * Legacy copy tool (spec 05 §7): copies one legacy lead table in chunks
 * by id cursor. Resumable and idempotent — entries are keyed by
 * (source, origin_ref). Reading goes through the legacy data service.
 */
class LegacyCopyService
{
    public function __construct(
        private readonly LegacyGateway $legacy,
        private readonly LegacyLeadRegistry $registry,
        private readonly LegacyLeadReader $reader,
        private readonly LeadCaptureService $capture,
        private readonly CustomerIdentityResolver $identity,
    ) {}

    /** @return list<string> copyable adapter keys */
    public function adapters(): array
    {
        return array_keys($this->registry->all());
    }

    /**
     * Copy up to $chunk rows of one adapter.
     *
     * @return array{copied: int, done: bool, last_id: int}
     */
    public function step(string $adapter, int $chunk = 1000): array
    {
        $this->legacy->ensureEnabled();
        $table = $this->registry->get($adapter);

        $source = LeadSource::query()->where('slug', $table->source)->first()
            ?? throw new RuntimeException("منبع «{$table->source}» وجود ندارد — ابتدا منابع سیستمی را بارگذاری کنید");

        $cursor = LeadLegacyCursor::query()->firstOrCreate(['adapter' => $adapter], ['last_origin_id' => 0]);
        $records = $this->reader->after($table, (int) $cursor->last_origin_id, $chunk);

        $captured = 0;
        $lastId = (int) $cursor->last_origin_id;

        foreach ($records as $record) {
            $lastId = $record['id'];

            $result = $this->capture->capture($source, [
                'phone' => $record['phone_raw'],
                'name' => $record['name'],
                'family' => $record['family'],
                'captured_at' => $record['captured_at'],
                // A phone taken from the user: link that account.
                'customer_id' => $record['from_user'] ? $this->identity->idForPhone($record['phone_raw']) : null,
                'payload' => $record['payload'],
                'origin_ref' => (string) $record['id'],
            ]);

            if ($result->isCaptured()) {
                $captured++;
            }
        }

        $done = count($records) < $chunk;

        $cursor->fill([
            'last_origin_id' => $lastId,
            'copied' => $cursor->copied + $captured,
            'finished_at' => $done ? now() : null,
        ])->save();

        return ['copied' => $captured, 'done' => $done, 'last_id' => $lastId];
    }
}
