<?php

use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\ImportGraph;
use Tests\Support\Ci\Testing\FixtureTree;

/*
 * Výběr testů Integration na PR podle změněných souborů (#834): testy, které změněný kód používají přes libovolně
 * dlouhou cestu odkazů. Routy, migrace, konfigurace, překlady a data se přiřadí podle adres, tabulek, klíčů a jmen
 * souborů, na které kód odkazuje. Registrace v providerech a vstupní body volané textem: AffectedIntegrationTestsWiringTest.
 */

beforeEach(function () {
    $this->tree = FixtureTree::write([
        'app/Domain/Rooms/Room.php' => '<?php namespace App\Domain\Rooms; final class Room {}',
        'app/Domain/Rooms/Opener.php' => '<?php namespace App\Domain\Rooms; final class Opener { public Room $room; }',
        'app/Domain/Files/Upload.php' => '<?php namespace App\Domain\Files; use App\Domain\Rooms\Opener; final class Upload { public Opener $o; }',
        'app/Domain/Calendar/Day.php' => '<?php namespace App\Domain\Calendar; final class Day { public const string TAG = "day"; }',
        'app/Domain/Calendar/Week.php' => '<?php namespace App\Domain\Calendar; use App\Domain\Calendar\Day; final class Week { public string $tag = Day::TAG; }',
        'app/Domain/Calendar/CalendarServiceProvider.php' => '<?php namespace App\Domain\Calendar; final class CalendarServiceProvider { public function register(): void { $this->app->tag([Day::class], "x"); $this->app->singleton(Week::class, fn ($app) => new Week($app->tagged("x"))); } }',
        'app/Domain/Assistant/Modes/Customer/CustomerMode.php' => '<?php namespace App\Domain\Assistant\Modes\Customer; final class CustomerMode {}',
        'app/Domain/Assistant/Modes/Customer/instructions.md' => 'Pokyny.',
        'app/Domain/Costs/CostLedger.php' => '<?php namespace App\Domain\Costs; final class CostLedger { public function a() { return DB::table("costs")->get(); } }',
        'app/Domain/Push/Pusher.php' => '<?php namespace App\Domain\Push; final class Pusher { public function a() { return config("push.key"); } }',
        'app/Domain/Documents/Renderer.php' => '<?php namespace App\Domain\Documents; final class Renderer { public function a() { return resource_path("typst"); } }',
        'app/Domain/Documents/Drafts.php' => '<?php namespace App\Domain\Documents; final class Drafts { public function a() { return [resource_path("document-typst"), config("database.default")]; } }',
        'app/Http/Controllers/Portal/PortalController.php' => '<?php namespace App\Http\Controllers\Portal; final class PortalController { public function a() { return view("portal.page"); } }',
        'app/Http/Controllers/Rooms/RoomController.php' => '<?php namespace App\Http\Controllers\Rooms; final class RoomController {}',
        'routes/api.php' => "<?php use App\\Http\\Controllers\\Rooms\\RoomController;\nRoute::get('/companies/{company}/rooms/{room}', [RoomController::class, 'show']);",
        'tests/Support/Rooms.php' => '<?php namespace Tests\Support; use App\Domain\Rooms\Room; final class Rooms { public Room $r; }',
        'tests/Support/Unused.php' => '<?php namespace Tests\Support; final class Unused {}',
        'tests/Integration/Rooms/RoomTest.php' => '<?php it("a", fn () => $this->getJson("/api/companies/{$c}/rooms/{$r}"));',
        'tests/Integration/Other/ViaSupportTest.php' => '<?php use Tests\Support\Rooms; it("b", fn () => Rooms::class);',
        'tests/Integration/Other/ViaUploadTest.php' => '<?php use App\Domain\Files\Upload; it("c", fn () => Upload::class);',
        'tests/Integration/Other/WeekTest.php' => '<?php use App\Domain\Calendar\Week; it("w", fn () => Week::class);',
        'tests/Integration/Other/CustomerModeTest.php' => '<?php use App\Domain\Assistant\Modes\Customer\CustomerMode; it("m", fn () => CustomerMode::class);',
        'tests/Integration/Other/CostLedgerTest.php' => '<?php use App\Domain\Costs\CostLedger; it("l", fn () => CostLedger::class);',
        'tests/Integration/Other/PusherTest.php' => '<?php use App\Domain\Push\Pusher; it("u", fn () => Pusher::class);',
        'tests/Integration/Other/PdfTest.php' => '<?php use App\Domain\Documents\Renderer; it("r", fn () => Renderer::class);',
        'tests/Integration/Other/DraftsTest.php' => '<?php use App\Domain\Documents\Drafts; it("d", fn () => Drafts::class);',
        'tests/Integration/Other/PortalTest.php' => '<?php use App\Http\Controllers\Portal\PortalController; it("p", fn () => PortalController::class);',
        'tests/Integration/Other/FixtureTest.php' => '<?php it("f", fn () => file_get_contents("Printing/printed.json"));',
        'tests/Integration/Evals/CaseTest.php' => '<?php it("d", fn () => 1);',
    ]);
    $this->selection = new AffectedIntegrationTests(ImportGraph::scan($this->tree->root));
    $this->changed = fn (string $path, string $lines) => $this->selection->for([$path], [$path => $lines]);
});

afterEach(fn () => $this->tree->delete());

it('vybere testy, které změněný kód používají přes libovolně dlouhou cestu v aplikaci i v pomůckách testů', function () {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Room.php']))
        ->toEqualCanonicalizing(['tests/Integration/Other/ViaSupportTest.php', 'tests/Integration/Other/ViaUploadTest.php']);
});

it('test domény změněného kódu bez odkazu na něj neběží: rozhoduje použití, ne složka', function () {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Opener.php']))->toBe(['tests/Integration/Other/ViaUploadTest.php'])
        ->and($this->selection->for(['apps/api/app/Domain/Calendar/Day.php']))->toBe(['tests/Integration/Other/WeekTest.php']);
});

it('změněný test pustí sám sebe a změněná pomůcka testy, které ji používají', function () {
    expect($this->selection->for(['apps/api/tests/Integration/Other/ViaUploadTest.php']))->toBe(['tests/Integration/Other/ViaUploadTest.php'])
        ->and($this->selection->for(['apps/api/tests/Support/Rooms.php']))->toBe(['tests/Integration/Other/ViaSupportTest.php']);
});

it('změna evalů pustí testy evalů a změna mimo aplikaci ani nepoužitá pomůcka žádný', function () {
    expect($this->selection->for(['apps/api/evals/cases/a.yaml']))->toBe(['tests/Integration/Evals/CaseTest.php'])
        ->and($this->selection->for(['apps/mobile/app.tsx', 'docs/x.md']))->toBe([])
        ->and($this->selection->for(['apps/api/tests/Support/Unused.php']))->toBe([]);
});

it('změna provideru pustí uživatele tříd ze změněných řádků; kód bez jména třídy a chybějící řádky celou sadu', function () {
    $provider = 'apps/api/app/Domain/Calendar/CalendarServiceProvider.php';

    expect(($this->changed)($provider, '        $this->app->tag([Day::class], "x");'))->toBe(['tests/Integration/Other/WeekTest.php'])
        ->and(($this->changed)($provider, "// komentář\n * Day::class v dokumentaci"))->toBe([])
        ->and(($this->changed)($provider, '    public const string DAYS = "calendar.days";'))->toBeNull()
        ->and($this->selection->for([$provider]))->toBeNull();
});

it('výběr po souborech nese pravidlo a testy každého souboru, ať jde v logu CI auditovat', function () {
    expect($this->selection->byFile(['apps/api/app/Domain/Calendar/Day.php', 'apps/api/tests/Support/Unused.php', 'apps/api/config/database.php', 'apps/api/x.unknown']))->toBe([
        'apps/api/app/Domain/Calendar/Day.php' => ['rule' => 'PhpCodeChange', 'tests' => ['tests/Integration/Other/WeekTest.php']],
        'apps/api/tests/Support/Unused.php' => ['rule' => 'PhpCodeChange', 'tests' => []],
        'apps/api/config/database.php' => ['rule' => 'KeyedFileChange', 'tests' => null],
        'apps/api/x.unknown' => ['rule' => 'none', 'tests' => null],
    ]);
});

it('data vedle kódu pustí uživatele kódu ze stejné složky', function () {
    expect($this->selection->for(['apps/api/app/Domain/Assistant/Modes/Customer/instructions.md']))->toBe(['tests/Integration/Other/CustomerModeTest.php']);
});

it('seznam výjimek slepého fake pustí jen testy ze změněných řádků, bez řádků celou sadu', function () {
    $exceptions = 'apps/api/tests/blind-fake-exceptions.json';
    $lines = ChangedLines::of(implode("\n", [
        "diff --git a/{$exceptions} b/{$exceptions}",
        "--- a/{$exceptions}",
        "+++ b/{$exceptions}",
        '@@ -2,2 +1,0 @@',
        '-    "tests/Integration/Other/WeekTest.php": "Fake posílá id mimo prompt. TODO(#1)",',
        '-    "tests/Integration/Gone/RemovedTest.php": "Fake posílá id mimo prompt. TODO(#1)",',
    ]));

    expect($lines)->toBe([$exceptions => "    \"tests/Integration/Other/WeekTest.php\": \"Fake posílá id mimo prompt. TODO(#1)\",\n    \"tests/Integration/Gone/RemovedTest.php\": \"Fake posílá id mimo prompt. TODO(#1)\","])
        ->and($this->selection->for([$exceptions], $lines))->toBe(['tests/Integration/Other/WeekTest.php'])
        ->and($this->selection->for([$exceptions]))->toBeNull();
});

it('kontroler pustí testy, které volají jeho adresu z rout, i když ho neimportují', function () {
    expect($this->selection->for(['apps/api/app/Http/Controllers/Rooms/RoomController.php']))->toBe(['tests/Integration/Rooms/RoomTest.php']);
});

it('routy: kontroler a adresa ze změněného řádku; řádek bez obojího celou sadu, komentář nic', function () {
    $routes = 'apps/api/routes/api.php';

    expect(($this->changed)($routes, "Route::get('/companies/{company}/rooms/{room}', [RoomController::class, 'show']);"))->toBe(['tests/Integration/Rooms/RoomTest.php'])
        ->and(($this->changed)($routes, "Route::middleware('user')->group(function () {"))->toBeNull()
        ->and(($this->changed)($routes, '// Poznámka k routám.'))->toBe([]);
});

it('migrace pustí kód tabulky: řetězec s jejím jménem i model s výchozí tabulkou; bez tabulky celou sadu, komentář nic', function () {
    $migration = 'apps/api/database/migrations/2027_01_01_000000_x.php';

    expect(($this->changed)($migration, "        Schema::table('costs', function (Blueprint \$table) {"))->toBe(['tests/Integration/Other/CostLedgerTest.php'])
        ->and(($this->changed)($migration, 'create table if not exists public.rooms (id uuid primary key);'))
        ->toEqualCanonicalizing(['tests/Integration/Other/ViaSupportTest.php', 'tests/Integration/Other/ViaUploadTest.php', 'tests/Integration/Rooms/RoomTest.php'])
        ->and(($this->changed)($migration, 'create or replace function x() returns void as $$ $$;'))->toBeNull()
        ->and(($this->changed)($migration, " * Poznámka k tabulce costs.\n// costs"))->toBe([]);
});

it('konfigurace a překlady pustí kód, který čte jejich klíče; konfigurace frameworku celou sadu, i když klíč někdo čte', function () {
    expect(($this->changed)('apps/api/config/push.php', "'key' => 1,"))->toBe(['tests/Integration/Other/PusherTest.php'])
        ->and(($this->changed)('apps/api/config/database.php', "'host' => 1,"))->toBeNull()
        ->and(($this->changed)('apps/api/config/auth.php', "'guards' => [],"))->toBeNull()
        ->and(($this->changed)('apps/api/lang/cs/validation.php', "'required' => 'x',"))->toBeNull();
});

it('data mimo kód pustí kód, který jmenuje soubor nebo jeho složku celým kusem cesty', function () {
    expect($this->selection->for(['apps/api/resources/typst/document/main.typ']))->toBe(['tests/Integration/Other/PdfTest.php'])
        ->and($this->selection->for(['apps/api/tests/Fixtures/Printing/printed.json']))->toBe(['tests/Integration/Other/FixtureTest.php'])
        ->and($this->selection->for(['apps/api/tests/Fixtures/a.json']))->toBeNull();
});

it('pohled Blade pustí kód, který jmenuje jeho pohled nebo pohled z jeho složky', function () {
    expect($this->selection->for(['apps/api/resources/views/portal/page.blade.php']))->toBe(['tests/Integration/Other/PortalTest.php'])
        ->and($this->selection->for(['apps/api/resources/views/portal/parts/head.blade.php']))->toBeNull()
        ->and($this->selection->for(['apps/api/resources/views/portal/footer.blade.php']))->toBe(['tests/Integration/Other/PortalTest.php'])
        ->and($this->selection->for(['apps/api/resources/views/mail.blade.php']))->toBeNull();
});

it('změněné řádky z diffu: nový i smazaný soubor, hlavičky hunků a značky se nepočítají', function () {
    $diff = implode("\n", [
        'diff --git a/apps/api/a.php b/apps/api/a.php',
        'new file mode 100644',
        '--- /dev/null',
        '+++ b/apps/api/a.php',
        '@@ -0,0 +1,2 @@',
        '+<?php',
        '+final class A {}',
        'diff --git a/apps/api/b.php b/apps/api/b.php',
        'deleted file mode 100644',
        '--- a/apps/api/b.php',
        '+++ /dev/null',
        '@@ -1 +0,0 @@',
        '-final class B {}',
    ]);

    expect(ChangedLines::of($diff))->toBe(['apps/api/a.php' => "<?php\nfinal class A {}", 'apps/api/b.php' => 'final class B {}']);
});

it('řádek hunku, který po značce začíná jako hlavička (odebraný komentář SQL), je změněný řádek', function () {
    $diff = implode("\n", [
        'diff --git a/apps/api/m.php b/apps/api/m.php',
        'index 1111111..2222222 100644',
        '--- a/apps/api/m.php',
        '+++ b/apps/api/m.php',
        '@@ -3,2 +3,1 @@',
        '--- create table costs',
        '+++ přidaný řádek',
    ]);

    expect(ChangedLines::of($diff))->toBe(['apps/api/m.php' => "-- create table costs\n++ přidaný řádek"]);
});

it('kód změněných řádků: atribut #[…] je kód, komentáře ne', function () {
    expect(ChangedLines::code("#[Override]\n# komentář\n// komentář\n * doc\n\$a = 1;"))->toBe("#[Override]\n\$a = 1;");
});

it('základ testů a prostředí spustí celou sadu', function (string $path) {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Room.php', $path]))->toBeNull();
})->with([
    'apps/api/bootstrap/providers.php',
    'apps/api/composer.lock',
    'apps/api/phpunit.xml',
    'apps/api/app/Providers/AppServiceProvider.php',
    'apps/api/app/Http/Middleware/Foo.php',
    'apps/api/tests/Pest.php',
    'apps/api/tests/TestCase.php',
    '.github/workflows/ci.yml',
    'docker/postgres/roles.sql',
    'docker-compose.yml',
]);
