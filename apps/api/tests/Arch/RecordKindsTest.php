<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\TextQuery;
use Illuminate\Database\Eloquent\Builder;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy záznamů šuplíku (#842) jsou moduly v registru a `excluded()` je jejich pevná hranice
 * (osobní údaje, finance podle role). Tabulka testů schválená zakladatelem, řádek 1: druh bez
 * `excluded()` ani značky = registr nevznikne, takže aplikace s ním nenastartuje čtení záznamů.
 */
const DRAWER_DIR = 'app/Domain/Drawer';

const DRAWER_REGISTRIES = ['Records'];

/** Testovací druh: všechno kromě `excluded()`, kterou dodá potomek. */
abstract class ArchRecordKind implements RecordKind
{
    public function name(): string
    {
        return 'arch_probe';
    }

    public function section(): string
    {
        return 'people';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema;
    }

    public function search(TextQuery $query, Actor $actor, int $limit): array
    {
        return [];
    }

    public function list(RecordQuery $query, Actor $actor): RecordPage
    {
        return new RecordPage([], 0);
    }

    public function read(RecordAddress $address, Actor $actor): ?array
    {
        return null;
    }

    public function measures(): array
    {
        return [];
    }
}

final class ArchSilentKind extends ArchRecordKind
{
    public function excluded(Builder $query, Actor $actor): Builder
    {
        // Komentář ani odřádkování z prázdné hranice hranici neudělá.
        return $query;
    }
}

final class ArchNarrowingKind extends ArchRecordKind
{
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query->where('restricted', false);
    }
}

final class ArchMarkedKind extends ArchRecordKind implements NothingToExclude
{
    public function __construct(private string $reason = 'Druh zatím nenese nic, co by šlo omezit.') {}

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return $this->reason;
    }
}

final class ArchMarkedNarrowingKind extends ArchRecordKind implements NothingToExclude
{
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query->where('restricted', false);
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Tvrdí, že nic nevyřazuje.';
    }
}

/** Skládá kód SQL jinak než přes `TextMatch` a `RecordQuery`? */
function composesSqlItself(string $code): bool
{
    return preg_match('~Raw\s*\(|\bDB\s*::|\bi?like\b|->\s*(?:getQuery|toBase|getConnection)\s*\(~i', PhpFiles::withoutComments($code)) === 1;
}

/**
 * Soubory modulů druhů: podsložky `Records`.
 *
 * @return array<string, string>
 */
function recordKindModuleFiles(): array
{
    return array_filter(
        PhpFiles::under(DRAWER_DIR.'/Records'),
        fn (string $path) => preg_match('~^'.DRAWER_DIR.'/Records/[^/]+/~', $path) === 1,
        ARRAY_FILTER_USE_KEY,
    );
}

test('druh bez excluded() ani značky NothingToExclude: registr nevznikne', function () {
    expect(fn () => new RecordKinds([new ArchSilentKind]))
        ->toThrow(LogicException::class, 'nic nevyřazuje a nemá značku');
});

test('značka bez důvodu nebo u druhu, který vyřazuje, neprojde', function () {
    expect(fn () => new RecordKinds([new ArchMarkedKind('  ')]))->toThrow(LogicException::class, 'bez důvodu')
        ->and(fn () => new RecordKinds([new ArchMarkedNarrowingKind]))->toThrow(LogicException::class, 'značku odeber');
});

test('druh, který vyřazuje, a druh se značkou a důvodem registr přijme', function () {
    expect((new RecordKinds([new ArchNarrowingKind]))->names())->toBe(['arch_probe'])
        ->and((new RecordKinds([new ArchMarkedKind]))->names())->toBe(['arch_probe']);
});

test('každý druh v modulech má vyřazování, nebo značku s důvodem', function () {
    foreach (array_keys(recordKindModuleFiles()) as $path) {
        $name = PhpFiles::classOf($path);
        if (! class_exists($name)) {
            continue;
        }
        $class = new ReflectionClass($name);

        if ($class->isInstantiable() && $class->implementsInterface(RecordKind::class)) {
            // Stejná kontrola jako při startu, jen nad třídou bez závislostí z kontejneru.
            expect((new RecordKinds([$class->newInstanceWithoutConstructor()]))->names())->toHaveCount(1);
        }
    }

    expect(true)->toBeTrue();
});

test('druh neskládá SQL z textu dotazu jinak než přes TextMatch a RecordQuery', function () {
    expect(composesSqlItself('$query->whereRaw("title like \'%{$text}%\'");'))->toBeTrue()
        ->and(composesSqlItself('$query->where("title", "ilike", $text);'))->toBeTrue()
        ->and(composesSqlItself('DB::select($sql);'))->toBeTrue()
        ->and(composesSqlItself('$query->toBase()->orderByRaw($text);'))->toBeTrue()
        ->and(composesSqlItself('// whereRaw jen v komentáři'."\n".'$text->apply($query, ["title"]); $query->where("status", $status);'))->toBeFalse();

    $violations = array_keys(array_filter(recordKindModuleFiles(), composesSqlItself(...)));

    expect($violations)->toBe([]);
});

test('jádro šuplíku nezná jména druhů a nevětví se podle druhu', function () {
    $names = RegistryModules::names(DRAWER_DIR, DRAWER_REGISTRIES);
    $branching = [];

    foreach (PhpFiles::under(DRAWER_DIR) as $path => $code) {
        if (preg_match('~^'.DRAWER_DIR.'/Records/[^/]+/~', $path) === 1) {
            continue;
        }
        $code = PhpFiles::withoutComments($code);
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z>-]+->(kind|name\(\))~', $code) === 1
            || preg_match('~->(kind|name\(\))\s*[!=]==?\s*[\'"]~', $code) === 1
            || preg_match('~instanceof\s+(?!NothingToExclude\b)~', $code) === 1) {
            $branching[] = $path;
        }
    }

    expect(RegistryModules::literalsInCore(DRAWER_DIR, DRAWER_REGISTRIES, $names))->toBe([])
        ->and($branching)->toBe([])
        // Druhy jmenuje jen provider, který je registruje.
        ->and(RegistryModules::moduleClassesInCore(DRAWER_DIR, DRAWER_REGISTRIES, [basename((string) (new ReflectionClass(DrawerServiceProvider::class))->getFileName())]))->toBe([]);
});
