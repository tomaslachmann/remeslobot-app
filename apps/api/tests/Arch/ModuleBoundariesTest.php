<?php

/*
 * Hranice modulů (ADR 0035). Modul je složka `app/Domain/<Modul>`.
 * Rozhraní modulu jsou třídy přímo v jeho jmenném prostoru.
 * Vše v `App\Domain\<Modul>\Internal` smí používat jen tentýž modul.
 */

$modules = array_map('basename', glob(__DIR__.'/../../app/Domain/*', GLOB_ONLYDIR) ?: []);

foreach ($modules as $module) {
    arch("modul {$module}: vnitřek používá jen sám modul")
        ->expect("App\\Domain\\{$module}\\Internal")
        ->toOnlyBeUsedIn("App\\Domain\\{$module}");
}

arch('doména nezávisí na HTTP vrstvě')
    ->expect('App\Domain')
    ->not->toUse('App\Http');

arch('žádné ladicí funkce v kódu')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

test('zápis do firemních tabulek otevírá jen Actions::run', function () {
    $povoleno = [
        realpath(__DIR__.'/../../app/Domain/Actions/Internal/WriteGuard.php'),
        realpath(__DIR__.'/../../app/Support/Tenancy/CompanyTable.php'),
    ];
    $soubory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../app', FilesystemIterator::SKIP_DOTS));
    $porusuje = [];

    foreach ($soubory as $soubor) {
        if ($soubor->getExtension() === 'php'
            && ! in_array($soubor->getRealPath(), $povoleno, true)
            && str_contains((string) file_get_contents($soubor->getRealPath()), 'app.in_action')) {
            $porusuje[] = $soubor->getRealPath();
        }
    }

    expect($porusuje)->toBe([]);
});
