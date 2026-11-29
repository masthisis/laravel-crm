<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One bulk ارجاع run (see ReferralService::assignMany). */
class ReferralBatch extends Model
{
    public const STRATEGY_SINGLE = 'single';

    public const STRATEGY_DISTRIBUTE = 'distribute';

    protected $fillable = ['user_id', 'strategy', 'total', 'per_agent', 'source_note'];

    protected function casts(): array
    {
        return ['per_agent' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
