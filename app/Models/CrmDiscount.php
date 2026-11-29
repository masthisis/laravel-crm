<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** CrmDiscount (spec crm_discounts). */
class CrmDiscount extends Model
{
    protected $table = 'crm_discounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'owner_set_locally' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> the agent who earns the commission of this code */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operatorid');
    }

    /** Active and inside its start/end window today (an empty bound means open). */
    public function scopeValidToday(Builder $query): void
    {
        $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()->endOfDay()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->startOfDay()));
    }
}
