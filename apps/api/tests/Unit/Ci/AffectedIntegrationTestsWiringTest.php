<?php

use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\Testing\FixtureTree;

/*
 * Závislosti, které nejsou odkazem z testu (review #1724): registrace v service providerech (vazba rozhraní na
 * implementaci, alias, tag a registr, který klíč čte), vstupní body volané textem (kontroler a middleware adresou,
 * příkaz jménem, i z pomůcky testů), základ všech testů (migrace, `bootstrap/app.php`) a test, který prochází všechny
 * soubory aplikace.
 */

beforeEach(function () {
    $this->tree = FixtureTree::write([
        'app/Domain/Costs/SpendWatch.php' => '<?php namespace App\Domain\Costs; interface SpendWatch {}',
        'app/Domain/Costs/CompanySpendWatch.php' => '<?php namespace App\Domain\Costs; final class CompanySpendWatch implements SpendWatch {}',
        'app/Domain/Costs/Rates.php' => '<?php namespace App\Domain\Costs; interface Rates {}',
        'app/Domain/Costs/CachedRates.php' => '<?php namespace App\Domain\Costs; final class CachedRates implements Rates {}',
        'app/Domain/Costs/PingListener.php' => '<?php namespace App\Domain\Costs; final class PingListener {}',
        'app/Domain/Costs/CostsServiceProvider.php' => <<<'PHP'
            <?php
            namespace App\Domain\Costs;
            use App\Domain\Costs\Kinds\EntryKind;
            use App\Domain\Costs\Kinds\Absence\AbsenceKind;
            use App\Domain\Costs\Modes\Modes;
            use App\Domain\Costs\Modes\Night\NightMode;
            final class CostsServiceProvider
            {
                public const string MODES = 'costs.modes';

                public function register(): void
                {
                    $this->app->bind(SpendWatch::class, fn () => new CompanySpendWatch);
                    $this->app->alias(CachedRates::class, Rates::class);
                    $this->app->tag([NightMode::class], self::MODES);
                    Modes::bind($this->app, self::MODES);
                    $this->app->tag([AbsenceKind::class], EntryKind::TAG);
                    Event::listen('ping', PingListener::class);
                }
            }
            PHP,
        'app/Domain/Costs/Modes/Modes.php' => '<?php namespace App\Domain\Costs\Modes; final class Modes {}',
        'app/Domain/Costs/Modes/Night/NightMode.php' => '<?php namespace App\Domain\Costs\Modes\Night; final class NightMode {}',
        'app/Domain/Costs/Kinds/EntryKind.php' => '<?php namespace App\Domain\Costs\Kinds; interface EntryKind { public const string TAG = "costs.kinds"; }',
        'app/Domain/Costs/Kinds/Absence/AbsenceKind.php' => '<?php namespace App\Domain\Costs\Kinds\Absence; use App\Domain\Costs\Kinds\EntryKind; final class AbsenceKind implements EntryKind {}',
        'app/Domain/Costs/CancelEntry.php' => '<?php namespace App\Domain\Costs; use App\Domain\Costs\Kinds\EntryKind; final class CancelEntry { public function a() { return app()->tagged(EntryKind::TAG); } }',
        'tests/Integration/Costs/CancelEntryTest.php' => '<?php use App\Domain\Costs\CancelEntry; it("c", fn () => CancelEntry::class);',
        'app/Domain/Costs/PruneCommand.php' => '<?php namespace App\Domain\Costs; final class PruneCommand { protected $signature = "costs:prune {--days=}"; }',
        'app/Http/Controllers/Auth/SignInController.php' => '<?php namespace App\Http\Controllers\Auth; final class SignInController {}',
        'app/Http/Idempotency/Store.php' => '<?php namespace App\Http\Idempotency; final class Store {}',
        'app/Http/Middleware/Idempotent.php' => '<?php namespace App\Http\Middleware; use App\Http\Idempotency\Store; final class Idempotent { public Store $s; }',
        'app/Http/Responses/Rejected.php' => '<?php namespace App\Http\Responses; final class Rejected {}',
        'app/Support/Tenancy/CompanyTable.php' => '<?php namespace App\Support\Tenancy; use App\Support\Tenancy\Internal\RowPolicies; final class CompanyTable { public RowPolicies $p; }',
        'app/Support/Tenancy/Internal/RowPolicies.php' => '<?php namespace App\Support\Tenancy\Internal; final class RowPolicies {}',
        'bootstrap/app.php' => '<?php use App\Http\Responses\Rejected; return Rejected::class;',
        'database/migrations/2026_01_01_000000_costs.php' => '<?php use App\Support\Tenancy\CompanyTable; return new class { public function up() { CompanyTable::create("costs"); } };',
        'routes/api.php' => "<?php use App\\Http\\Controllers\\Auth\\SignInController;\nRoute::post('/auth/{method}', SignInController::class);",
        'tests/Support/SignIns.php' => '<?php namespace Tests\Support; final class SignIns { public static function phone() { return test()->postJson("/api/auth/phone"); } }',
        'tests/Support/Rooms/MoveMessages.php' => '<?php namespace Tests\Support\Rooms; final class MoveMessages {}',
        'tests/Integration/Costs/SpendWatchTest.php' => '<?php use App\Domain\Costs\SpendWatch; it("s", fn () => SpendWatch::class);',
        'tests/Integration/Costs/RatesTest.php' => '<?php use App\Domain\Costs\Rates; it("r", fn () => Rates::class);',
        'tests/Integration/Costs/ModesTest.php' => '<?php use App\Domain\Costs\Modes\Modes; it("m", fn () => Modes::class);',
        'tests/Integration/Costs/PruneTest.php' => '<?php it("p", fn () => $this->artisan("costs:prune --days=1"));',
        'tests/Integration/Users/SignInTest.php' => '<?php use Tests\Support\SignIns; it("i", fn () => SignIns::phone());',
        'tests/Integration/Rooms/LockTest.php' => '<?php it("l", fn () => exec("php -r \'new Tests\\\\Support\\\\Rooms\\\\MoveMessages;\'"));',
    ]);
    $this->selection = fn () => new AffectedIntegrationTests(ImportGraph::scan($this->tree->root));
    $this->for = fn (string $path) => ($this->selection)()->for(['apps/api/'.$path]);
});

afterEach(fn () => $this->tree->delete());

it('implementace vázaná na rozhraní pustí testy rozhraní (bind i alias)', function () {
    expect(($this->for)('app/Domain/Costs/CompanySpendWatch.php'))->toBe(['tests/Integration/Costs/SpendWatchTest.php'])
        ->and(($this->for)('app/Domain/Costs/CachedRates.php'))->toBe(['tests/Integration/Costs/RatesTest.php']);
});

it('třída v tagu pustí testy registru, který klíč tagu čte', function () {
    expect(($this->for)('app/Domain/Costs/Modes/Night/NightMode.php'))->toBe(['tests/Integration/Costs/ModesTest.php']);
});

it('třída v tagu pustí testy kódu, který klíč čte mimo provider; třída v klíči tagu tagovaná není', function () {
    expect(($this->for)('app/Domain/Costs/Kinds/Absence/AbsenceKind.php'))->toBe(['tests/Integration/Costs/CancelEntryTest.php'])
        ->and(($this->for)('app/Domain/Costs/Kinds/EntryKind.php'))->toBe(['tests/Integration/Costs/CancelEntryTest.php']);
});

it('třída, kterou provider jmenuje bez vazby i tagu (posluchač), pustí celou sadu', function () {
    expect(($this->for)('app/Domain/Costs/PingListener.php'))->toBeNull();
});

it('příkaz konzole pustí testy, které ho volají jménem', function () {
    expect(($this->for)('app/Domain/Costs/PruneCommand.php'))->toBe(['tests/Integration/Costs/PruneTest.php']);
});

it('kontroler pustí testy, které volají jeho adresu přes pomůcku testů', function () {
    expect(($this->for)('app/Http/Controllers/Auth/SignInController.php'))->toBe(['tests/Integration/Users/SignInTest.php'])
        ->and(($this->selection)()->for(['apps/api/routes/api.php'], ['apps/api/routes/api.php' => "Route::post('/auth/{method}', SignInController::class);"]))
        ->toBe(['tests/Integration/Users/SignInTest.php']);
});

it('kód, který používá middleware, pustí testy, které volají nějakou adresu', function () {
    expect(($this->for)('app/Http/Idempotency/Store.php'))->toBe(['tests/Integration/Users/SignInTest.php']);
});

it('kód, který používá migrace nebo bootstrap aplikace, pustí celou sadu, i přes pomůcku schématu', function (string $path) {
    expect(($this->for)($path))->toBeNull();
})->with(['app/Http/Responses/Rejected.php', 'app/Support/Tenancy/CompanyTable.php', 'app/Support/Tenancy/Internal/RowPolicies.php']);

it('plně kvalifikované jméno třídy v řetězci (kód pro podproces) je odkaz', function () {
    expect(($this->for)('tests/Support/Rooms/MoveMessages.php'))->toBe(['tests/Integration/Rooms/LockTest.php']);
});

it('test, který prochází všechny soubory aplikace, pustí změna kteréhokoli z nich', function () {
    $this->tree->add([
        'tests/Support/Arch/PhpFiles.php' => '<?php namespace Tests\Support\Arch; final class PhpFiles {}',
        'tests/Integration/Other/TenancyGuardTest.php' => '<?php use Tests\Support\Arch\PhpFiles; it("g", fn () => PhpFiles::class);',
    ]);

    expect(($this->for)('app/Domain/Costs/Modes/Night/NightMode.php'))
        ->toEqualCanonicalizing(['tests/Integration/Costs/ModesTest.php', 'tests/Integration/Other/TenancyGuardTest.php']);
});
