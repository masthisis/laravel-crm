<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Progress of the legacy copy tool (spec 05 §1 `lead_legacy_cursor`), the
 * poller (`poll:<key>`) and the one-time imports (`import:<step>`).
 *
 * @property string $adapter
 * @property int $last_origin_id
 * @property int $copied
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $last_error
 */
class LeadLegacyCursor extends Model
{
    protected $fillable = ['adapter', 'last_origin_id', 'copied', 'started_at', 'finished_at', 'last_error'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** True once the one-time import of $step has run to the end; the minute poll waits for it. */
    public static function importFinished(string $step): bool
    {
        return self::query()->where('adapter', 'import:'.$step)->whereNotNull('finished_at')->exists();
    }
}
