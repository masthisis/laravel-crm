<?php

use App\Filament\Pages\Auth\Login;
use App\Jobs\RunInitialImport;
use App\Models\User;
use App\Services\Intake\InitialImportService;
use App\Services\Legacy\LegacyOperatorImporter;
use App\Support\Roles;
use Database\Seeders\LeadServiceSourceSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Concerns\UsesLegacyDatabase;

uses(RefreshDatabase::class, UsesLegacyDatabase::class);

/** «کاربران CRM قدیمی»: old operators become agents with the same username and password. */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new LeadServiceSourceSeeder)->run();
    $this->bootLegacyDatabase();
    $this->legacyInsert('rayan_crmoperator', ['id' => 1, 'username' => 'reza', 'password' => 'pass12345', 'name' => 'Reza', 'family' => 'K', 'exten' => '107', 'active' => 1]);
    $this->legacyInsert('rayan_crmoperator', ['id' => 2, 'username' => 'old', 'password' => 'oldpass99', 'name' => 'Old', 'family' => 'A', 'exten' => '108', 'active' => 0]);
    $this->legacyInsert('rayan_crmoperator', ['id' => 3, 'username' => 'mina', 'password' => 'mina00000', 'name' => 'Mina', 'family' => 'B', 'exten' => '109', 'active' => 1]);
});

it('creates agents with the old password hashed, links an existing agent by extension and is safe to re-run', function () {
    $existing = User::factory()->create(['exten' => '109', 'password' => 'mine-kept'])->assignRole(Roles::SALES_AGENT);

    $r = app(LegacyOperatorImporter::class)->import();
    expect($r)->toMatchArray(['read' => 3, 'created' => 2, 'linked' => 1]);

    $reza = User::query()->where('username', 'reza')->sole();
    expect(Hash::check('pass12345', $reza->password))->toBeTrue()
        ->and($reza->password)->not->toBe('pass12345')
        ->and($reza->hasRole(Roles::SALES_AGENT))->toBeTrue()
        ->and($reza->exten)->toBe('107')
        ->and(User::query()->where('username', 'old')->sole()->is_active)->toBeFalse()
        ->and($existing->fresh()->legacy_operator_id)->toBe(3)
        ->and(Hash::check('mine-kept', $existing->fresh()->password))->toBeTrue(); // a CRM-made agent keeps their password

    $reza->update(['password' => 'changed-in-crm']);
    expect(app(LegacyOperatorImporter::class)->import())->toMatchArray(['created' => 0, 'linked' => 0])
        ->and(Hash::check('changed-in-crm', $reza->fresh()->password))->toBeTrue();
});

it('refuses a username another CRM user already has', function () {
    User::factory()->create(['username' => 'reza']);

    $r = app(LegacyOperatorImporter::class)->import();

    expect($r['skipped'])->toHaveKey('reza')->and(User::query()->where('username', 'reza')->count())->toBe(1);
});

it('runs as the first import step and the agent logs in with the old username and password', function () {
    $imports = app(InitialImportService::class);
    expect(array_key_first($imports->steps()))->toBe('operators');
    $imports->start('operators');
    (new RunInitialImport('operators'))->handle($imports);
    expect($imports->state('operators')->finished_at)->not->toBeNull();

    Filament::setCurrentPanel(Filament::getPanel('agent'));
    Livewire::test(Login::class)->fillForm(['email' => 'reza', 'password' => 'wrong'])->call('authenticate')->assertHasFormErrors(['email']);
    Livewire::test(Login::class)->fillForm(['email' => 'reza', 'password' => 'pass12345'])->call('authenticate')->assertHasNoFormErrors();
    expect(auth()->user()->username)->toBe('reza');
});
