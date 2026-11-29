<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Commission rate by source combination (null source = any). */
class CommissionRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['rate' => 'decimal:2', 'priority' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<LeadSource, $this> */
    public function originalSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'original_source_id');
    }

    /** @return BelongsTo<LeadSource, $this> */
    public function reengagedSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'reengaged_source_id');
    }

    /** @return BelongsTo<LeadSource, $this> */
    public function soldSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'sold_source_id');
    }
}
