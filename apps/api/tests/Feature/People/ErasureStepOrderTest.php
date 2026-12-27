<?php

use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Erasure\LocksBeforeErasure;

/*
 * Pořadí zámků výmazu člověka (#296, review #2268 kolo 2 L2). Krok návrhů zamyká návrhy; schválený příkaz drží svůj
 * řádek (zakázku, nabídku, termín, náklad) a teprve pak se vyřizuje jeho návrh. Výmaz proto musí návrhy zamknout až po
 * všem ostatním, jinak s takovým příkazem uvázne. Pořadí kroků dává pořadí registrace providerů a nic jiného ho nehlídá.
 */
it('po kroku návrhů běží jen kroky, které své zámky berou předem', function () {
    $steps = app(ErasureSteps::class)->all();
    $names = array_map(fn (ErasureStep $step): string => $step->name(), $steps);
    $proposals = array_search('proposals', $names, true);

    expect($proposals)->toBeInt();
    $later = array_filter(array_slice($steps, $proposals + 1), fn (ErasureStep $step): bool => ! $step instanceof LocksBeforeErasure);

    expect(array_map(fn (ErasureStep $step): string => $step->name(), array_values($later)))->toBe([]);
});

it('soubory se mažou až po krocích, které smažou zprávy a dokumenty a zahodí nepodepsané protokoly (#1569)', function () {
    $names = array_map(fn (ErasureStep $step): string => $step->name(), app(ErasureSteps::class)->all());
    $before = array_slice($names, 0, (int) array_search('files', $names, true));

    expect($before)->toContain('rooms', 'papers', 'handover_protocols');
});

it('rozhovor řemeslníka s Bárou se maže až po kroku návrhů: karty vymazaného pozná podle jeho značky (#1569)', function () {
    $names = array_map(fn (ErasureStep $step): string => $step->name(), app(ErasureSteps::class)->all());

    expect(array_search('assistant_conversation', $names, true))->toBeInt()->toBeGreaterThan((int) array_search('proposals', $names, true));
});

it('nabídky zmizí dřív než soubory s jejich PDF a dřív, než krok návrhů hledá jejich karty (#1569)', function () {
    $names = array_map(fn (ErasureStep $step): string => $step->name(), app(ErasureSteps::class)->all());
    $quotes = array_search('quotes', $names, true);

    expect($quotes)->toBeInt()->toBeLessThan((int) array_search('files', $names, true))
        ->toBeLessThan((int) array_search('proposals', $names, true));
});

it('přepsané zakázky se zamykají dřív než dohody, paměť a záznamy Zápisníku, stejně jako u zápisu nového zákazníka (#1570)', function () {
    $locking = array_filter(app(ErasureSteps::class)->all(), fn (ErasureStep $step): bool => $step instanceof LocksBeforeErasure);
    $names = array_values(array_map(fn (ErasureStep $step): string => $step->name(), $locking));

    [$jobs, $rules, $memories, $notebook] = array_map(fn (string $step): int|false => array_search($step, $names, true), ['jobs', 'rules', 'memories', 'notebook']);

    expect($jobs)->toBeInt()
        ->and($rules)->toBeInt()->toBeGreaterThan($jobs)
        ->and($memories)->toBeInt()->toBeGreaterThan($jobs)
        ->and($notebook)->toBeInt()->toBeGreaterThan($jobs);
});

it('koncepty dokladů se mažou až po zámku zakázek a dřív, než krok návrhů hledá jejich karty (#1570)', function () {
    $names = array_map(fn (ErasureStep $step): string => $step->name(), app(ErasureSteps::class)->all());
    $documents = array_search('documents', $names, true);

    expect($documents)->toBeInt()->toBeGreaterThan((int) array_search('jobs', $names, true))
        ->toBeLessThan((int) array_search('proposals', $names, true));
});
