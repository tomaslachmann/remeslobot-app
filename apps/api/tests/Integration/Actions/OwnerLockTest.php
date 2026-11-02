<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\CountingUserAction;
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

it('zamčený agregát je slučitelný se sdíleným zámkem vlastníka a řadí souběžné změny', function () {
    [$company] = Firmy::dve();
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $owner->select('select id from companies where id = ? for key share', [$company->id]);
        CompanyContext::run($company->id, function () use ($company) {
            DB::statement("set local lock_timeout = '200ms'");
            DB::select('select id from companies where id = ? for key share', [$company->id]);
            expect(LockedAggregate::find(Company::class, $company->id)->id)->toBe($company->id);
        });
    } finally {
        $owner->rollBack();
    }

    CompanyContext::run($company->id, function () use ($company, $owner) {
        LockedAggregate::find(Company::class, $company->id);
        $owner->beginTransaction();
        try {
            $owner->statement("set local lock_timeout = '200ms'");
            expect(fn () => $owner->select('select id from companies where id = ? for no key update', [$company->id]))
                ->toThrow(QueryException::class, 'lock timeout');
        } finally {
            $owner->rollBack();
        }
    });
});
