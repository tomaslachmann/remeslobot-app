<?php

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;

/*
 * Přejmenování účelu tahu v logu (#758): migrace nad naplněnou tabulkou pod vlastníkem, filtr
 * `model:calls --purpose` a obnova tahu, který běžel před migrací.
 */

uses(CleanDatabase::class);

/** Spustí krok migrace tak, jak běží v nasazení: výchozím spojením je vlastník. */
function runTurnPurposeMigration(string $step = 'up'): void
{
    $migration = require database_path('migrations/2026_11_29_000000_rename_turn_purpose_in_model_calls.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        $migration->{$step}();
    } finally {
        DB::setDefaultConnection($previous);
    }
}

/** Záznam tahu z doby před přejmenováním: starý klíč ve sloupci i v uloženém požadavku. */
function storedTurnCall(string $companyId): string
{
    $request = json_decode(Codec::toCanonical(new Prompt('Jsi Bára.', [Message::user('Kape baterie.')], Prompt::PURPOSE_TURN)), true);
    $row = ModelCallRecords::row($companyId, ['purpose' => 'tah', 'request' => json_encode([...$request, 'purpose' => 'tah'])]);
    DB::connection(Connections::OWNER)->table('model_calls')->insert($row);

    return $row['id'];
}

it('migrace přejmenuje účel tahu nad existujícími daty a ostatní účely nechá', function () {
    [$a, $b] = Companies::two();
    $owner = DB::connection(Connections::OWNER)->table('model_calls');
    storedTurnCall($a->id);
    storedTurnCall($b->id);
    $owner->insert(ModelCallRecords::row($a->id, ['purpose' => 'change_sentence']));
    $owner->insert(ModelCallRecords::row(null, ['purpose' => Prompt::PURPOSE_EVAL]));

    runTurnPurposeMigration();

    expect($owner->orderBy('purpose')->pluck('purpose')->all())
        ->toBe(['change_sentence', Prompt::PURPOSE_EVAL, Prompt::PURPOSE_TURN, Prompt::PURPOSE_TURN])
        ->and($owner->where('purpose', 'tah')->count())->toBe(0);
});

it('migrace jde spustit i nad prázdnou tabulkou a podruhé nic nezmění', function () {
    runTurnPurposeMigration();
    runTurnPurposeMigration();

    expect(DB::connection(Connections::OWNER)->table('model_calls')->count())->toBe(0);
});

it('model:calls --purpose turn po migraci najde i starší záznamy', function () {
    $a = Companies::create('Hájek podlahy');
    $id = storedTurnCall($a->id);

    runTurnPurposeMigration();
    Artisan::call('model:calls', ['--purpose' => Prompt::PURPOSE_TURN]);

    expect(Artisan::output())->toContain($id)->toContain(Prompt::PURPOSE_TURN);
});

it('obnova tahu s uloženým požadavkem z doby před migrací projde a pokračuje současným účelem', function () {
    $a = Companies::create('Hájek podlahy');
    $id = storedTurnCall($a->id);

    runTurnPurposeMigration();
    $restored = CompanyContext::run($a->id, fn () => ModelCalls::restore($id));

    expect($restored->prompt->purpose)->toBe(Prompt::PURPOSE_TURN)
        ->and($restored->prompt->system)->toBe('Jsi Bára.');
});
