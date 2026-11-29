<?php

namespace Database\Seeders;

use App\Models\LeadSource;
use Illuminate\Database\Seeder;

/**
 * System lead sources (spec 05 §2): one per legacy form family. Leads
 * come only from these sources, imports and «لید جدید»,
 * each with its default CRM lead_type, badge and facet fields.
 */
class LeadServiceSourceSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::sources() as $attributes) {
            LeadSource::query()->updateOrCreate(
                ['slug' => $attributes['slug']],
                $attributes,
            );
        }
    }

    /** @return list<array<string, mixed>> */
    public static function sources(): array
    {
        return [
            [
                'slug' => 'starttraining',
                'name' => 'درخواست مشاوره',
                'type' => 'webhook',
                'color' => '#3B82F6',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'app_moshavare',
                'importable' => true,
                'sort' => 10,
                'config' => ['facets' => ['category', 'verified']],
            ],
            [
                'slug' => 'ask',
                'name' => 'از من بپرس (کریپتو پامپ)',
                'type' => 'webhook',
                'color' => '#8B5CF6',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'cryptopumpt_link',
                'importable' => true,
                'sort' => 20,
                'config' => ['facets' => ['learning', 'datingtime']],
            ],
            [
                'slug' => 'lead_from_admin',
                'name' => 'ثبت توسط ادمین',
                'type' => 'manual',
                'color' => '#64748B',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'crm_lead_type_map' => [
                    ['field' => 'lead_type', 'value' => 'وبینار', 'lead_type' => 'lead_webinar'],
                    ['field' => 'lead_type', 'value' => 'کریپتو پامپ', 'lead_type' => 'cryptopumpt_link'],
                    ['field' => 'lead_type', 'value' => 'مشاوره اپ', 'lead_type' => 'app_moshavare'],
                    ['field' => 'lead_type', 'value' => 'دکس', 'lead_type' => 'dex_gheyrehozoori'],
                    ['field' => 'lead_type', 'value' => 'دکس غیرحضوری', 'lead_type' => 'dex_gheyrehozoori'],
                ],
                'importable' => true,
                'sort' => 30,
                'config' => ['facets' => ['lead_type', 'from_user']],
            ],
            [
                'slug' => 'requestcall',
                'name' => 'درخواست تماس',
                'type' => 'webhook',
                'color' => '#0EA5E9',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'importable' => true,
                'sort' => 40,
                'config' => ['facets' => ['verified', 'comment']],
            ],
            [
                'slug' => 'consult_users',
                'name' => 'رزرو مشاوره',
                'type' => 'webhook',
                'color' => '#14B8A6',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'sort' => 50,
                'config' => ['facets' => ['consult_main', 'consult_type', 'consult_status']],
            ],
            [
                'slug' => 'webinar',
                'name' => 'ثبت‌نام وبینار',
                'type' => 'webhook',
                'color' => '#F59E0B',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_webinar',
                'importable' => true,
                'sort' => 60,
                'config' => ['facets' => ['webinar_id', 'new_user']],
            ],
            [
                'slug' => 'campaign',
                'name' => 'بازدید کمپین',
                'type' => 'webhook',
                'color' => '#EF4444',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'sort' => 70,
                'config' => ['facets' => ['page']],
            ],
            [
                'slug' => 'oncalls',
                'name' => 'صف تماس',
                'type' => 'manual',
                'color' => '#F97316',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'importable' => true,
                'sort' => 80,
                'config' => ['facets' => ['category', 'call_status']],
            ],
            [
                // W13 /consult/form (spec 02, 03 §4: new source, polled — not hooked in legacy)
                'slug' => 'authexchange',
                'name' => 'احراز هویت در صرافی',
                'type' => 'webhook',
                'color' => '#0EA5E9',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'lead_from_admin',
                'sort' => 85,
                'config' => ['facets' => ['status']],
            ],
            [
                // Identified visits of the UTM links admins build in the dashboard (utm_link.origin = 'dashboard').
                'slug' => 'utm_link',
                'name' => 'لینک UTM',
                'type' => 'database_sync',
                'color' => '#D946EF',
                'kind' => LeadSource::KIND_SYSTEM,
                'driver' => LeadSource::DRIVER_STORED,
                'crm_lead_type' => 'utm_link',
                'sort' => 90,
                'config' => ['facets' => ['link_id', 'utm_source', 'utm_campaign', 'identification_type']],
            ],
        ];
    }
}
