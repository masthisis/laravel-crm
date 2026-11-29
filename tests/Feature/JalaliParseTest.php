<?php

use App\Filament\Admin\Pages\CommissionManager;
use App\Filament\Admin\Pages\ConversionReport;
use App\Models\CommissionPayout;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('knows leap years and month lengths', function () {
    expect(Jalali::isLeap(1403))->toBeTrue()
        ->and(Jalali::isLeap(1404))->toBeFalse()
        ->and(Jalali::daysInMonth(1403, 12))->toBe(30)
        ->and(Jalali::daysInMonth(1404, 12))->toBe(29)
        ->and(Jalali::daysInMonth(1404, 6))->toBe(31)
        ->and(Jalali::daysInMonth(1404, 7))->toBe(30);
});

it('parses Jalali and Gregorian text and rejects impossible dates', function () {
    expect(Jalali::parse('۱۴۰۵/۰۹/۰۹')->toDateString())->toBe('2026-11-30')
        ->and(Jalali::parse('1405/9/9 14:30')->format('Y-m-d H:i'))->toBe('2026-11-30 14:30')
        ->and(Jalali::parse('2026-11-30')->toDateString())->toBe('2026-11-30')
        ->and(Jalali::parse('1403/12/30'))->not->toBeNull()
        ->and(Jalali::parse('1404/12/30'))->toBeNull()   // 1404 is not leap
        ->and(Jalali::parse('1405/13/01'))->toBeNull()
        ->and(Jalali::parse('1405/07/31'))->toBeNull()
        ->and(Jalali::parse('1405/00/10'))->toBeNull()
        ->and(Jalali::parse('2026-02-30'))->toBeNull()
        ->and(Jalali::parse('1405/09/09 25:00'))->toBeNull();
});

function jalaliManager(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $u = User::factory()->create();
    $u->assignRole(Roles::SALES_MANAGER);

    return $u;
}

it('stores the payout date picked as Gregorian ISO and refuses an impossible one', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $manager = jalaliManager();
    $agent = User::factory()->create();

    Livewire::actingAs($manager)->test(CommissionManager::class)
        ->set('payout_agent', $agent->id)->set('payout_amount', '1000')->set('payout_paid_on', '2026-02-30')
        ->call('recordPayout')->assertNotified('تاریخ پرداخت نامعتبر است.');
    expect(CommissionPayout::count())->toBe(0);

    Livewire::actingAs($manager)->test(CommissionManager::class)
        ->set('payout_agent', $agent->id)->set('payout_amount', '1000')->set('payout_paid_on', '1405/09/09')
        ->call('recordPayout');
    expect(substr((string) CommissionPayout::first()->paid_on, 0, 10))->toBe('2026-11-30');
});

it('calculates the conversion report from Jalali or Gregorian date text', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    config(['crm.legacy.enabled' => false]); // we only care that the dates parse; the legacy call is refused afterwards

    Livewire::actingAs(jalaliManager())->test(ConversionReport::class)
        ->set('referral_from', '1405/09/01')->set('referral_to', '2026-12-01')
        ->set('purchase_from', '۱۴۰۵/۰۹/۰۱')->set('purchase_to', '1405/09/30')
        ->call('calculate')->assertNotified();
});
