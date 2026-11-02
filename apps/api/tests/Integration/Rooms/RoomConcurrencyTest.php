<?php

use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

it('dvě různé zprávy téhož nového člověka čekají na místnost za sebou, takže vznikne jedna', function () {
    [$a] = Firmy::dve();
    $jan = People::create($a, 'Jan', '+420 731 000 111');
    $zamek = TransactionLock::key('room', "{$a->id}:person:{$jan}");

    // Druhé spojení drží zámek místnosti, jako by ji souběžná zpráva téhož člověka zakládala.
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$zamek]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect(fn () => Rooms::sms($a, '731 000 111', 'První'))->toThrow(QueryException::class, 'lock timeout')
            // Jiný člověk nečeká.
            ->and(Rooms::sms($a, '602 111 222')->excludedBy)->toBeNull();
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$zamek]);
    }

    $prvni = Rooms::sms($a, '731 000 111', 'První');
    $druha = Rooms::sms($a, '731 000 111', 'Druhá');

    expect($druha->roomId)->toBe($prvni->roomId)
        ->and(People::count($a, 'rooms'))->toBe(2);
});
