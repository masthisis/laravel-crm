<?php

namespace App\Services\Legacy;

/**
 * One legacy lead table and how its columns map to a lead entry
 * (spec 05 §7). Columns not named here are not read into the CRM.
 */
final class LegacyLeadTable
{
    /**
     * @param  array<string, string>  $payload  entry payload field => legacy column
     */
    public function __construct(
        public readonly string $key,
        public readonly string $table,
        public readonly string $source,
        public readonly array $payload,
        public readonly ?string $phone = 'phone',
        public readonly ?string $name = 'name',
        public readonly ?string $family = null,
        public readonly ?string $user = 'user_id',
        public readonly ?string $capturedAt = 'date',
        public readonly ?string $subSource = null,
    ) {}

    /** Rows without a phone but with a user id take phone and name from rayan_users. */
    public function needsUser(object $row): bool
    {
        return $this->user !== null
            && blank($this->phone !== null ? ($row->{$this->phone} ?? null) : null)
            && ! blank($row->{$this->user} ?? null);
    }
}
