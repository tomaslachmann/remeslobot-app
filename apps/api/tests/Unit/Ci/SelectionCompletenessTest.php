<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ImportGraph;

/*
 * Zkouška úplnosti výběru nad skutečným stromem (review #1724): případy, kdy výběr minul test, který změnu
 * zachytí. Registry, vazby v kontejneru a kód volaný z podprocesu graf odkazů sám nevidí; tady se hlídá, že je vidí
 * výběr. Úplnost proti mapě pokrytí (#1725) je v těle #1724. Přejmenovaný soubor v seznamu se tu opraví spolu s ním.
 */

/** @return list<string>|null výběr pro změnu `$path` (od `apps/api`); null znamená celou sadu */
function selectedOnTree(string $path): ?array
{
    static $selection = null;
    $selection ??= new AffectedIntegrationTests(ImportGraph::scan(PhpFiles::root()));

    return $selection->for(['apps/api/'.$path]);
}

/** Vybere změna `$path` všechny testy, které vybere `$covering`? Celá sada je vždy úplná. */
function selectsAtLeast(string $path, string $covering): void
{
    $expected = selectedOnTree($covering) ?? [];

    expect($expected)->not->toBeEmpty()
        ->and(selectedOnTree($path) ?? $expected)->toContain(...$expected);
}

it('implementace vázaná v kontejneru vybere aspoň testy svého rozhraní', function (string $implementation, string $interface) {
    selectsAtLeast($implementation, $interface);
})->with([
    'strop útraty' => ['app/Domain/SpendingCap/Watch/CompanySpendWatch.php', 'app/Domain/Ai/Spending/SpendWatch.php'],
    'původ tahu' => ['app/Domain/Assistant/Modes/Origins/ModeTurnOrigins.php', 'app/Domain/Proposals/TurnOrigins.php'],
    'věta o změně' => ['app/Domain/Assistant/Modes/Tradesman/Changes/TurnChangeSentence.php', 'app/Domain/Conversation/Changes/ChangeSentence.php'],
]);

it('člen registru z tagu vybere aspoň testy registru', function (string $member, string $registry) {
    selectsAtLeast($member, $registry);
})->with([
    'režim řemeslníka' => ['app/Domain/Assistant/Modes/Tradesman/TradesmanMode.php', 'app/Domain/Assistant/Modes/TurnModes.php'],
    'pokyny režimu vedle kódu' => ['app/Domain/Assistant/Modes/Tradesman/instructions.md', 'app/Domain/Assistant/Modes/TurnModes.php'],
]);

it('nástroj vybere test, který prochází všechny nástroje přes registr a hlídá jejich schéma', function () {
    expect(selectedOnTree('app/Domain/Assistant/Tools/ProposeWorkingHours/ProposeWorkingHoursTool.php'))
        ->toContain('tests/Integration/Assistant/ToolRoomFromTurnTest.php');
});

it('pomůcka volaná z kódu pro podproces vybere test, který ji v řetězci jmenuje', function () {
    expect(selectedOnTree('tests/Support/Rooms/MoveRoomMessages.php'))->toContain('tests/Integration/Rooms/AssignmentLockTest.php');
});
