<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One person keyed by canonical phone (spec 05 §1 `lead_contact`).
 * The owner columns mirror the latest assignment.
 *
 * @property string $phone
 * @property int|null $customer_id
 * @property Carbon|null $customer_checked_at
 * @property string|null $name
 * @property string|null $family
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property int|null $owner_operator_id
 * @property string|null $owner_code
 * @property Carbon|null $owner_assigned_at
 */
class LeadContact extends Model
{
    protected $fillable = [
        'phone',
        'customer_id',
        'customer_checked_at',
        'name',
        'family',
        'first_seen_at',
        'last_seen_at',
        'owner_operator_id',
        'owner_code',
        'owner_assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'customer_checked_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'owner_assigned_at' => 'datetime',
            'first_purchase_at' => 'datetime',
            'last_purchase_at' => 'datetime',
            'last_purchase_items' => 'array',
            'purchased_after_assignment_at' => 'datetime',
            'purchases_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function ownerOperator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_operator_id');
    }

    /** @return HasMany<CrmNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CrmNote::class);
    }

    /**
     * The lead of a customer's phones (or of the customer row itself). Several contacts: the latest owner
     * assignment first, never-assigned last, then the oldest contact.
     */
    public static function forPhones(array $phones, ?int $customerId = null): ?self
    {
        $phones = array_values(array_filter($phones));
        if ($phones === [] && $customerId === null) {
            return null;
        }

        return static::query()
            ->where(fn ($q) => $q->when($phones !== [], fn ($w) => $w->whereIn('phone', $phones))
                ->when($customerId !== null, fn ($w) => $w->orWhere('customer_id', $customerId)))
            ->orderByRaw('owner_assigned_at is null')->orderByDesc('owner_assigned_at')->orderBy('id')
            ->first();
    }

    /** @return HasMany<LeadEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LeadEntry::class, 'contact_id');
    }

    /** @return HasMany<LeadContactSource, $this> */
    public function contactSources(): HasMany
    {
        return $this->hasMany(LeadContactSource::class, 'contact_id');
    }
}
