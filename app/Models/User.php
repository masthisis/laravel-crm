<?php

namespace App\Models;

use App\Jobs\LinkAgentHistory;
use App\Support\Roles;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $agent_leads_count
 * @property int $won_leads_count
 * @property float|null $commissions_earned
 * @property string|null $exten
 * @property bool $may_receive_referrals
 * @property bool $is_commission_manager
 */
class User extends Authenticatable implements FilamentUser, MustVerifyEmailContract
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'is_active',
        'exten',
        'legacy_operator_id',
        'may_receive_referrals',
        'is_commission_manager',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** An extension given after the history import links that agent's old referrals, codes and call queue. */
    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if (filled($user->exten) && ($user->wasRecentlyCreated || $user->wasChanged('exten'))) {
                LinkAgentHistory::dispatch(trim((string) $user->exten));
            }
            // Deactivated by any path (table action, edit form): the call-app tokens stop working with the panel login.
            if ($user->wasChanged('is_active') && ! $user->is_active) {
                $user->tokens()->delete();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'may_receive_referrals' => 'boolean',
            'is_commission_manager' => 'boolean',
        ];
    }

    /**
     * Panel access is driven by roles:
     * admin panel -> the two managers and the developer, agent panel -> the two agent roles.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        $roleAllowed = match ($panel->getId()) {
            'admin' => $this->hasAnyRole([...Roles::managers(), Roles::DEVELOPER]),
            'agent' => $this->hasAnyRole(Roles::agents()),
            default => false,
        };

        // is_active defaults to true in the database; in-memory models
        // created without the flag (factories, User::create) carry null,
        // which counts as active — only an explicit false blocks access.
        return $roleAllowed && $this->is_active !== false;
    }

    /**
     * Active sales agents, alphabetical — the single source of truth
     * for every agent select (assignment, import, reassignment).
     *
     * @param  Builder<User>  $query
     */
    public function scopeActiveAgents(Builder $query): Builder
    {
        return $query->role(Roles::agents())->where('is_active', true)->orderBy('name');
    }

    /**
     * Eligible referral operators (spec 05 §5 step 1): enabled, may
     * receive referrals and has a PBX extension. The trimmed exten is
     * the operator code.
     *
     * @param  Builder<User>  $query
     */
    public function scopeEligibleOperators(Builder $query): Builder
    {
        return $query->role(Roles::agents())
            ->where('is_active', true)
            ->where('may_receive_referrals', true)
            ->whereNotNull('exten')
            ->where('exten', '!=', '')
            ->orderBy('name');
    }

    /** The operator code = trimmed extension. */
    public function operatorCode(): ?string
    {
        $exten = trim((string) ($this->exten ?? ''));

        return $exten === '' ? null : $exten;
    }

    /** @return HasMany<CrmReferral, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(CrmReferral::class, 'referred_by');
    }
}
