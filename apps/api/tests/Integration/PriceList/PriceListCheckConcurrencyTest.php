<?php

use App\Domain\Actions\Rejection;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\Check\PriceListCheck;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;

/*
 * Souběh kontroly ceny proti ceníku se změnou ceny (#99): kontrola drží položky sdíleným zámkem do konce transakce
 * akce, takže doklad nevznikne se starou cenou bez otázky. Druhé spojení (vlastník schématu) hraje souběžnou změnu
 * ceny.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    $this->company = Companies::create('Hájek podlahy');
    $this->vinyl = PriceList::confirmedItem($this->company);
});

it('změna ceny čeká, dokud běží transakce, která ceny zkontrolovala', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement("set lock_timeout = '200ms'");

    try {
        CompanyContext::run($this->company->id, function () use ($owner) {
            PriceListCheck::assertCurrent([new PreviewedPrice($this->vinyl, 35000)]);

            // Akce teď zapisuje doklad s cenou 350; souběžná změna ceny se k položce nedostane.
            expect(fn () => $owner->update('update price_list_items set unit_price = 38000 where id = ?', [$this->vinyl]))
                ->toThrow(QueryException::class, 'lock timeout');
        });
    } finally {
        $owner->statement('reset lock_timeout');
    }

    // Po konci transakce změna projde.
    expect($owner->update('update price_list_items set unit_price = 38000 where id = ?', [$this->vinyl]))->toBe(1);
});

it('kontrola čeká na rozběhnutou změnu ceny a po ní se zeptá, starou cenu nepřečte', function () {
    $owner = DB::connection(Connections::OWNER);
    $check = fn () => CompanyContext::run($this->company->id, fn () => PriceListCheck::assertCurrent([new PreviewedPrice($this->vinyl, 35000)]));
    $owner->beginTransaction();
    $owner->update('update price_list_items set unit_price = 38000 where id = ?', [$this->vinyl]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect($check)->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::statement('reset lock_timeout');
        $owner->commit();
    }

    expect($check)->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe(PriceListCheck::CHANGED));
});
