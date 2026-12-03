<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Illuminate\Support\Str;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;

/*
 * Druh neúspěchu u hledání v šuplíku (#1733, tabulka chování v ticketu): porušený kontrakt věty je formální chyba
 * a pokus na nález (strop 2) neubírá; nálezem je jen nález kontroly. Obnovený tah počítá z druhů uložených v krocích.
 */

uses(CleanDatabase::class);

it('věta poruší kontrakt míst, pak nález kontroly, pak platná věta: odpověď odejde', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá druhy neúspěchu, get_total vynechává', $total);
    $model = FakeModel::swap([
        DrawerTotals::answer('Dluží ti {total:1}.', [], []),
        DrawerTotals::answer('Dluží ti {total:1}, tedy asi 3 lidi.', [], [$total], 'call_finding'),
        ReplyTurns::checkFinds('3 lidi'),
        DrawerTotals::answer('Dluží ti {total:1}.', [], [$total], 'call_fixed'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    expect(array_column(array_filter(DrawerTotals::toolResults($model), fn (array $result) => $result['error']), 'text'))->toHaveCount(2)
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('obnovený tah počítá z uložených druhů: formální chyba a nález před pádem pokus na nález nevyčerpaly', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá druhy po pádu, get_total vynechává', $total);
    $model = FakeModel::swap([
        DrawerTotals::answer('Dluží ti {total:1}.', [], []),
        DrawerTotals::answer('Dluží ti {total:1}, tedy asi 3 lidi.', [], [$total], 'call_finding'),
        ReplyTurns::checkFinds('3 lidi'),
        fn () => throw new RuntimeException('model spadl'),
        DrawerTotals::answer('Dluží ti {total:1}.', [], [$total], 'call_fixed'),
        ReplyTurns::checkPasses(),
    ]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(2)
        ->and($model->remaining())->toBe(0)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('neznámá adresa záznamu, pak nález kontroly, pak platná věta: odpověď odejde', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    $missing = 'people/'.Str::uuid7();
    DrawerTotals::known('součet z přípravy testu a schválně neexistující adresa: test hlídá druhy neúspěchu', $total, $missing);
    $model = FakeModel::swap([
        DrawerTotals::answer('Dluží ti {total:1}.', [$missing], [$total]),
        DrawerTotals::answer('Dluží ti {total:1}, tedy asi 3 lidi.', [], [$total], 'call_finding'),
        ReplyTurns::checkFinds('3 lidi'),
        DrawerTotals::answer('Dluží ti {total:1}.', [], [$total], 'call_fixed'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $errors = array_column(array_filter(DrawerTotals::toolResults($model), fn (array $result) => $result['error']), 'text');
    expect($errors)->toHaveCount(2)
        ->and(array_values($errors)[0])->toContain('v šuplíku není, nic se neuložilo')
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});
