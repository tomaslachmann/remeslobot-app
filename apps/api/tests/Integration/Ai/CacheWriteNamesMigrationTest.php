<?php

use App\Domain\Ai\Calls\CallOverview;
use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\ModelCallRecords;

/*
 * Zápis do cache pojmenovaný podle `CacheLifetime` (#754): migrace nad naplněnou i prázdnou
 * tabulkou, jak běží v nasazení (`migrate`), přehled `model:calls`, přepis volání a obnova tahu
 * ze záznamu, který vznikl před migrací.
 */

uses(CleanDatabase::class);

const CACHE_WRITE_NAMES_MIGRATION = '2026_12_13_000000_name_cache_writes_by_lifetime';

/**
 * Záznam z doby před migrací: sloupce i uložená odpověď (formát verze 3) se zápisem do cache
 * pojmenovaným podle providera.
 */
function callBeforeCacheWriteNames(?string $companyId, int $short, int $long, int $cost): string
{
    $request = json_decode(Codec::toCanonical(ModelCallRecords::prompt('Kape baterie.', $companyId === null ? Prompt::PURPOSE_EVAL : Prompt::PURPOSE_TURN)), true);
    $response = json_decode(Codec::toCanonical(Reply::withText('Dobrý den.')), true);
    $usage = ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_tokens' => 300, 'cache_write_5m_tokens' => $short, 'cache_write_1h_tokens' => $long];
    $row = ModelCallRecords::row($companyId, [
        'purpose' => $request['purpose'],
        'model' => 'claude-haiku-5-5',
        'request' => json_encode([...$request, 'format_version' => 3]),
        'response' => json_encode([...$response, 'format_version' => 3, 'usage' => $usage]),
        'input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_tokens' => 300,
        'cache_write_5m_tokens' => $short, 'cache_write_1h_tokens' => $long,
        'cost_microusd' => $cost, 'usage_state' => 'complete',
    ]);
    DB::connection(Connections::OWNER)->table('model_calls')->insert($row);

    return $row['id'];
}

/** Vrátí migraci a pustí ji, jak běží v nasazení; `$seed` naplní tabulku mezi tím. */
function migrateCacheWriteNames(?Closure $seed = null): mixed
{
    OwnerMigration::rollbackFrom(CACHE_WRITE_NAMES_MIGRATION);

    try {
        $seeded = $seed === null ? null : $seed();
    } finally {
        OwnerMigration::restore();
    }

    return $seeded;
}

it('migrace nad naplněnou tabulkou přejmenuje sloupce a hodnoty, útratu i přehled nechá', function () {
    [$a, $b] = Companies::two();
    [$callA, $callB, $eval] = migrateCacheWriteNames(fn () => [
        callBeforeCacheWriteNames($a->id, 100, 200, 513),
        callBeforeCacheWriteNames($b->id, 0, 50, 140),
        callBeforeCacheWriteNames(null, 7, 0, 131),
    ]);
    $schema = Schema::connection(Connections::OWNER);
    $rows = DB::connection(Connections::OWNER)->table('model_calls')->orderBy('cost_microusd')->get();
    $overview = collect(ModelCalls::overview())->keyBy(fn (CallOverview $call) => $call->id);

    expect($schema->hasColumns('model_calls', ['cache_write_short_tokens', 'cache_write_long_tokens']))->toBeTrue()
        ->and($schema->hasColumn('model_calls', 'cache_write_5m_tokens'))->toBeFalse()
        ->and($schema->hasColumn('model_calls', 'cache_write_1h_tokens'))->toBeFalse()
        ->and($rows->map(fn (object $row) => [$row->cache_write_short_tokens, $row->cache_write_long_tokens, $row->cost_microusd])->all())
        ->toBe([[7, 0, 131], [0, 50, 140], [100, 200, 513]])
        ->and([$overview[$callA]->cacheWriteTokens, $overview[$callB]->cacheWriteTokens, $overview[$eval]->cacheWriteTokens])->toBe([300, 50, 7])
        ->and([$overview[$callA]->costMicroUsd, $overview[$callA]->cacheReadTokens, $overview[$callA]->companyId])->toBe([513, 300, $a->id]);
});

it('migrace projde i nad prázdnou tabulkou a přehled je dál úzká funkce jen pro aplikaci', function () {
    migrateCacheWriteNames();
    $function = 'model_call_overview(uuid,text,uuid,integer)';
    $executes = fn (string $role) => DB::scalar('select has_function_privilege(?, ?, ?)', [$role, $function, 'execute']);

    expect(ModelCalls::overview())->toBe([])
        ->and($executes(Roles::APP))->toBeTrue()
        ->and($executes(Roles::RETENTION))->toBeFalse()
        ->and(DB::scalar('select prosecdef from pg_proc where oid = ?::regprocedure', [$function]))->toBeTrue();
});

it('přepis volání z doby před migrací ukáže zápis do cache jako dřív', function () {
    $a = Companies::create('Hájek podlahy');
    $id = migrateCacheWriteNames(fn () => callBeforeCacheWriteNames($a->id, 100, 200, 513));

    Artisan::call('model:calls', ['id' => $id]);

    expect(Artisan::output())->toContain('Tokeny: vstup 1000, výstup 200, čtení cache 300, zápis cache 100 + 200 (usage complete)');
});

it('tah se obnoví ze záznamu uloženého před migrací i se zápisem do cache podle životnosti', function () {
    $a = Companies::create('Hájek podlahy');
    $id = migrateCacheWriteNames(fn () => callBeforeCacheWriteNames($a->id, 100, 200, 513));

    $restored = CompanyContext::run($a->id, fn () => ModelCalls::restore($id));

    expect($restored->prompt->messages[0]->content[0]->text ?? null)->toBe('Kape baterie.')
        ->and($restored->reply?->usage)->toEqual(new Usage(1000, 200, 300, cacheWriteShortTokens: 100, cacheWriteLongTokens: 200));
});
