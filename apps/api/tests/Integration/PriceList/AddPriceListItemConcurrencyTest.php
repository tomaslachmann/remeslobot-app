<?php

use App\Domain\Actions\Outcome;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;

uses(CleanDatabase::class);

it('přidání téhož názvu a jednotky čeká na souběžné přidání, takže duplikát dostane odmítnutí, ne chybu indexu', function () {
    $a = Companies::create('Hájek podlahy');
    PriceList::member($a);
    $lock = TransactionLock::key('price_list_item', "{$a->id}:square_metre:Pokládka vinylu");

    // Druhé spojení drží zámek, jako by souběžné přidání ještě nedoběhlo.
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect(fn () => PriceList::add($a))->toThrow(QueryException::class, 'lock timeout')
            // Jiná jednotka nečeká.
            ->and(PriceList::add($a, unit: 'piece')->ok())->toBeTrue();
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }

    expect(PriceList::add($a)->ok())->toBeTrue()
        ->and(PriceList::add($a))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => 'price_list_item_exists'])
        ->and(CompanyActions::count($a, 'price_list_items'))->toBe(2);
});

it('zámek se bere dřív, než akce hledá existující položku', function () {
    $a = Companies::create('Hájek podlahy');
    PriceList::member($a);
    $lock = TransactionLock::key('price_list_item', "{$a->id}:square_metre:Pokládka vinylu");
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps, $lock) {
        if (str_contains($query->sql, 'pg_advisory_xact_lock') && $query->bindings === [$lock]) {
            $steps[] = 'lock';
        } elseif (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'price_list_items')) {
            $steps[] = 'lookup';
        }
    });

    expect(PriceList::add($a)->ok())->toBeTrue()
        ->and($steps)->toBe(['lock', 'lookup']);
});
