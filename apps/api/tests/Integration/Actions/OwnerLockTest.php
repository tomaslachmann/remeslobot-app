<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActionSafety\CountingUserAction;
use Tests\Support\Akce\Pocitadlo;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('po dobu transakce akce drží vlastníka proti souběžnému výmazu', function (bool $personal) {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement("set lock_timeout = '200ms'");
    try {
        if ($personal) {
            $user = Firmy::user();
            $id = $user->id;
            $table = 'users';
            $run = fn (Closure $callback) => UserContext::run($id, $callback);
            $action = fn () => app(Actions::class)->run(Actor::user($id), new CountingUserAction);
        } else {
            [$company] = Firmy::dve();
            $id = $company->id;
            $table = 'companies';
            $run = fn (Closure $callback) => CompanyContext::run($id, $callback);
            $action = fn () => app(Actions::class)->run(Actor::system($id), new Pocitadlo);
        }
        $run(function () use ($owner, $table, $id, $action) {
            expect($action()->ok())->toBeTrue()
                ->and(fn () => $owner->select("select id from {$table} where id = ? for update", [$id]))
                ->toThrow(QueryException::class, 'lock timeout');
        });
        expect($owner->select("select id from {$table} where id = ? for update", [$id]))->toHaveCount(1);
    } finally {
        $owner->statement('reset lock_timeout');
    }
})->with(['firma' => [false], 'uživatel' => [true]]);
