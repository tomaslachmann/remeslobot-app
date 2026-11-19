<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\TurnFailed;
use Carbon\CarbonImmutable;
use Tests\Support\Assistant\CountingGate;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\NoteTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

/*
 * Vstup nestrict nástroje ověří brána validátorem portu (#345, návrh §1.7): neplatný vstup se
 * neprovede a model dostane porušení jako `tool_result` s chybou, aby volání opravil. Až po stropu
 * volání a allowlistu režimu (review #373 L3): nástroj, který režim nemá, dostane „tu ho nemáš“.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** Výsledek nástroje, který model dostal v druhém promptu tahu (po první odpovědi). */
function toolResultsSeen(FakeModel $model): Message
{
    return $model->prompts()[1]->messages[2];
}

it('neplatný vstup nestrict nástroje vrátí modelu porušení schématu a nástroj se neprovede', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => 5], id: 'call_bad'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);
    [$result] = toolResultsSeen($model)->content;

    expect(WriteNote::$executed)->toBe([])
        ->and($result)->toBeInstanceOf(ToolResult::class)
        ->and($result->toolCallId)->toBe('call_bad')
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT.' /text: ')
        ->and(Turns::steps($a))->toContain('gate_decision:reject');
});

it('platný vstup téhož nástroje projde bránou a provede se', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    FakeModel::swap([Reply::withToolCall('write_note', ['text' => 'zvonit dvakrát'], id: 'call_ok'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(WriteNote::$executed)->toBe(['zvonit dvakrát'])
        ->and(CountingGate::$decided)->toBe(['call_ok']);
});

it('nástroj, který režim nemá, dostane se špatným vstupem „tu ho nemáš“, ne porušení schématu', function () {
    NoteTool::$modes = [AssistantMode::Tradesman];
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => 5], id: 'call_foreign'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(WriteNote::$executed)->toBe([])
        ->and(toolResultsSeen($model))->toEqual(Turns::toolResults(Turns::customerLimit() - 1,
            new ToolResult('call_foreign', 'Nástroj write_note tu nemáš. Pokračuj bez něj.', true),
        ));
});

it('strop jádra (jedno volání na odpověď) odmítne volání dřív, než brána ověří jeho vstup', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    $calls = new Reply([new ToolCall('call_1', 'lookup', '{}'), new ToolCall('call_2', 'write_note', '{"text":5}')], StopReason::ToolCall);
    $model = FakeModel::swap([$calls, Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(CountingGate::$decided)->toBe(['call_1'])
        ->and(toolResultsSeen($model)->content[1])->toEqual(Turns::toolResults(Turns::customerLimit() - 2, new ToolResult('call_2', ToolCalls::ONE_PER_REPLY, true))->content[0]);
});

it('vstup se ověří před rozsahem zákazníka: nástroj, který čte zákazníka z argumentu, dostane se špatným vstupem porušení schématu', function () {
    // Rozsah čte zákazníka z argumentů volání, které už musí odpovídat schématu (review #373 L4).
    NoteTool::$personFromInput = true;
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => 'x', 'customer_id' => 5], id: 'call_bad'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);
    [$result] = toolResultsSeen($model)->content;

    expect(WriteNote::$executed)->toBe([])
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT.' /customer_id: ')
        ->and($result->content)->not->toContain(CustomerScopeStep::OTHER_CUSTOMER);
});

it('NUL v argumentu neprovede nástroj, tah pokračuje a volání se započítá', function (array $input) {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'Europe/Prague'));
    config(['ai.model' => 'claude-haiku-5-5']);
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Zapište si to.')->roomId;
    $model = FakeModel::swap([
        Reply::withToolCall('write_note', $input, id: 'call_nul', usage: new Usage(inputTokens: 1000, outputTokens: 200)),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($company, $room);

    $paidCall = ModelCallRecords::all()->firstWhere('cost_microusd', 200);
    $restored = Codec::replyFromCanonical($paidCall->response)->toolCalls()[0];

    expect(Turns::all($company)[0]->state)->toBe('done')
        ->and(WriteNote::$executed)->toBe([])
        ->and(toolResultsSeen($model))->toEqual(Turns::toolResults(Turns::customerLimit() - 1, new ToolResult('call_nul', ToolCalls::UNSAFE_INPUT, true)))
        // Bez útraty je i vynucená odpověď (#1070) mimo schéma.
        ->and(ModelCallRecords::all()->pluck('cost_microusd')->sort()->values()->all())->toBe([0, 0, 200])
        ->and($restored->inputRejected)->toBeTrue()
        ->and($restored->inputJson)->toBe('{}')
        ->and(CompanySpends::costOf($company))->toBe(200);
})->with([
    'hodnota argumentu' => [['text' => "zvonit\0dvakrát"]],
    'klíč ve vnořeném argumentu' => [['text' => 'zvonit dvakrát', 'nested' => ["\0key" => 'x']]],
]);

it('lookup s NUL se neprovede ani po obnově tahu před rozhodnutím brány', function (bool $resume) {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'Europe/Prague'));
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Zjisti stav.')->roomId;
    $model = FakeModel::swap([
        Reply::withToolCall('lookup', ['query' => "sta\0v"], id: 'lookup_nul'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);

    if ($resume) {
        Turns::breakInserts('assistant_turn_steps', 'gate_decision');
        try {
            expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
            expect(Turns::steps($company))->toBe(['model_reply'])
                ->and($model->prompts())->toHaveCount(1);
        } finally {
            Turns::repairInserts();
        }
    }

    Turns::run($company, $room);

    expect(LookupTool::$runs)->toBe([])
        ->and($model->prompts())->toHaveCount(3)
        ->and(toolResultsSeen($model))->toEqual(Turns::toolResults(Turns::customerLimit() - 1, new ToolResult('lookup_nul', ToolCalls::UNSAFE_INPUT, true)))
        ->and(Turns::all($company)[0]->state)->toBe('done');
})->with([
    'první běh' => [false],
    'obnova' => [true],
]);
