<?php

use App\Domain\Actions\Action;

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

// Sdílení pomocníci (registr variant, oddělení firem, čas) jsou pod moduly a znovu je používá každý modul.
arch('sdílení pomocníci v App\\Support nezávisí na doménových modulech')
    ->expect('App\Support')
    ->not->toUse('App\Domain');

arch('doména nezávisí na HTTP vrstvě')
    ->expect('App\Domain')
    ->not->toUse('App\Http');

// Bez vlastníka smí běžet jen akce, která ho zakládá: založení firmy, po #13 registrace uživatele.
arch('vlastníka zakládá jen založení firmy')
    ->expect('App\Domain\Actions\CreatesOwner')
    ->toOnlyBeUsedIn(['App\Domain\Actions\Actions', 'App\Domain\Company\Actions\CreateCompany']);

arch('žádné ladicí funkce v kódu')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

test('zápis do firemních tabulek otevírá jen Actions::run', function () {
    $povoleno = [
        realpath(__DIR__.'/../../app/Domain/Actions/Internal/WriteGuard.php'),
        realpath(__DIR__.'/../../app/Support/Tenancy/CompanyTable.php'),
        realpath(__DIR__.'/../../app/Support/Tenancy/UserTable.php'),
        realpath(__DIR__.'/../../app/Support/Tenancy/Internal/RowPolicies.php'),
        realpath(__DIR__.'/../../app/Support/Tenancy/Internal/DeleteGuardFunctions.php'),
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

test('akce mají jen veřejné vlastnosti (vstup se celý zapíše a porovná)', function () {
    $soubory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../app', FilesystemIterator::SKIP_DOTS));
    $porusuje = [];

    foreach ($soubory as $soubor) {
        if ($soubor->getExtension() !== 'php') {
            continue;
        }
        $trida = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr((string) $soubor->getRealPath(), strlen((string) realpath(__DIR__.'/../../app')) + 1));

        if (! class_exists($trida) || ! is_subclass_of($trida, Action::class)) {
            continue;
        }

        foreach ((new ReflectionClass($trida))->getProperties() as $vlastnost) {
            if (! $vlastnost->isPublic() && ! $vlastnost->isStatic()) {
                $porusuje[] = $trida.'::$'.$vlastnost->getName();
            }
        }
    }

    expect($porusuje)->toBe([]);
});
