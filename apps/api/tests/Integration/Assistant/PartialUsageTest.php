<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\TurnFailed;
use App\Support\Database\NulInJsonb;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());
afterEach(fn () => Turns::repairInserts());

it('při opakování tahu započítá částečnou útratu selhání i cenu úspěšné odpovědi', function () {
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
    expect(Turns::steps($company))->toBe(['model_failure']);
    Turns::run($company, $room);

    $calls = ModelCallRecords::all();
    $turn = Turns::all($company)[0];
    expect($calls)->toHaveCount(3)
        ->and($turn->input_tokens)->toBe($calls->sum('input_tokens'))
        ->and($turn->output_tokens)->toBe($calls->sum('output_tokens'))
        ->and($turn->cost_microusd)->toBe($calls->sum('cost_microusd'))
        ->and(Turns::steps($company))->toContain('model_failure', 'model_reply');
});

it('NUL mimo argumenty uloží selhání modelu i cenu do tahu', function (Text|OpaqueBlock $block) {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'Europe/Prague'));
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([new Reply([$block], StopReason::EndTurn, new Usage(inputTokens: 1000, outputTokens: 200))]);

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class, NulInJsonb::REASON);

    $call = ModelCallRecords::all()->sole();
    $step = CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->sole());
    $turn = Turns::all($company)[0];
    expect($step->kind)->toBe('model_failure')
        ->and($step->model_call_id)->toBe($call->id)
        ->and($call->status)->toBe('failed')
        ->and($call->response)->toBeNull()
        ->and($call->usage_state)->toBe('complete')
        ->and([$call->input_tokens, $call->output_tokens, $call->cost_microusd])->toBe([1000, 200, 200])
        ->and([$turn->input_tokens, $turn->output_tokens, $turn->cost_microusd])->toBe([1000, 200, 200]);
})->with([
    'text' => [new Text("Odpo\0věď")],
    'opaque blok' => [new OpaqueBlock('{"type":"thinking","thinking":"úvaha\u0000","signature":"signed"}', 'anthropic-messages', 'claude-haiku-5-5')],
]);
