<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('vlastník může při údržbě smazat firemní i uživatelská data bez aplikační akce', function () {
    [$company] = Firmy::dve();
    $user = Firmy::user();
    Firmy::clen($company, $user);
    $owner = DB::connection(Connections::OWNER);
    expect($owner->table('memberships')->where('company_id', $company->id)->delete())->toBe(1)
        ->and($owner->table('user_action_invocations')->where('user_id', $user->id)->delete())->toBeGreaterThan(0);
});

it('aplikace ani retenční role bez uděleného práva nesmaže členství', function () {
    [$company] = Firmy::dve();
    Firmy::clen($company, Firmy::user());
    expect(fn () => DB::table('memberships')->delete())->toThrow(QueryException::class)
        ->and(fn () => DB::connection(Connections::RETENTION)->table('memberships')->delete())->toThrow(QueryException::class);
});

it('role BYPASSRLS může mazat pouze tabulky, pro které dostala právo', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_privileged_delete (id uuid primary key, company_id uuid not null)');
    try {
        CompanyTable::enableRls('test_privileged_delete', connection: Connections::OWNER);
        $owner->statement('grant select, delete on test_privileged_delete to remeslobot_retention');
        $owner->table('test_privileged_delete')->insert([
            'id' => '00000000-0000-7000-8000-000000000096',
            'company_id' => '00000000-0000-7000-8000-000000000097',
        ]);
        expect(fn () => DB::table('test_privileged_delete')->delete())->toThrow(QueryException::class)
            ->and(DB::connection(Connections::RETENTION)->table('test_privileged_delete')->delete())->toBe(1)
            ->and(fn () => DB::connection(Connections::RETENTION)->table('memberships')->delete())->toThrow(QueryException::class);
    } finally {
        $owner->statement('drop table test_privileged_delete');
    }
});
