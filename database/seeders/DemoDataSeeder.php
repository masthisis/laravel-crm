<?php

namespace Database\Seeders;

use App\Models\LeadEntry;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\LeadCaptureService;
use App\Services\Leads\ReferralService;
use App\Support\Roles;
use Illuminate\Database\Seeder;

/**
 * Local demo data (SEED_DEMO_DATA=true): one user per role, a few leads
 * in the system sources and some of them referred to the agents.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $users = [
            [Roles::CRM_MANAGER, 'مدیر CRM', 'crm-manager@example.com', null],
            [Roles::SALES_AGENT, 'کارشناس فروش', 'sales-agent@example.com', '107'],
            [Roles::SUPPORT_AGENT, 'کارشناس پشتیبانی', 'support-agent@example.com', '108'],
        ];
        foreach ($users as [$role, $name, $email, $exten]) {
            User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'ChangeMe!2024', 'exten' => $exten])->assignRole($role);
        }

        $capture = app(LeadCaptureService::class);
        foreach (['starttraining', 'ask', 'webinar', 'lead_from_admin'] as $i => $slug) {
            $source = LeadSource::query()->where('slug', $slug)->first();
            for ($n = 1; $n <= 5 && $source !== null; $n++) {
                $capture->capture($source, ['phone' => sprintf('912%03d%04d', $i, $n), 'name' => "لید نمونه {$i}-{$n}", 'origin_ref' => "demo-{$slug}-{$n}"]);
            }
        }

        $agents = User::query()->eligibleOperators()->pluck('id')->all();
        $starttraining = LeadSource::query()->where('slug', 'starttraining')->first();
        if ($agents !== [] && $starttraining !== null) {
            app(ReferralService::class)->assign($starttraining, LeadEntry::query()->where('source_id', $starttraining->id)->pluck('id')->all(), $agents, 'round_robin', null, true);
        }
    }
}
