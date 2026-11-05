<?php

use App\Domain\Actions\Outcome;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\PriceList;

uses(CistaDatabaze::class);

it('přidání téhož názvu a jednotky čeká na souběžné přidání, takže duplikát dostane odmítnutí, ne chybu indexu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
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
