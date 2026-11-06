<?php

use App\Domain\People\Actions\ResolveSender;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

uses(CleanDatabase::class);

it('párování téhož čísla čeká, dokud souběžné párování nedoběhne, takže nevzniknou dva lidé', function () {
    [$a] = Companies::two();
    $lock = TransactionLock::key('person_identifier', "{$a->id}:phone:+420777123456");

    // Druhé spojení drží zámek čísla, jako by souběžná zpráva z něj ještě zakládala člověka.
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect(fn () => People::run($a, new ResolveSender('phone', '777 123 456')))->toThrow(QueryException::class, 'lock timeout')
            // Jiné číslo nečeká.
            ->and(People::run($a, new ResolveSender('phone', '777 654 321'))->data['created'])->toBeTrue();
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }

    expect(People::messageFrom($a, '777 123 456'))->toBe(People::messageFrom($a, '+420777123456'))
        ->and(People::count($a))->toBe(2);
});
