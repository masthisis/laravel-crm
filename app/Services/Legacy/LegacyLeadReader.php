<?php

namespace App\Services\Legacy;

use App\Services\Legacy\Repositories\LegacyUserRepository;

/**
 * Reads new rows of one legacy lead table as normalized lead records,
 * shared by the copy tool and the poller.
 *
 * A record: id, phone_raw, name, family, user_id, captured_at,
 * sub_source, payload (the table's mapped columns + sub_source) and
 * from_user (true when phone and name came from rayan_users).
 */
class LegacyLeadReader
{
    public function __construct(
        private readonly LegacyCursorReader $cursor,
        private readonly LegacyUserRepository $users,
    ) {}

    /** @return list<array<string, mixed>> */
    public function after(LegacyLeadTable $table, int $lastId, int $limit): array
    {
        $rows = $this->cursor->afterId($table->table, $lastId, $limit);

        // Rows without a phone (all of rayan_webinar_users) take it from the user: one batched lookup per page.
        $needy = $rows->filter(fn (object $row) => $table->needsUser($row));
        $users = $needy->isEmpty() ? [] : $this->users->findByIds($needy->map(fn ($row) => (int) $row->{$table->user})->values()->all());

        return $rows->map(fn (object $row) => self::map(
            $table,
            $row,
            $table->needsUser($row) ? ($users[(int) $row->{$table->user}] ?? null) : null,
        ))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function map(LegacyLeadTable $table, object $row, ?object $user = null): array
    {
        $column = fn (?string $name) => $name !== null && isset($row->{$name}) ? $row->{$name} : null;

        $payload = [];
        foreach ($table->payload as $field => $legacyColumn) {
            $payload[$field] = $column($legacyColumn);
        }

        $record = [
            'id' => (int) $row->id,
            'phone_raw' => $column($table->phone),
            'name' => $column($table->name),
            'family' => $column($table->family),
            'user_id' => $column($table->user) !== null ? (int) $column($table->user) : null,
            'captured_at' => $column($table->capturedAt),
            'sub_source' => $column($table->subSource),
            'payload' => $payload,
            'from_user' => false,
        ];

        // Copy and poll store the same payload: the sub-source rides in it under a known key.
        if (is_string($record['sub_source']) && $record['sub_source'] !== '') {
            $record['payload']['sub_source'] = $record['sub_source'];
        }

        if ($user !== null && blank($record['phone_raw'])) {
            $record['phone_raw'] = $user->phone ?? null;
            $record['name'] = trim(($user->name ?? '').' '.($user->family ?? '')) ?: $record['name'];
            $record['from_user'] = true;
        }

        return $record;
    }
}
