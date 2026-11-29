<?php

namespace Database\Seeders;

use App\Models\CrmCodeList;
use App\Models\CrmLeadType;
use Illuminate\Database\Seeder;

/**
 * Reference data carried over from the legacy platform (spec 01 §2.5,
 * 04 §3.5, 07, 09 §1, CustomerService config). Insert-if-missing: a
 * re-seed adds new rows and never overwrites what was edited in the panel.
 */
class ReferenceDataSeeder extends Seeder
{
    /** @var array<string, array<int|string, string|array{0: string, 1: string}>> list => code => label (or [label, alias]) */
    public const LISTS = [
        // rayan_prefactor_group.status
        'order_status' => [1 => 'پرداخت نشده', 2 => 'پرداخت شده', 3 => 'در حال آماده‌سازی', 4 => 'ارسال شده', 10 => 'رد شده', 11 => 'حذف شده'],
        // statuses that count as a purchase in the customer file and purchase sync (spec 01 §2.5)
        'order_status_purchase' => [2 => 'پرداخت شده', 3 => 'در حال آماده‌سازی', 4 => 'ارسال شده'],
        // rayan_prefactor_group.pay_type; "default" = any other value (the Saman gateway)
        'pay_type' => [1 => 'پاسارگاد', 5 => 'کارت به کارت', 7 => 'اسنپ‌پی', 'default' => 'سامان'],
        // status 3 on these pay types is a failed checkout start, not a purchase (BazaarPay, Myket)
        'pay_type_failed_checkout' => [8 => 'بازارپی', 9 => 'مایکت'],
        // rayan_ticket_group.status / priority_id
        'ticket_status' => [1 => 'در حال بررسی', 2 => 'پاسخ داده شده', 3 => 'پاسخ توسط کاربر', 4 => 'بسته شده'],
        'ticket_status_waiting' => [1 => 'در حال بررسی', 3 => 'پاسخ توسط کاربر'],
        'ticket_priority' => [1 => 'کم', 2 => 'متوسط', 3 => 'زیاد'],
        // rayan_app_subscriptions.plan_type
        'subscription_plan' => ['3 MONTH' => 'سه ماهه', '6 MONTH' => 'شش ماهه', '12 MONTH' => 'دوازده ماهه'],
        // rayan_app_user_financials risk_level
        'risk_level' => [1 => 'کم‌ریسک', 2 => 'متوسط', 3 => 'پرریسک'],
        // rayan_app_users_test_answers.level; alias = the English risk_type of older rows
        'risk_test_level' => [
            1 => ['بسیار کم‌ریسک', 'Ultra Conservative'], 2 => ['کم‌ریسک', 'Conservative'], 3 => ['محتاط', 'Cautious'],
            4 => ['متعادل رو به کم', 'Stable Balanced'], 5 => ['متعادل', 'Balanced'], 6 => ['متعادل رو به بالا', 'Dynamic Balanced'],
            7 => ['ریسک‌پذیر (رشد)', 'Growth'], 8 => ['پرریسک', 'Aggressive'], 9 => ['فوق پرریسک', 'Speculative'],
        ],
        // signal follow-up states on the customer file
        'signal_state' => ['done' => 'انجام دادم', 'not_done' => 'انجام ندادم', 'unanswered' => 'دیده، بدون پاسخ', 'unseen' => 'ندیده'],
        // utm_record.identification_type, in the UTM dashboard's words
        'utm_identification' => ['signup' => 'ایجاد حساب', 'login' => 'ورود', 'lead' => 'فرم شماره تلفن', 'order' => 'سفارش'],
        // product groups the CRM uses (spec 01 §2.5): product ids
        'product_group.app' => [62 => 'اپلیکیشن', 63 => 'اپلیکیشن', 64 => 'اپلیکیشن'],
        // the call-queue category (rayan_oncallscategory id) that asks the agent for a follow-up date
        'oncall_follow_up_category' => [3 => 'پیگیری مجدد'],
        // left out of every CRM sales count (spec 01 §2.5)
        'product_excluded_from_sales' => [22 => 'محصول ۲۲'],
        // «عدم خرید» dialog (04 §3.5): course = the product ids stored on the referral, reason = the text stored as is
        'reject_course' => ['62,63,64' => 'اپلیکیشن', 26 => 'دوره کریپتو پامپ', 48 => 'دوره غیرحضوری دکس', 60 => 'وبینار'],
        'reject_reason' => [
            'قبلا خرید انجام داده اند' => 'قبلا خرید انجام داده اند', 'شماره اشتباه' => 'شماره اشتباه', 'عدم صلاحیت' => 'عدم صلاحیت',
            'عدم پاسخگویی' => 'عدم پاسخگویی', 'نیاز به دوره ای ندارد' => 'نیاز به دوره ای ندارد', 'ارتباط با ایجنت دیگر' => 'ارتباط با ایجنت دیگر',
            'ارائه مستندات خرید با خط دیگر' => 'ارائه مستندات خرید با خط دیگر',
        ],
    ];

    /** CRM lead types (04 §3.5 badges, 09 §1 PRD rates). */
    public const LEAD_TYPES = [
        ['app_moshavare', 'درخواست مشاوره اپلیکیشن', 2.0],
        ['app_not_pay', 'پرداخت نشده اپلیکیشن', null],
        ['app_not_have', 'اپلیکیشن ندارند', null],
        ['cryptopumpt_link', 'کریپتو پامپ', 2.0],
        ['lead_webinar', 'وبینار', 2.0],
        ['lead_from_admin', 'ثبت شده توسط ادمین', null],
        ['active_latest_lead', '۲ ماه گذشته روی سایت اکتیو بودن', null],
        ['app_users_lead', 'لید تمدید کاربران', 3.0],
        ['unpaid_invoice', 'فاکتور پرداخت‌نشده', 2.0],
        ['dex_gheyrehozoori', 'دکس غیرحضوری', null],
        // PRD rate table (09 §1): only English names exist and the definitions are still open; rename in the panel.
        ['trial_only', 'Trial only', 6.0],
        ['trial_previous', 'Previous customer who entered a trial', 4.0],
        ['consult', 'All consultation requests', 2.0],
        ['churned_20d', 'Churned customers (20-day rule)', 4.0],
        ['renewal', 'Renewal', 3.0],
        ['unregistered', 'Unregistered phone', 2.0],
        ['utm_link', 'لینک UTM', null],
    ];

    public function run(): void
    {
        foreach (self::LISTS as $list => $entries) {
            $sort = 0;
            foreach ($entries as $code => $value) {
                [$label, $alias] = is_array($value) ? $value : [$value, null];
                CrmCodeList::query()->firstOrCreate(['list' => $list, 'code' => (string) $code], ['label' => $label, 'alias' => $alias, 'sort' => $sort++]);
            }
        }

        foreach (self::LEAD_TYPES as $sort => [$slug, $name, $percent]) {
            CrmLeadType::query()->firstOrCreate(['slug' => $slug], ['name' => $name, 'commission_percent' => $percent, 'sort' => $sort]);
        }
    }
}
