<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\Companies;

/*
 * Pomocník testů pro zápis jako uvnitř akce: příznak `app.in_action` nesmí uniknout do zbytku
 * testu (pod `RefreshDatabaseAsOwner` je `CompanyContext::run` jen savepoint, jehož uvolnění
 * lokální nastavení nevrátí) a chyba SQL uvnitř musí projít ven taková, jaká byla.
 */

function inActionFlag(): ?string
{
    $flag = DB::scalar("select current_setting('app.in_action', true)");

    return is_string($flag) ? $flag : null;
}

it('po zápisu příznak akce vrátí a výsledek zápisu předá', function () {
    [$a] = Companies::two();

    $seen = InsideAction::run($a->id, fn () => inActionFlag());

    expect($seen)->toBe(strtolower($a->id))
        ->and(inActionFlag())->toBeIn(['', null]);
});

it('chyba SQL uvnitř projde ven s původním SQLSTATE a příznak po ní nezůstane', function () {
    [$a] = Companies::two();

    // Chybějící povinné sloupce: NOT NULL (23502), ne 25P02 z dotazu na přerušené transakci.
    expect(fn () => InsideAction::run($a->id, fn () => DB::table('action_invocations')->insert(['id' => (string) Str::uuid7(), 'company_id' => $a->id])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23502'))
        ->and(inActionFlag())->toBeIn(['', null]);
});
