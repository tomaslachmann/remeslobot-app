<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

function assertDeleteDenied(Closure $operation, string $message): void
{
    try {
        $operation();
        test()->fail('Mazání mělo být odmítnuto.');
    } catch (QueryException $e) {
        expect($e->errorInfo[0])->toBe('42501')->and($e->getMessage())->toContain($message);
    }
}

it('vlastník může při údržbě smazat firemní i uživatelská data bez aplikační akce', function () {
    [$company] = Companies::two();
    $user = Companies::user();
    Companies::addMember($company, $user);
    $owner = DB::connection(Connections::OWNER);
    expect($owner->table('memberships')->where('company_id', $company->id)->delete())->toBe(1)
        ->and($owner->table('user_action_invocations')->where('user_id', $user->id)->delete())->toBeGreaterThan(0);
});

it('aplikace ani retenční role bez uděleného práva nesmaže členství', function () {
    [$company] = Companies::two();
    Companies::addMember($company, Companies::user());
    assertDeleteDenied(fn () => DB::table('memberships')->delete(), 'Mazat data jde jen přes Actions::run');
    assertDeleteDenied(fn () => DB::table('user_action_invocations')->delete(), 'Mazat uživatelská data jde jen přes uživatelskou akci');
    assertDeleteDenied(fn () => DB::connection(Connections::RETENTION)->table('memberships')->delete(), 'permission denied');
});

it('role BYPASSRLS může mazat pouze tabulky, pro které dostala právo', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_privileged_delete (id uuid primary key, company_id uuid not null)');
    try {
        CompanyTable::enableRls('test_privileged_delete', connection: Connections::OWNER);
        $owner->statement('grant select, delete on test_privileged_delete to '.Roles::RETENTION);
        $owner->table('test_privileged_delete')->insert([
            'id' => '00000000-0000-7000-8000-000000000096',
            'company_id' => '00000000-0000-7000-8000-000000000097',
        ]);
        assertDeleteDenied(fn () => DB::table('test_privileged_delete')->delete(), 'Mazat data jde jen přes Actions::run');
        expect(DB::connection(Connections::RETENTION)->table('test_privileged_delete')->delete())->toBe(1);
        assertDeleteDenied(fn () => DB::connection(Connections::RETENTION)->table('memberships')->delete(), 'permission denied');
    } finally {
        $owner->statement('drop table test_privileged_delete');
    }
});
