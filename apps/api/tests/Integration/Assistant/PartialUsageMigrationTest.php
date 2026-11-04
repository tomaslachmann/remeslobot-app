<?php

use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());
afterEach(fn () => Turns::repairInserts());

it('vrátí migraci nad selhaným pokusem a historické odpovědi po opětovné migraci označí jako úplné', function () {
    $company = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-key', 'ai.anthropic.max_retries' => 0]);
    $partial = [
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]],
        ['type' => 'error', 'error' => ['message' => 'stream přerušen']],
    ];
    Http::fakeSequence('https://api.anthropic.com/v1/messages')
        ->push(sse($partial), 200, ['Content-Type' => 'text/event-stream'])
        ->push(sse(textTurnEvents('Předám to.')), 200, ['Content-Type' => 'text/event-stream']);
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::run($company, $room);
    $owner = DB::connection(Connections::OWNER);
    $failedResponse = ModelCallRecords::row($company->id, ['status' => 'failed', 'response' => '{}']);
    $owner->table('model_calls')->insert($failedResponse);
    $cost = Turns::all($company)[0]->cost_microusd;
    $migration = require database_path('migrations/2026_11_07_000001_add_model_call_usage_state.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        $migration->down();
        expect(Schema::hasColumn('model_calls', 'usage_state'))->toBeFalse()
            ->and($owner->table('assistant_turn_steps')->where('kind', 'model_failure')->count())->toBe(0)
            ->and($owner->table('assistant_turn_steps')->where('kind', 'model_reply')->count())->toBe(1)
            ->and($owner->table('model_calls')->count())->toBe(3)
            ->and(Turns::all($company)[0]->cost_microusd)->toBe($cost);
        $migration->up();
        $states = $owner->table('model_calls')->select('status', 'response', 'usage_state')->get();
        expect($states->whereNull('response')->sole()->usage_state)->toBe('unknown')
            ->and($states->whereNotNull('response')->pluck('usage_state')->all())->toBe(['complete', 'complete']);
    } finally {
        if (! Schema::hasColumn('model_calls', 'usage_state')) {
            $migration->up();
        }
        // Pozdější migrace (#268) výčet druhů kroku rozšířila o `discard`; `up()` výše ho vrátil
        // na starší výčet, takže ji zopakujeme, ať další testy mají schéma jako po migraci.
        $discards = require database_path('migrations/2026_11_14_000000_add_discards_to_assistant_turn_steps.php');
        $discards->down();
        $discards->up();
        DB::setDefaultConnection($default);
    }
});
