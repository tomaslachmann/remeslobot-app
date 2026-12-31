<?php

use App\Domain\Actions\Action;
use App\Domain\Evals\Kinds\Turn\Background\OutboundDelivery;
use App\Domain\Evals\Kinds\Turn\Fixtures\History\HistoryFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Invoices\InvoicesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Member\MemberFixture;
use App\Domain\Users\SignIn\SignIn;
use App\Domain\Users\SignIn\VerifiedIdentity;
use App\Support\Time\DatabaseClock;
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

// Podpis bez člověka (#137) smí vzniknout jen v seedu vymyšlených dat.
arch('podpis seedu používají jen seedy evalů a ukázková firma')
    ->expect('App\Domain\Evals\Signing\SeedSigner')
    ->toOnlyBeUsedIn(['App\Domain\Evals\Kinds\Turn\Fixtures', 'App\Domain\Demo\DemoPrices']);

arch('žádné ladicí funkce v kódu')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

test('zápis do firemních tabulek otevírá jen Actions::run', function () {
    $allowed = [
        'app/Domain/Actions/Internal/WriteGuard.php',
        'app/Support/Tenancy/CompanyTable.php',
        'app/Support/Tenancy/Internal/DeleteGuardFunctions.php',
        'app/Support/Tenancy/Internal/RowPolicies.php',
        'app/Support/Tenancy/UserTable.php',
    ];
    $using = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'app.in_action')));

    expect(array_values(array_diff($using, $allowed)))->toBe([]);
});

test('ověřenou identitu pro zápis označuje jen přihlášení', function () {
    $allowed = ['app/Domain/Users/SignIn/VerifiedIdentity.php', 'app/Support/Tenancy/UserTable.php'];
    $using = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'app.verified_identity')));

    expect(array_values(array_diff($using, $allowed)))->toBe([]);
});

// Zastavené hodiny databáze (`app.clock`, #756 A5) jsou jen pro simulovaný čas (testy, běh evalů): v provozu
// by `created_at` zpráv přestal růst a kurzor tahu by se o pořadí místnosti nemohl opřít.
test('hodiny databáze zastavuje jen DatabaseClock', function () {
    $using = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'app.clock')));

    expect($using)->toBe(['app/Support/Time/DatabaseClock.php']);
});

arch('DatabaseClock používá jen doručení zpráv, historie a poslané faktury v evalu a testy')
    ->expect(DatabaseClock::class)
    ->toOnlyBeUsedIn([OutboundDelivery::class, HistoryFixture::class, InvoicesFixture::class, 'Tests']);

// Příznak nastavuje jen VerifiedIdentity; používá ji přihlášení a seed řemeslníka eval sady (#219),
// který běží jen nad databází evalu (pojistka v TurnWorlds). Kontrola podle tříd, ne podle textu
// volání, aby ji neobešel alias ani jiný zápis.
arch('VerifiedIdentity používá jen přihlášení a seed řemeslníka eval sady')
    ->expect(VerifiedIdentity::class)
    ->toOnlyBeUsedIn([SignIn::class, MemberFixture::class, 'Tests']);

test('do user_identities zapisují jen registrace a doplnění identity', function () {
    $allowed = ['app/Domain/Users/Actions/RegisterUser.php', 'app/Domain/Users/Actions/AddVerifiedIdentity.php'];
    $writers = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, "table('user_identities')->insert")));

    expect(array_values(array_diff($writers, $allowed)))->toBe([])->and($writers)->not->toBe([]);
});

test('akce mají jen veřejné vlastnosti (vstup se celý zapíše a porovná)', function () {
    $violating = [];

    foreach (PhpFiles::classesUnder('app') as $class) {
        if (! class_exists($class) || ! is_subclass_of($class, Action::class)) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            if (! $property->isPublic() && ! $property->isStatic()) {
                $violating[] = $class.'::$'.$property->getName();
            }
        }
    }

    expect($violating)->toBe([]);
});
