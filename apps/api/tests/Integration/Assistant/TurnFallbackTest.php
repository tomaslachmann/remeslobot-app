<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AbandonAssistantTurn;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\RunAssistantTurn;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tah nikdy nezůstane `running` navždy (V1 review #157) a řemeslník se dozví, co tah nezvládl:
 * návrh předání s odkazy na vstupy a čekající nástroje a kódem důvodu (rozhodnutí zakladatele
 * 2. 11. 2026). Bez heartbeatu: po vyčerpání pokusů jobu, po stropu převzetí a odmítnutí
 * odchozích zpráv jako výsledek.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

const FALLBACK_PHONE = '+420777123456';

/** Výchozí persona (Bára, žena): první zpráva kanálu s oznámením AI a šablonou předání. */
const FIRST_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, předala jsem mu to.';

it('model trvale selhává: po vyčerpání pokusů skončí tah failed, řemeslník dostane předání, zákazník šablonu a další zpráva založí nový tah', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([fn () => throw ModelFailed::because('Bedrock nedostupný.')]);

    // Fronta `sync`: po výjimce zavolá `failed()` jobu, jako fronta po `MaxExceptions`.
    expect(fn () => dispatch(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer)))->toThrow(ModelFailed::class);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('retries_exhausted')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => FIRST_HANDOFF]]);

    Rooms::sms($a, FALLBACK_PHONE, 'Haló?');
    FakeModel::swap([Reply::withText('Předám to.')]);

    expect(Turns::run($a, $room))->toBeFalse();
    [, $next] = Turns::all($a);

    expect($next)->state->toBe('done')->after_input_id->toBe($turn->last_input_id);
});

it('odchozí zprávy šablonu odmítnou: tah to vezme jako výsledek, skončí a místnost se neucpe', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    RecordingOutbound::$rejectWith = 'rejected_hard_limit';
    $model = FakeModel::swap(array_fill(0, 5, Reply::withText('Předám to.')));

    expect(Turns::run($a, $room))->toBeFalse();
    [$turn] = Turns::all($a);
    expect($turn->state)->toBe('done')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: false)])
        ->and(Turns::outbound($a, $room))->toBe([]);

    foreach (['Haló?', 'Je tam někdo?', 'Pořád kape.', 'Zavolám jinam.'] as $text) {
        Rooms::sms($a, FALLBACK_PHONE, $text);
        Turns::run($a, $room);
    }

    expect(array_column(Turns::all($a), 'state'))->toBe(array_fill(0, 5, 'done'))
        ->and($model->remaining())->toBe(0)
        ->and(Turns::handoffs($a))->toHaveCount(5);
});

it('po stropu převzetí tah skončí, i když se failed() jobu nezavolal: předá čekající nástroj a model ani nástroj znovu nevolá', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Je volno ve čtvrtek?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Tohle se nezavolá.')]);
    LookupTool::$crashes = 100;

    foreach (range(1, AssistantTurns::MAX_ATTEMPTS) as $attempt) {
        expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class, 'uprostřed nástrojů');
    }
    expect(Turns::run($a, $room))->toBeFalse();
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('resume_limit')->attempts->toBe(AssistantTurns::MAX_ATTEMPTS + 1)
        ->and($model->prompts())->toHaveCount(1)
        ->and(LookupTool::$runs)->toHaveCount(AssistantTurns::MAX_ATTEMPTS)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'resume_limit', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => FIRST_HANDOFF]]);
});

it('ukončení tahu po něm pošle job na zprávy, které mezitím přišly; bez běžícího tahu nedělá nic', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);
    Rooms::sms($a, FALLBACK_PHONE, 'A ještě protéká kohoutek.');
    Queue::fake();
    $abandon = new AbandonAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, FallbackReason::RetriesExhausted);

    app()->call([$abandon, 'handle']);
    app()->call([$abandon, 'handle']);

    expect(array_column(Turns::all($a), 'state'))->toBe(['failed'])
        ->and(Turns::handoffs($a))->toHaveCount(1);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('když selže i záloha, poslední pokus ukončí tah bez předání, aby místnost nezůstala zablokovaná', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);

    (new AbandonAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, FallbackReason::RetriesExhausted))->failed();

    expect(Turns::all($a)[0])->state->toBe('failed')->error->toBe('retries_exhausted')
        ->and(Turns::handoffs($a))->toEqual([]);
});

it('skončený tah databáze nedovolí změnit ani vrátit do běhu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    FakeModel::swap([Reply::withText('Předám to.')]);
    Turns::run($a, (string) Rooms::sms($a, FALLBACK_PHONE)->roomId);
    $update = fn (array $values) => CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->update($values), Connections::LOG);

    expect(fn () => $update(['state' => 'running']))->toThrow(QueryException::class, 'už skončil')
        ->and(fn () => $update(['last_input_id' => (string) Str::uuid7()]))->toThrow(QueryException::class, 'permission denied');
});
