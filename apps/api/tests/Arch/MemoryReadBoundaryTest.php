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

/** Ptá se kód na paměť sám: staticky přes model `Memory` (i předaný jménem třídy), nebo rovnou na tabulku? */
function readsMemoryDirectly(string $code): bool
{
    $code = PhpFiles::withoutComments($code);

    return preg_match('~(?<!\w)Memory::~', $code) === 1 || preg_match('~table\(\s*[\'"]memories[\'"]~', $code) === 1;
}

test('Memory::query() je jen v App\Domain\Memories: jinde se paměť čte přes HeldMemories', function () {
    $outside = array_filter(PhpFiles::under('app'), fn (string $path) => ! str_starts_with($path, MEMORIES_DIR.'/'), ARRAY_FILTER_USE_KEY);

    expect(readsMemoryDirectly('<?php $all = Memory::query()->get();'))->toBeTrue()
        ->and(readsMemoryDirectly('<?php $one = AggregateLookup::find(\App\Domain\Memories\Memory::class, $id);'))->toBeTrue()
        ->and(readsMemoryDirectly('<?php $rows = DB::table("memories")->get();'))->toBeTrue()
        ->and(readsMemoryDirectly('<?php // Memory::query() jen v komentáři'."\n".'$run = RememberMemory::class; fn (Memory $memory) => HeldMemories::for($audience);'))->toBeFalse()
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
