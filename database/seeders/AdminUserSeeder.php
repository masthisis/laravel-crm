<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The first accounts: the sales manager (who then adds the agents) and the
 * developer (who runs «ورود اولیه داده‌ها»). Outside local the passwords
 * must come from CRM_ADMIN_PASSWORD / CRM_DEVELOPER_PASSWORD; locally they
 * default to ChangeMe!2024 and a demo agent is added.
 */
class AdminUserSeeder extends Seeder
{
    private const LOCAL_PASSWORD = 'ChangeMe!2024';

    public function run(): void
    {
        $local = app()->environment('local', 'testing');
        $config = config('crm.seed_users');

        $this->account($config['admin_email'], $config['admin_password'], 'مدیر سیستم', Roles::SALES_MANAGER, $local);
        $this->account($config['developer_email'], $config['developer_password'], 'توسعه‌دهنده', Roles::DEVELOPER, $local);

        if ($local && ! User::query()->where('email', 'agent@example.com')->exists()) {
            User::create(['name' => 'کارشناس فروش', 'email' => 'agent@example.com', 'exten' => '106', 'password' => self::LOCAL_PASSWORD])
                ->assignRole(Roles::SALES_AGENT);
        }
    }

    private function account(string $email, ?string $password, string $name, string $role, bool $local): void
    {
        if (User::query()->where('email', $email)->exists()) {
            return;
        }

        if (blank($password) && ! $local) {
            throw new RuntimeException("Set the password for {$email} (CRM_ADMIN_PASSWORD / CRM_DEVELOPER_PASSWORD) before seeding.");
        }

        User::create(['name' => $name, 'email' => $email, 'password' => $password ?: self::LOCAL_PASSWORD])->assignRole($role);
    }
}
