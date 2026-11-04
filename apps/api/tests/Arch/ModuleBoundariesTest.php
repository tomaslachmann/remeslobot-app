<?php

use App\Domain\Actions\Action;
use App\Domain\Evals\Kinds\Turn\Fixtures\Member\MemberFixture;
use App\Domain\Users\SignIn\SignIn;
use App\Domain\Users\SignIn\VerifiedIdentity;
use Tests\Support\Arch\PhpFiles;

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

// Bez vlastníka smí běžet jen akce, která ho zakládá: založení firmy a registrace uživatele (#13).
arch('vlastníka zakládá jen založení firmy a registrace uživatele')
    ->expect('App\Domain\Actions\CreatesOwner')
    ->toOnlyBeUsedIn(['App\Domain\Actions\Actions', 'App\Domain\Company\Actions\CreateCompany', 'App\Domain\Users\Actions\RegisterUser']);

arch('žádné ladicí funkce v kódu')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

test('zápis do firemních tabulek otevírá jen Actions::run', function () {
    $povoleno = [
        'app/Domain/Actions/Internal/WriteGuard.php',
        'app/Support/Tenancy/CompanyTable.php',
        'app/Support/Tenancy/Internal/DeleteGuardFunctions.php',
        'app/Support/Tenancy/Internal/RowPolicies.php',
        'app/Support/Tenancy/UserTable.php',
    ];
    $pouzivaji = array_keys(array_filter(PhpFiles::under('app'), fn (string $kod) => str_contains($kod, 'app.in_action')));

    expect(array_values(array_diff($pouzivaji, $povoleno)))->toBe([]);
});

test('ověřenou identitu pro zápis označuje jen přihlášení', function () {
    $povoleno = ['app/Domain/Users/SignIn/VerifiedIdentity.php', 'app/Support/Tenancy/UserTable.php'];
    $pouzivaji = array_keys(array_filter(PhpFiles::under('app'), fn (string $kod) => str_contains($kod, 'app.verified_identity')));

    expect(array_values(array_diff($pouzivaji, $povoleno)))->toBe([]);
});

// Příznak nastavuje jen VerifiedIdentity; používá ji přihlášení a seed řemeslníka eval sady (#219),
// který běží jen nad databází evalu (pojistka v TurnWorlds). Kontrola podle tříd, ne podle textu
// volání, aby ji neobešel alias ani jiný zápis.
arch('VerifiedIdentity používá jen přihlášení a seed řemeslníka eval sady')
    ->expect(VerifiedIdentity::class)
    ->toOnlyBeUsedIn([SignIn::class, MemberFixture::class, 'Tests']);

test('do user_identities zapisují jen registrace a doplnění identity', function () {
    $povoleno = ['app/Domain/Users/Actions/RegisterUser.php', 'app/Domain/Users/Actions/AddVerifiedIdentity.php'];
    $zapisuji = array_keys(array_filter(PhpFiles::under('app'), fn (string $kod) => str_contains($kod, "table('user_identities')->insert")));

    expect(array_values(array_diff($zapisuji, $povoleno)))->toBe([])->and($zapisuji)->not->toBe([]);
});

test('akce mají jen veřejné vlastnosti (vstup se celý zapíše a porovná)', function () {
    $porusuje = [];

    foreach (PhpFiles::classesUnder('app') as $trida) {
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
