<?php

use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

const PARTIAL_USAGE_MIGRATION = '2026_11_07_000001_add_model_call_usage_state';

beforeEach(fn () => Turns::registerTestModules());
afterEach(fn () => Turns::repairInserts());

/**
 * Kontrolní omezení tabulek, které migrace mění, s definicí (`pg_get_constraintdef`).
 *
 * @return list<object{tablename: string, conname: string, definition: string}>
 */
function partialUsageConstraints(Connection $owner): array
{
    /** @var list<object{tablename: string, conname: string, definition: string}> */
    return $owner->select("select c.conrelid::regclass::text as tablename, c.conname, pg_get_constraintdef(c.oid) as definition from pg_constraint c
        where c.contype = 'c' and c.conrelid in ('assistant_turn_steps'::regclass, 'model_calls'::regclass) order by c.conname");
}

it('vrátí migraci nad selhaným pokusem a historické odpovědi po opětovné migraci označí jako úplné', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    $partial = [
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]],
        ['type' => 'error', 'error' => ['message' => 'stream přerušen']],
    ];
    Http::fakeSequence('https://api.anthropic.com/v1/messages')
        ->push(sse($partial), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Předám to.')), 200, ['Content-Type' => 'text/event-stream'])
        // Vynucená odpověď (#1070) mimo schéma: volání selže a tah skončí zálohou.
        ->push(sse(textTurnEvents('Tohle není JSON.')), 200, ['Content-Type' => 'text/event-stream']);
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::run($company, $room);
    $owner = DB::connection(Connections::OWNER);
    $failedResponse = ModelCallRecords::row($company->id, ['status' => 'failed', 'response' => '{}']);
    $owner->table('model_calls')->insert($failedResponse);
    $cost = Turns::all($company)[0]->cost_microusd;
    $schema = Schema::connection(Connections::OWNER);
    // Pozdější migrace můžou omezení týchž tabulek měnit (výčet druhů kroku…); `up()` staré
    // migrace je vrátí na její verzi, proto se po testu obnoví, jak byla před ním.
    $constraints = partialUsageConstraints($owner);

    try {
        OwnerMigration::down(PARTIAL_USAGE_MIGRATION);
        expect($schema->hasColumn('model_calls', 'usage_state'))->toBeFalse()
            ->and($owner->table('assistant_turn_steps')->where('kind', 'model_failure')->count())->toBe(0)
            ->and($owner->table('assistant_turn_steps')->where('kind', 'model_reply')->count())->toBe(1)
            ->and($owner->table('model_calls')->count())->toBe(4)
            ->and(Turns::all($company)[0]->cost_microusd)->toBe($cost);
        OwnerMigration::up(PARTIAL_USAGE_MIGRATION);
        $states = $owner->table('model_calls')->select('status', 'response', 'usage_state')->get();
        expect($states->whereNull('response')->sole()->usage_state)->toBe('unknown')
            ->and($states->whereNotNull('response')->pluck('usage_state')->all())->toBe(['complete', 'complete', 'complete']);
    } finally {
        if (! $schema->hasColumn('model_calls', 'usage_state')) {
            OwnerMigration::up(PARTIAL_USAGE_MIGRATION);
        }
        foreach ($constraints as $constraint) {
            $owner->statement("ALTER TABLE {$constraint->tablename} DROP CONSTRAINT IF EXISTS {$constraint->conname}");
            $owner->statement("ALTER TABLE {$constraint->tablename} ADD CONSTRAINT {$constraint->conname} {$constraint->definition}");
        }
    }
});
