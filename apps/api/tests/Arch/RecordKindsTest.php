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
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy záznamů šuplíku (#842) jsou moduly v registru a `excluded()` je jejich pevná hranice
 * (osobní údaje, finance podle role). Tabulka testů schválená zakladatelem, řádek 1: druh bez
 * `excluded()` ani markeru = aplikace nenastartuje.
 */
const DRAWER_DIR = 'app/Domain/Drawer';

// Přihrádky (#287) jsou druhý registr šuplíku: jejich moduly smějí znát své jméno (`people`), jádro ne.
const DRAWER_REGISTRIES = ['Records', 'Sections'];

/**
 * Testovací druh: všechno kromě `excluded()`, kterou dodá potomek.
 *
 * @implements RecordKind<Person>
 */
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

    public function source(Actor $actor): Builder
    {
        return Person::query();
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        return new RecordPage([], 0);
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return new RecordPage([], 0);
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        return null;
    }

    public function rowOf(Model $record): RecordRow
    {
        throw new LogicException('Testovací druh nic nečte.');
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

/** Dotaz nevrací jen tak, ale ani na něm nic nevolá: hranice pořád chybí. */
final class ArchDetourKind extends ArchRecordKind
{
    public function excluded(Builder $query, Actor $actor): Builder
    {
        $same = $query;

        return $same;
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
    $raw = 'Raw\s*\(|Like\s*\(|\bDB\s*::|\bExpression\b|->\s*(?:getQuery|toBase|getConnection)\s*\(';
    $operators = '\b(?:i?like|similar\s+to|regexp|rlike)\b|[\'"]\s*!?~~?\*?\s*[\'"]';

    return preg_match("#{$raw}|{$operators}#i", PhpFiles::withoutComments($code)) === 1;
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

/**
 * Čte kód záznamy druhu mimo registr? `source()` a `excluded()` druhu i `amounts()` jeho míry
 * (#922) volá jen `RecordKinds` a `search()`, `list()` a `read()` se volají jen na registru: kdo by
 * je zavolal na druhu, obešel by pevnou hranici `excluded()` (recenze #864). Registr se v kódu
 * jmenuje `kinds`; typ regex nepozná, proto je to pojistka proti opomenutí, ne důkaz.
 */
function readsRecordKindDirectly(string $code): bool
{
    $code = PhpFiles::withoutComments($code);

    if (preg_match('~->\s*(?:source|excluded|amounts)\s*\(~', $code) === 1) {
        return true;
    }
    preg_match_all('~\??->\s*(?:search|list|read)\s*\(~', $code, $calls, PREG_OFFSET_CAPTURE);

    foreach ($calls[0] as [, $offset]) {
        if (preg_match('~\bkinds\s*$~', substr($code, 0, $offset)) !== 1) {
            return true;
        }
    }

    return false;
}

/**
 * Pracuje kód se šuplíkem? Zmiňuje `Drawer\Records`, nebo si druhy bere z kontejneru tagem
 * `DrawerServiceProvider::RECORD_KINDS` (konstantou i jeho hodnotou), tedy bez typů šuplíku.
 */
function touchesRecordKinds(string $code): bool
{
    return str_contains($code, 'Drawer\\Records')
        || str_contains($code, 'RECORD_KINDS')
        || str_contains($code, DrawerServiceProvider::RECORD_KINDS);
}

/**
 * Soubory aplikace, které se šuplíkem pracují ({@see touchesRecordKinds()}), bez registru samotného.
 *
 * @return array<string, string>
 */
function recordReaderFiles(): array
{
    return array_filter(
        PhpFiles::under('app'),
        fn (string $code, string $path) => touchesRecordKinds($code) && $path !== DRAWER_DIR.'/Records/RecordKinds.php',
        ARRAY_FILTER_USE_BOTH,
    );
}

test('druh bez excluded() ani markeru NothingToExclude: registr nevznikne', function () {
    expect(fn () => new RecordKinds([new ArchSilentKind]))->toThrow(LogicException::class, 'nic nevyřazuje a nemá značku')
        ->and(fn () => new RecordKinds([new ArchDetourKind]))->toThrow(LogicException::class, 'nic nevyřazuje a nemá značku');
});

test('aplikace registr sestaví při startu, ne až při prvním čtení', function () {
    $provider = PhpFiles::withoutComments(PhpFiles::under(DRAWER_DIR)[DRAWER_DIR.'/DrawerServiceProvider.php']);

    expect($provider)->toMatch('~function\s+boot\s*\(\)~')
        ->toMatch('~->booted\s*\(~')
        ->toMatch('~->make\s*\(\s*RecordKinds::class\s*\)~');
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
            $kind = $class->newInstanceWithoutConstructor();
            expect((new RecordKinds([$kind]))->find($kind->name()))->not->toBeNull();
        }
    }

    expect(true)->toBeTrue();
});

test('druh neskládá SQL z textu dotazu jinak než přes TextMatch a RecordQuery', function (string $code) {
    expect(composesSqlItself($code))->toBeTrue();
})->with([
    'whereRaw' => ['$query->whereRaw("title like \'%{$text}%\'");'],
    'operátor ilike' => ['$query->where("title", "ilike", $text);'],
    'whereLike' => ['$query->whereLike("title", "%{$text}%");'],
    'orWhereLike' => ['$query->orWhereLike("title", $text);'],
    'DB' => ['DB::select($sql);'],
    'holý dotaz' => ['$query->toBase()->orderByRaw($text);'],
    'Expression' => ['$query->orderBy(new Expression($text));'],
    'regex operátor' => ['$query->where("title", "~*", $text);'],
    'záporný regex operátor' => ["\$query->where('title', '!~', \$text);"],
    'similar to' => ['$query->where("title", "similar to", $text);'],
]);

test('moduly druhů SQL samy neskládají', function () {
    expect(composesSqlItself('// whereRaw jen v komentáři'."\n".'$text->apply($query, ["title"]); $query->where("status", $status)->where("id", "=", $id);'))->toBeFalse()
        ->and(array_keys(array_filter(recordKindModuleFiles(), composesSqlItself(...))))->toBe([]);
});

test('čtení druhu mimo registr test pozná', function (string $code) {
    expect(readsRecordKindDirectly($code))->toBeTrue();
})->with([
    'zdroj druhu' => ['$kind->source($actor)->get();'],
    'hranice druhu' => ['$kind->excluded($query, $actor);'],
    'částky míry' => ['$kind->measures()[0]->amounts($records, $query);'],
    'hledání na druhu' => ['$this->kinds->get($name)->search($records, $text, $query);'],
    'výpis na druhu' => ['$kind->list($records, $query);'],
    'čtení na druhu z registru' => ['$this->kinds->find($address->kind)?->read($records, $address, $actor);'],
    'zalomené volání na druhu' => ["\$kind\n    ->read(\$records, \$address, \$actor);"],
]);

test('kdo si druhy bere tagem kontejneru, patří mezi hlídané soubory, i když typy šuplíku nezmíní', function (string $code) {
    expect(touchesRecordKinds($code))->toBeTrue()
        ->and(readsRecordKindDirectly($code))->toBeTrue();
})->with([
    'tag konstantou' => ['<?php use App\Domain\Drawer\DrawerServiceProvider;'."\n".'foreach (app()->tagged(DrawerServiceProvider::RECORD_KINDS) as $kind) { $kind->list($records, $query); }'],
    'tag hodnotou' => ['<?php foreach (app()->tagged(\''.DrawerServiceProvider::RECORD_KINDS.'\') as $kind) { $kind->source($actor)->get(); }'],
]);

test('druhy si tagem kontejneru bere jen provider šuplíku, všichni ostatní jdou přes registr', function () {
    $tag = '~\bRECORD_KINDS\b|'.preg_quote(DrawerServiceProvider::RECORD_KINDS, '~').'~';
    $tagged = array_filter(PhpFiles::under('app'), fn (string $code) => preg_match($tag, PhpFiles::withoutComments($code)) === 1);

    expect(touchesRecordKinds('<?php $jobs = Job::query()->get();'))->toBeFalse()
        ->and(array_keys($tagged))->toBe([DRAWER_DIR.'/DrawerServiceProvider.php']);
});

test('záznamy druhu čte jen registr: source, excluded, search, list a read druhu nikdo jiný nevolá', function () {
    $files = recordReaderFiles();

    expect(readsRecordKindDirectly('<?php // $kind->read() jen v komentáři'."\n".'$this->kinds->search($text, $this->kinds->query($name), $actor); $kinds->list($query, $actor); $this->kinds'."\n".'->read($address, $actor);'))->toBeFalse()
        // Čtecí nástroje parťáka (#843) i moduly druhů mezi hlídanými soubory jsou.
        ->and(array_keys($files))->toContain(
            'app/Domain/Assistant/Tools/SearchRecords/SearchRecordsTool.php',
            'app/Domain/Assistant/Tools/ListRecords/ListRecordsTool.php',
            'app/Domain/Assistant/Tools/GetRecord/GetRecordTool.php',
            DRAWER_DIR.'/Records/Jobs/JobsRecordKind.php',
            // Provider druhy tagem registruje a registru je předává: hlídaný je i on.
            DRAWER_DIR.'/DrawerServiceProvider.php',
        )
        ->and(array_keys(array_filter($files, readsRecordKindDirectly(...))))->toBe([]);
});

test('jádro šuplíku nezná jména druhů a nevětví se podle druhu', function () {
    $names = RegistryModules::names(DRAWER_DIR, DRAWER_REGISTRIES);
    $branching = [];

    foreach (PhpFiles::under(DRAWER_DIR) as $path => $code) {
        if (preg_match('~^'.DRAWER_DIR.'/Records/[^/]+/~', $path) === 1) {
            continue;
        }
        $code = PhpFiles::withoutComments($code);
        // `instanceof self` je třída, která pozná vlastní hodnotu (AppOnly), ne větvení podle druhu; značky druhu
        // (`NothingToExclude`, `OwnerOnly`, `CarriesMoney`, `AppOnlyKind`, `KeptFromAssistant`, `KeptFromReading`) a schopnost přihrádky nést víc údajů na dlaždici (`TiledSection`) jsou
        // vlastnost, kterou modul deklaruje, ne jeho jméno.
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z>-]+->(kind|name\(\))~', $code) === 1
            || preg_match('~->(kind|name\(\))\s*[!=]==?\s*[\'"]~', $code) === 1
            || preg_match('~instanceof\s+(?!(NothingToExclude|OwnerOnly|CarriesMoney|AppOnlyKind|KeptFromAssistant|KeptFromReading|TiledSection|WritesOnOtherAggregate|self)\b)~', $code) === 1) {
            $branching[] = $path;
        }
    }

    expect(RegistryModules::literalsInCore(DRAWER_DIR, DRAWER_REGISTRIES, $names))->toBe([])
        ->and($branching)->toBe([])
        // Druhy jmenuje jen provider, který je registruje.
        ->and(RegistryModules::moduleClassesInCore(DRAWER_DIR, DRAWER_REGISTRIES, [basename((string) (new ReflectionClass(DrawerServiceProvider::class))->getFileName())]))->toBe([]);
});
