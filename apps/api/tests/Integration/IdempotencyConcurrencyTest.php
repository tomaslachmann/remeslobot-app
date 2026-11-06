<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\Counter;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

it('příkaz se stejným klíčem čeká, dokud souběžný příkaz s tím klíčem nedoběhne', function () {
    [$a] = Companies::two();
    $lock = TransactionLock::key('idempotency', $a->id.':klic-z');

    // Druhé spojení drží zámek klíče, jako by souběžný příkaz ještě běžel.
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect(fn () => app(Actions::class)->run(Actor::system($a->id), new Counter, 'klic-z'))
            ->toThrow(QueryException::class, 'lock timeout')
            // Stejná firma zapsaná velkými písmeny čeká na stejný zámek.
            ->and(fn () => app(Actions::class)->run(Actor::system(strtoupper($a->id)), new Counter, 'klic-z'))
            ->toThrow(QueryException::class, 'lock timeout')
            // Bez klíče se nečeká.
            ->and(app(Actions::class)->run(Actor::system($a->id), new Counter)->ok())->toBeTrue();
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
});
