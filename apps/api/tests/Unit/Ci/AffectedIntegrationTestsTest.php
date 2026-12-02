<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\ImportGraph;

/*
 * Výběr testů Integration na PR podle změněných souborů (#834): testy, které změněný kód používají přes libovolně
 * dlouhou cestu odkazů. Service provider závislost nepřenáší, jeho změnu přiřadí změněné řádky.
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
        'app/Http/Controllers/Rooms/RoomController.php' => '<?php namespace App\Http\Controllers\Rooms; final class RoomController {}',
        'tests/Support/Rooms.php' => '<?php namespace Tests\Support; use App\Domain\Rooms\Room; final class Rooms { public Room $r; }',
        'tests/Support/Unused.php' => '<?php namespace Tests\Support; final class Unused {}',
        'tests/Integration/Rooms/RoomTest.php' => '<?php it("a", fn () => 1);',
        'tests/Integration/Other/ViaSupportTest.php' => '<?php use Tests\Support\Rooms; it("b", fn () => Rooms::class);',
        'tests/Integration/Other/ViaUploadTest.php' => '<?php use App\Domain\Files\Upload; it("c", fn () => Upload::class);',
        'tests/Integration/Other/WeekTest.php' => '<?php use App\Domain\Calendar\Week; it("w", fn () => Week::class);',
        'tests/Integration/Other/ProviderTagTest.php' => '<?php use App\Domain\Calendar\Uses\ProviderTag; it("p", fn () => ProviderTag::class);',
        'tests/Integration/Other/CustomerModeTest.php' => '<?php use App\Domain\Assistant\Modes\Customer\CustomerMode; it("m", fn () => CustomerMode::class);',
        'tests/Integration/Evals/CaseTest.php' => '<?php it("d", fn () => 1);',
    ];
    foreach ($files as $path => $code) {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
        (new Filesystem)->put($this->root.'/'.$path, $code);
    }
    $this->selection = new AffectedIntegrationTests(ImportGraph::scan($this->root));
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

    expect($this->selection->for([$provider], [$provider => '        $this->app->tag([Day::class], "x");']))->toBe(['tests/Integration/Other/WeekTest.php'])
        ->and($this->selection->for([$provider], [$provider => '// komentář']))->toBe([])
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

it('vrstva HTTP pustí testy své domény i uživatele kódu', function () {
    expect($this->selection->for(['apps/api/app/Http/Controllers/Rooms/RoomController.php']))->toBe(['tests/Integration/Rooms/RoomTest.php']);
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

it('co nejde přiřadit, spustí celou sadu', function (string $path) {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Room.php', $path]))->toBeNull();
})->with([
    'apps/api/database/migrations/x.php',
    'apps/api/config/app.php',
    'apps/api/bootstrap/providers.php',
    'apps/api/routes/api.php',
    'apps/api/composer.lock',
    'apps/api/phpunit.xml',
    'apps/api/app/Providers/AppServiceProvider.php',
    'apps/api/app/Http/Middleware/Foo.php',
    'apps/api/tests/Pest.php',
    'apps/api/tests/TestCase.php',
    'apps/api/tests/Fixtures/a.json',
    '.github/workflows/ci.yml',
    'docker/postgres/roles.sql',
    'docker-compose.yml',
]);
