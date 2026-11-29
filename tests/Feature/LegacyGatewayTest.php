<?php

use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\Repositories\LegacyUserRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\UsesLegacyDatabase;

uses(UsesLegacyDatabase::class);

beforeEach(fn () => $this->bootLegacyDatabase());

it('connects to nothing while legacy is disabled', function () {
    config(['crm.legacy.enabled' => false]);
    DB::purge('legacy');
    File::delete($this->legacyFile);

    expect(fn () => app(LegacyGateway::class)->table('rayan_users'))->toThrow(LegacyDisabled::class)
        ->and(File::exists($this->legacyFile))->toBeFalse(); // sqlite would have created it on connect
});

it('turns a MariaDB statement timeout into LegacyQueryTimeout and leaves other errors alone', function () {
    $pdo = fn (int $code) => tap(new PDOException('x'), fn ($e) => $e->errorInfo = ['70100', $code, 'x']);

    expect(LegacyGateway::translate(new QueryException('legacy', 'select 1', [], $pdo(1969))))->toBeInstanceOf(LegacyQueryTimeout::class)
        ->and(LegacyGateway::translate(new QueryException('legacy', 'select 1', [], $pdo(1146))))->toBeInstanceOf(QueryException::class);
});

it('turns an unreachable legacy server into LegacyQueryTimeout and stops retrying it for a while', function () {
    // A closed port: the connect fails with MySQL client error 2002 at once.
    config(['database.connections.legacy' => ['driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']]);
    DB::purge('legacy');
    Cache::forget('legacy:unreachable');
    $gateway = app(LegacyGateway::class);

    expect(fn () => $gateway->hasTable('rayan_users'))->toThrow(LegacyQueryTimeout::class, 'در دسترس نیست')
        ->and(Cache::get('legacy:unreachable'))->toBeTrue();

    // While the breaker is open nothing connects: pages that read legacy several times fail fast.
    try {
        $gateway->get($gateway->table('rayan_users'));
        $this->fail('expected LegacyQueryTimeout');
    } catch (LegacyQueryTimeout $e) {
        expect($e->getPrevious()?->getMessage())->toBe('legacy unreachable (cached)');
    }
})->skip(fn () => ! extension_loaded('pdo_mysql'), 'needs pdo_mysql');

it('finds a user by any phone notation in phone, phone2 or phone3', function () {
    $this->legacyInsert('rayan_users', [
        ['name' => 'A', 'phone' => '9121111111', 'phone2' => null, 'phone3' => null],
        ['name' => 'B', 'phone' => '9350000000', 'phone2' => '09122222222', 'phone3' => null],
    ]);
    $users = app(LegacyUserRepository::class);

    expect($users->findByPhone('+98 912 111 1111')?->name)->toBe('A')
        ->and($users->findByPhone('۰۹۱۲۲۲۲۲۲۲۲')?->name)->toBe('B')
        ->and($users->findByPhone('021-555'))->toBeNull();
});

it('treats a phone held by two accounts as ambiguous', function () {
    $this->legacyInsert('rayan_users', [
        ['name' => 'A', 'phone' => '9121111111', 'phone3' => null],
        ['name' => 'B', 'phone' => '9350000000', 'phone3' => '9121111111'],
    ]);
    $users = app(LegacyUserRepository::class);

    expect($users->findByPhone('09121111111'))->toBeNull()
        ->and($users->findAllByPhone('09121111111'))->toHaveCount(2);
});

it('never reads the password or tokens', function () {
    $id = $this->legacyInsert('rayan_users', ['name' => 'A', 'phone' => '9121111111', 'password' => 'secret', 'login_token' => 't']);
    $user = app(LegacyUserRepository::class)->findById($id);

    expect(property_exists($user, 'password'))->toBeFalse()
        ->and(property_exists($user, 'login_token'))->toBeFalse();
});

it('searches by phone prefix and by name', function () {
    $this->legacyInsert('rayan_users', [
        ['name' => 'Reza', 'family' => 'Karimi', 'phone' => '9121111111'],
        ['name' => 'Ali', 'family' => 'Rezaei', 'phone' => '9352222222'],
    ]);
    $users = app(LegacyUserRepository::class);

    expect(collect($users->search('0912'))->pluck('name')->all())->toBe(['Reza'])
        ->and(collect($users->search('Reza'))->pluck('name')->sort()->values()->all())->toBe(['Ali', 'Reza'])
        ->and($users->search('R'))->toBe([]);
});
