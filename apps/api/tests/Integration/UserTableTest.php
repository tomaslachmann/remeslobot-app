<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('stejné uživatelské politiky chrání i budoucí tabulku zařízení', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_user_devices (id uuid primary key, user_id uuid not null)');
    try {
        UserTable::enableRls('test_user_devices', connection: Connections::OWNER);
        [$company] = Firmy::dve();
        $first = Firmy::user();
        $other = Firmy::user();
        $device = (string) Str::uuid7();
        UserContext::run($first->id, fn () => app(Actions::class)->run(Actor::system($company->id), new VlozRadek('test_user_devices', [
            'id' => $device, 'user_id' => $first->id,
        ])));
        expect(DB::table('test_user_devices')->count())->toBe(0)
            ->and(UserContext::run($other->id, fn () => DB::table('test_user_devices')->count()))->toBe(0)
            ->and(UserContext::run($first->id, fn () => DB::table('test_user_devices')->count()))->toBe(1);
        expect(fn () => UserContext::run($other->id, fn () => app(Actions::class)->run(Actor::system($company->id), new VlozRadek('test_user_devices', [
            'id' => (string) Str::uuid7(), 'user_id' => $first->id,
        ]))))->toThrow(QueryException::class);
        expect(fn () => UserContext::run($first->id, fn () => DB::table('test_user_devices')->delete()))->toThrow(QueryException::class);
    } finally {
        $owner->statement('drop table test_user_devices');
    }
});
