<?php

namespace App\Support;

use App\Models\User;

/**
 * The CRM's four sales roles, two per panel, plus the developer.
 *
 * Managers work in the admin panel: the sales manager runs the whole CRM
 * (sources, commission, money); the CRM manager feeds and refers leads.
 * Agents work in the agent panel; the support agent has exactly the
 * sales agent's rights under another name.
 */
class Roles
{
    public const SALES_MANAGER = 'sales_manager';

    public const CRM_MANAGER = 'crm_manager';

    public const SALES_AGENT = 'sales_agent';

    public const SUPPORT_AGENT = 'support_agent';

    /** Runs the one-time legacy imports after a deployment; not part of the sales team. */
    public const DEVELOPER = 'developer';

    public static function label(string $role): string
    {
        return match ($role) {
            self::SALES_MANAGER => 'مدیر فروش',
            self::CRM_MANAGER => 'مدیر CRM',
            self::SALES_AGENT => 'کارشناس فروش',
            self::SUPPORT_AGENT => 'کارشناس پشتیبانی',
            self::DEVELOPER => 'توسعه‌دهنده',
            default => $role,
        };
    }

    /** @return array<int, string> admin-panel roles */
    public static function managers(): array
    {
        return [self::SALES_MANAGER, self::CRM_MANAGER];
    }

    /** Admins (the two managers) see every author's notes; agents only their own. */
    public static function isAdmin(User $user): bool
    {
        return $user->hasAnyRole(self::managers());
    }

    /** @return array<int, string> agent-panel roles (they receive referrals) */
    public static function agents(): array
    {
        return [self::SALES_AGENT, self::SUPPORT_AGENT];
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return [...self::managers(), ...self::agents(), self::DEVELOPER];
    }
}
