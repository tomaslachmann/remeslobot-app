<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Support\Ci\AffectedIntegrationTests;
use Tests\Support\Ci\ImportGraph;

/*
 * Výběr testů Integration na PR podle změněných souborů (#834).
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/affected-'.bin2hex(random_bytes(8));
    $files = [
        'app/Domain/Rooms/Room.php' => '<?php namespace App\Domain\Rooms; final class Room {}',
        'app/Domain/Rooms/Opener.php' => '<?php namespace App\Domain\Rooms; final class Opener { public Room $room; }',
        'app/Domain/Files/Upload.php' => '<?php namespace App\Domain\Files; use App\Domain\Rooms\Opener; final class Upload { public Opener $o; }',
        'app/Domain/Calendar/Day.php' => '<?php namespace App\Domain\Calendar; final class Day {}',
        'tests/Support/Rooms.php' => '<?php namespace Tests\Support; use App\Domain\Rooms\Room; final class Rooms { public Room $r; }',
        'tests/Support/Unused.php' => '<?php namespace Tests\Support; final class Unused {}',
        'tests/Integration/Rooms/RoomTest.php' => '<?php it("a", fn () => 1);',
        'tests/Integration/Other/ViaSupportTest.php' => '<?php use Tests\Support\Rooms; it("b", fn () => Rooms::class);',
        'tests/Integration/Other/ViaUploadTest.php' => '<?php use App\Domain\Files\Upload; it("c", fn () => Upload::class);',
        'tests/Integration/Evals/CaseTest.php' => '<?php it("d", fn () => 1);',
    ];
    foreach ($files as $path => $code) {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
        (new Filesystem)->put($this->root.'/'.$path, $code);
    }
    $this->selection = new AffectedIntegrationTests(ImportGraph::scan($this->root));
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->root));

it('vybere testy, které změněný kód přímo používají, i přes sdílenou pomůcku, a testy jeho domény', function () {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Room.php']))
        ->toEqualCanonicalizing(['tests/Integration/Rooms/RoomTest.php', 'tests/Integration/Other/ViaSupportTest.php']);
});

it('uzávěru přes kód aplikace neprochází', function () {
    expect($this->selection->for(['apps/api/app/Domain/Rooms/Opener.php']))
        ->not->toContain('tests/Integration/Other/ViaUploadTest.php');
});

it('změněný test pustí sám sebe a změněná pomůcka testy, které ji používají', function () {
    expect($this->selection->for(['apps/api/tests/Integration/Other/ViaUploadTest.php']))->toBe(['tests/Integration/Other/ViaUploadTest.php'])
        ->and($this->selection->for(['apps/api/tests/Support/Rooms.php']))->toBe(['tests/Integration/Other/ViaSupportTest.php']);
});

it('změna evalů pustí testy evalů a změna mimo aplikaci žádný', function () {
    expect($this->selection->for(['apps/api/evals/cases/a.yaml']))->toBe(['tests/Integration/Evals/CaseTest.php'])
        ->and($this->selection->for(['apps/mobile/app.tsx', 'docs/x.md']))->toBe([])
        ->and($this->selection->for(['apps/api/tests/Support/Unused.php']))->toBe([]);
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
