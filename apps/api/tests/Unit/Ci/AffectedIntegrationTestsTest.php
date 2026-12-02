<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\ImportGraph;

/*
 * Výběr testů Integration na PR podle změněných souborů (#834): testy, které změněný kód používají přes libovolně
 * dlouhou cestu odkazů. Service provider závislost nepřenáší; routy, migrace, konfigurace, překlady a data se
 * přiřadí podle adres, tabulek, klíčů a jmen souborů, na které kód odkazuje.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/affected-'.bin2hex(random_bytes(8));
    $files = [
        'app/Domain/Rooms/Room.php' => '<?php namespace App\Domain\Rooms; final class Room {}',
        'app/Domain/Rooms/Opener.php' => '<?php namespace App\Domain\Rooms; final class Opener { public Room $room; }',
        'app/Domain/Files/Upload.php' => '<?php namespace App\Domain\Files; use App\Domain\Rooms\Opener; final class Upload { public Opener $o; }',
        'app/Domain/Calendar/Day.php' => '<?php namespace App\Domain\Calendar; final class Day { public const string TAG = "day"; }',
        'app/Domain/Calendar/Week.php' => '<?php namespace App\Domain\Calendar; use App\Domain\Calendar\Day; final class Week { public string $tag = Day::TAG; }',
        'app/Domain/Calendar/CalendarServiceProvider.php' => '<?php namespace App\Domain\Calendar; use App\Domain\Rooms\Room; final class CalendarServiceProvider { public function register(): void { $this->app->tag([Day::class, Room::class], "x"); } }',
        'app/Domain/Calendar/Uses/ProviderTag.php' => '<?php namespace App\Domain\Calendar\Uses; use App\Domain\Calendar\CalendarServiceProvider; final class ProviderTag { public $t = CalendarServiceProvider::class; }',
        'app/Domain/Assistant/Modes/Customer/CustomerMode.php' => '<?php namespace App\Domain\Assistant\Modes\Customer; final class CustomerMode {}',
        'app/Domain/Assistant/Modes/Customer/instructions.md' => 'Pokyny.',
        'app/Domain/Costs/CostLedger.php' => '<?php namespace App\Domain\Costs; final class CostLedger { public function a() { return DB::table("costs")->get(); } }',
        'app/Domain/Push/Pusher.php' => '<?php namespace App\Domain\Push; final class Pusher { public function a() { return config("push.key"); } }',
        'app/Domain/Documents/Renderer.php' => '<?php namespace App\Domain\Documents; final class Renderer { public function a() { return resource_path("typst"); } }',
        'app/Http/Controllers/Rooms/RoomController.php' => '<?php namespace App\Http\Controllers\Rooms; final class RoomController {}',
        'routes/api.php' => "<?php use App\\Http\\Controllers\\Rooms\\RoomController;\nRoute::get('/companies/{company}/rooms/{room}', [RoomController::class, 'show']);",
        'tests/Support/Rooms.php' => '<?php namespace Tests\Support; use App\Domain\Rooms\Room; final class Rooms { public Room $r; }',
        'tests/Support/Unused.php' => '<?php namespace Tests\Support; final class Unused {}',
        'tests/Integration/Rooms/RoomTest.php' => '<?php it("a", fn () => $this->getJson("/api/companies/{$c}/rooms/{$r}"));',
        'tests/Integration/Other/ViaSupportTest.php' => '<?php use Tests\Support\Rooms; it("b", fn () => Rooms::class);',
        'tests/Integration/Other/ViaUploadTest.php' => '<?php use App\Domain\Files\Upload; it("c", fn () => Upload::class);',
        'tests/Integration/Other/WeekTest.php' => '<?php use App\Domain\Calendar\Week; it("w", fn () => Week::class);',
        'tests/Integration/Other/ProviderTagTest.php' => '<?php use App\Domain\Calendar\Uses\ProviderTag; it("p", fn () => ProviderTag::class);',
        'tests/Integration/Other/CustomerModeTest.php' => '<?php use App\Domain\Assistant\Modes\Customer\CustomerMode; it("m", fn () => CustomerMode::class);',
        'tests/Integration/Other/CostLedgerTest.php' => '<?php use App\Domain\Costs\CostLedger; it("l", fn () => CostLedger::class);',
        'tests/Integration/Other/PusherTest.php' => '<?php use App\Domain\Push\Pusher; it("u", fn () => Pusher::class);',
        'tests/Integration/Other/PdfTest.php' => '<?php use App\Domain\Documents\Renderer; it("r", fn () => Renderer::class);',
        'tests/Integration/Other/FixtureTest.php' => '<?php it("f", fn () => file_get_contents("Printing/printed.json"));',
        'tests/Integration/Evals/CaseTest.php' => '<?php it("d", fn () => 1);',
    ];
    foreach ($files as $path => $code) {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
        (new Filesystem)->put($this->root.'/'.$path, $code);
    }
    $this->selection = new AffectedIntegrationTests(ImportGraph::scan($this->root));
    $this->changed = fn (string $path, string $lines) => $this->selection->for([$path], [$path => $lines]);
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->root));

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

it('service provider závislost nepřenáší: změna registrované třídy nepustí uživatele provideru', function () {
    expect($this->selection->for(['apps/api/app/Domain/Calendar/Day.php']))->not->toContain('tests/Integration/Other/ProviderTagTest.php')
        ->and($this->selection->for(['apps/api/app/Domain/Rooms/Room.php']))->not->toContain('tests/Integration/Other/ProviderTagTest.php');
});

it('změna provideru pustí uživatele tříd ze změněných řádků, bez řádků celou sadu', function () {
    $provider = 'apps/api/app/Domain/Calendar/CalendarServiceProvider.php';

    expect(($this->changed)($provider, '        $this->app->tag([Day::class], "x");'))->toBe(['tests/Integration/Other/WeekTest.php'])
        ->and(($this->changed)($provider, '// komentář'))->toBe([])
        ->and($this->selection->for([$provider]))->toBeNull();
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

it('konfigurace a překlady pustí kód, který čte jejich klíče; soubor frameworku celou sadu', function () {
    expect(($this->changed)('apps/api/config/push.php', "'key' => 1,"))->toBe(['tests/Integration/Other/PusherTest.php'])
        ->and(($this->changed)('apps/api/config/database.php', "'host' => 1,"))->toBeNull()
        ->and(($this->changed)('apps/api/lang/cs/validation.php', "'required' => 'x',"))->toBeNull();
});

it('data mimo kód pustí kód, který jmenuje soubor nebo jeho složku', function () {
    expect($this->selection->for(['apps/api/resources/typst/document/main.typ']))->toBe(['tests/Integration/Other/PdfTest.php'])
        ->and($this->selection->for(['apps/api/tests/Fixtures/Printing/printed.json']))->toBe(['tests/Integration/Other/FixtureTest.php'])
        ->and($this->selection->for(['apps/api/tests/Fixtures/a.json']))->toBeNull();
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
