<?php

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Memories\MemoryAudience;
use Tests\Support\Arch\PhpFiles;

/*
 * Paměť má jedinou hranici čtení (#900, návrh vybavování v #285): co Bára drží a před kým si to
 * smí vybavit, čte jen `HeldMemories` podle posluchače. Mimo `App\Domain\Memories` se proto na
 * model `Memory` ani na jeho tabulku nikdo neptá, a režim tahu bez posluchače nejde napsat.
 */
const MEMORIES_DIR = 'app/Domain/Memories';

/**
 * Jak se kód může na paměť zeptat sám, mimo `HeldMemories`: staticky přes model `Memory` (i předaný
 * jménem třídy), novou instancí, pod jiným jménem z importu, nebo rovnou na tabulku `memories`.
 * Typ `Memory` v signatuře ani jméno v komentáři dotaz není.
 */
const MEMORY_READS = [
    'statický přístup k modelu' => '~(?<!\w)Memory::~',
    'nová instance modelu' => '~\bnew\s+(\\\\?App\\\\Domain\\\\Memories\\\\)?Memory\b~',
    'import modelu pod jiným jménem' => '~\buse\s+App\\\\Domain\\\\Memories\\\\Memory\s+as\s~',
    'tabulka přes table()' => '~\btable\(\s*[\'"]memories\b~',
    'tabulka v SQL' => '~\b(from|join)\s+[\\\\"]*memories\b~i',
    'tabulka metodou stavitele' => '~(from|join)\w*\(\s*[\'"]memories\b~i',
];

function readsMemoryDirectly(string $code): bool
{
    $code = PhpFiles::withoutComments($code);

    return array_filter(MEMORY_READS, fn (string $pattern) => preg_match($pattern, $code) === 1) !== [];
}

test('Memory::query() je jen v App\Domain\Memories: jinde se paměť čte přes HeldMemories', function () {
    $outside = array_filter([...PhpFiles::under('app'), ...PhpFiles::under('routes')], fn (string $path) => ! str_starts_with($path, MEMORIES_DIR.'/'), ARRAY_FILTER_USE_KEY);
    $reads = [
        '<?php $all = Memory::query()->get();',
        '<?php $one = AggregateLookup::find(\App\Domain\Memories\Memory::class, $id);',
        '<?php $blank = (new Memory)->newQuery();',
        '<?php $blank = new \App\Domain\Memories\Memory();',
        '<?php use App\Domain\Memories\Memory as Note; $all = Note::query()->get();',
        '<?php $rows = DB::table("memories")->get();',
        '<?php $rows = DB::select(\'select text from memories where forgotten_at is null\');',
        '<?php $rows = DB::select("select m.text FROM \"memories\" m");',
        '<?php $query->join(\'people\', fn ($on) => $on)->selectRaw(\'p.id\')->fromRaw(\'people p left join memories m on m.person_id = p.id\');',
        '<?php $rows = $query->leftJoin(\'memories\', \'memories.person_id\', \'=\', \'persons.id\')->get();',
        '<?php $rows = $query->from("memories")->get();',
    ];

    expect(array_filter($reads, fn (string $code) => ! readsMemoryDirectly($code)))->toBe([])
        // Typ v signatuře, import, cizí třída se jménem na konci, komentář ani jméno druhu záznamu dotaz nejsou.
        ->and(readsMemoryDirectly('<?php // Memory::query() a from memories jen v komentáři'."\n".'use App\Domain\Memories\Memory; $run = RememberMemory::class; $made = new RememberMemory($a); const NAME = \'memories\'; fn (Memory $memory): ?Memory => HeldMemories::for($audience)->first();'))->toBeFalse()
        // Kdo paměť čte nebo zapisuje zvenčí, mezi hlídanými soubory je.
        ->and(array_keys($outside))->toContain(
            'app/Domain/Drawer/Records/Memories/MemoriesRecordKind.php',
            'app/Domain/Assistant/Tools/Remember/RememberTool.php',
            'app/Domain/Evals/Kinds/Turn/Fixtures/Memories/MemoriesFixture.php',
        )
        ->and(array_keys(array_filter($outside, readsMemoryDirectly(...))))->toBe([]);
});

test('režim tahu bez posluchače paměti nejde zaregistrovat: memoryAudience() je povinná a bez výchozí hodnoty', function () {
    $method = new ReflectionMethod(TurnMode::class, 'memoryAudience');

    expect($method->isAbstract())->toBeTrue()
        ->and((string) $method->getReturnType())->toBe(MemoryAudience::class);
});
