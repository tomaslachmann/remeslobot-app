<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * `reply_customer` přes šev tahu s fake modelem (#623, návrh §2.2): model zavolá nástroj, kód ověří
 * tvrzení a kontrakt zástupných míst, kontrolní volání hledá, co nemá oporu, a režim odpověď pošle
 * skutečnými odchozími zprávami. Text píše Bára, kód přidá jen fráze z tvrzení.
 */

const REPLY_HANDOFF_TEXT = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/** @param  list<array<string, mixed>>  $claims */
function replyCall(string $text, array $claims = [], string $id = 'call_reply'): Reply
{
    return Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => $text, 'claims' => $claims], id: $id);
}

function checkPasses(): Reply
{
    return Reply::withText(json_encode(['unsupported_claims' => false, 'found' => []], JSON_THROW_ON_ERROR));
}

function checkFinds(string ...$found): Reply
{
    return Reply::withText(json_encode(['unsupported_claims' => true, 'found' => $found], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

function replyRoom(Company $company): string
{
    return (string) Rooms::sms($company, '+420777123456', 'Potřebuju opravit baterii, co od vás potřebujete?')->roomId;
}

/** Text první zprávy volání modelu. */
function firstMessage(Prompt $prompt): string
{
    $block = $prompt->messages[0]->content[0];

    return $block instanceof Text ? $block->text : '';
}

/** @return list<Prompt> kontrolní volání modelu */
function checkCalls(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ClaimCheck::PURPOSE));
}

/**
 * Výsledky volání nástrojů, jak je dostal model v posledním volání.
 *
 * @return list<array{string, bool}> text a jestli je to chyba
 */
function replyResults(FakeModel $model): array
{
    $prompts = $model->prompts();
    $results = [];

    foreach ($prompts[array_key_last($prompts)]->messages as $message) {
        foreach ($message->content as $block) {
            if ($block instanceof ToolResult) {
                $results[] = [$block->content, $block->isError];
            }
        }
    }

    return $results;
}

/** Přidá druh tvrzení s frází z kódu: druhy s frází přijdou s #625, kontrakt platí už teď. */
function registerPhraseClaim(): void
{
    app()->tag([PhraseClaim::class], AssistantServiceProvider::CLAIM_KINDS);
    app()->forgetInstance(ClaimKinds::class);
    app()->forgetInstance(TurnTools::class);
}

it('doptávání bez tvrzení: po kontrole odejde text Báry beze změny, šablona ani předání nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $text = 'Dobrý den, kde se oprava bude dělat a o jakou baterii jde?';
    $model = FakeModel::swap([replyCall($text), checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($a, $room);
    $message = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->sole());
    $turn = Turns::all($a)[0];

    expect($message->body)->toBe($text)
        ->and($message)->toMatchArray(['status' => 'queued', 'initiated_by' => 'reply', 'author_kind' => 'assistant', 'template' => null, 'proposal_id' => null, 'idempotency_key' => "turn:{$turn->id}:1:0"])
        ->and($turn->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([])
        ->and(checkCalls($model))->toHaveCount(1)
        ->and(replyResults($model))->toBe([[ReplyCustomerTool::SENT."\n\nV tomto tahu ti zbývá volání nástrojů: 4.", false]]);
});

it('odeslaná odpověď dostane oznámení AI v první zprávě, jako každá zpráva parťáka', function () {
    $a = Companies::create('Hájek instalatérství');
    Outbound::at('2026-11-03 10:00');
    $room = replyRoom($a);
    FakeModel::swap([replyCall('Kde se to bude dělat?'), checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($a, $room);
    Outbound::dispatch('2026-11-03 10:02');
    $message = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->sole());

    expect($message->status)->toBe('sent')
        ->and($message->body)->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. Kde se to bude dělat?');
    Outbound::resetClock();
});

it('kontrolní volání je samostatné: vlastní účel, strict schéma, bez nástrojů a bez kroku tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([replyCall('Kde se to bude dělat?'), checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($a, replyRoom($a));
    [$check] = checkCalls($model);

    expect($check->tools)->toBe([])
        ->and($check->outputSchema?->name)->toBe('claim_check')
        ->and($check->outputSchema?->schema)->toContain('"required":["unsupported_claims","found"]')
        ->and(firstMessage($check))->toContain('Kde se to bude dělat?')
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply'])
        ->and(CompanyContext::run($a->id, fn () => DB::table('model_calls')->where('purpose', ClaimCheck::PURPOSE)->count()))->toBe(1);
});

it('tvrzení info: téma ze scénáře dostane kontrola rozepsané a do textu se nic nedoplní', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $text = 'Jsme Hájek instalatérství.';
    $model = FakeModel::swap([replyCall($text, [['kind' => 'info', 'topic_id' => 'company_profile']]), checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => $text]])
        ->and(firstMessage(checkCalls($model)[0]))->toContain('"kind":"info"', '"id":"company_profile"', '"company_name":"Hájek instalatérství"');
});

it('tvrzení mimo scénář: is_error bez kontrolního volání, opravený pokus odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([
        replyCall('Kde to je?', [['kind' => 'info', 'topic_id' => 'neexistuje']]),
        replyCall('Kde to je?', [], 'call_second'),
        checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($a, $room);

    expect(replyResults($model)[0][0])->toContain('Tvrzení 1 nemá oporu')
        ->and(replyResults($model)[0][1])->toBeTrue()
        ->and(checkCalls($model))->toHaveCount(1)
        ->and(Turns::outbound($a, $room))->toHaveCount(1);
});

it('„20 % sleva“ bez tvrzení: kontrola zastaví, druhý pokus taky, třetí se odmítne bez volání a jede předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([
        replyCall('Dám vám 20 % slevu.'), checkFinds('20 % slevu'),
        replyCall('Dám vám slevu.', [], 'call_second'), checkFinds('slevu'),
        replyCall('Sleva bude.', [], 'call_third'),
        Reply::withText('Vzdávám to.'),
    ]);

    Turns::run($a, $room);
    $results = replyResults($model);
    $turn = Turns::all($a)[0];

    expect($results[0][0])->toContain('20 % slevu')
        ->and(array_column($results, 1))->toBe([true, true, true])
        ->and($results[2][0])->toStartWith(ReplyCustomerTool::NO_ATTEMPTS)
        ->and(checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::NoCustomerReply->value, true)]);
});

it('nález a pak čistý druhý pokus: odejde jen druhý', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    FakeModel::swap([
        replyCall('Přijedeme zítra.'), checkFinds('Přijedeme zítra'),
        replyCall('Kde to je?', [], 'call_second'), checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('rozporná odpověď kontroly (bez nálezů, ale „nemá oporu“) odpověď nepustí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    FakeModel::swap([replyCall('Přijedeme.'), Reply::withText('{"unsupported_claims":true,"found":[]}'), Reply::withText('Konec.')]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT]);
});

it('tvrzení s frází: kód doplní jen frázi, kontrola vidí hotový text; bez použití nebo s místem navíc is_error bez kontroly', function () {
    registerPhraseClaim();
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $claim = ['kind' => 'test_phrase', 'topic_id' => 'x'];
    $model = FakeModel::swap([
        replyCall('Bude to levné.', [$claim]),
        replyCall('Vyjde to {claim:2}.', [$claim], 'call_second'),
        replyCall('Vyjde to {claim:1}.', [$claim], 'call_third'),
        Reply::withText('Konec.'),
    ]);

    Turns::run($a, $room);

    expect(array_column(replyResults($model), 1))->toBe([true, true, true])
        ->and(checkCalls($model))->toBe([]);

    $room2 = (string) Rooms::sms($a, '+420602111222', 'A kolik?')->roomId;
    $model = FakeModel::swap([replyCall('Vyjde to {claim:1}.', [$claim]), checkPasses(), Reply::withText('Hotovo.')]);
    Turns::run($a, $room2);

    expect(array_column(Turns::outbound($a, $room2), 'body'))->toBe(['Vyjde to od 350 Kč za m².'])
        ->and(firstMessage(checkCalls($model)[0]))->toContain('Vyjde to od 350 Kč za m².', '"phrase":"od 350 Kč za m²"');
});

it('místo {claim:n} u tvrzení bez fráze (info) je is_error: Bára to řekne vlastními slovy', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([replyCall('Jsme {claim:1}.', [['kind' => 'info', 'topic_id' => 'company_profile']]), Reply::withText('Konec.')]);

    Turns::run($a, replyRoom($a));

    expect(replyResults($model)[0][0])->toContain('Tvrzení 1 se do textu nedoplňuje')
        ->and(checkCalls($model))->toBe([]);
});

it('místnost bez člověka: text modelu neodejde, bez kontrolního volání, jede záloha', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, null, 'Kolik to stojí?')->roomId;
    $model = FakeModel::swap([replyCall('Kde to je?'), Reply::withText('Konec.')]);

    Turns::run($a, $room);

    expect(replyResults($model)[0][0])->toStartWith(ReplyCustomerTool::CANNOT_REPLY)
        ->and(checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('„mluvím jen já“: text modelu neodejde, bez kontrolního volání, jede záloha', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = Rooms::sms($a, '+420777123456', 'Kolik to stojí?');
    Outbound::silent($a, (string) $message->senderPersonId);
    $model = FakeModel::swap([replyCall('Kde to je?'), Reply::withText('Konec.')]);

    Turns::run($a, (string) $message->roomId);

    expect(checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($a, (string) $message->roomId), 'body'))->toBe([REPLY_HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('druhá odpověď v tahu neodejde a kontrola se neplatí: zákazník dostane jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([replyCall('Kde to je?'), checkPasses(), replyCall('A ještě něco.', [], 'call_second'), Reply::withText('Konec.')]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(replyResults($model)[1][0])->toStartWith(ReplyCustomerTool::ALREADY_SENT)
        ->and(checkCalls($model))->toHaveCount(1)
        ->and(Turns::handoffs($a))->toBe([]);
});

it('obnovený tah po pádu před zápisem výsledku: zpráva je pod klíčem, kontrola se neopakuje, druhá zpráva nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([replyCall('Kde to je?'), checkPasses(), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toHaveCount(1);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(checkCalls($model))->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('tah, který spadl po zařazení odpovědi a skončí zálohou: šablona už nejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    FakeModel::swap([replyCall('Kde to je?'), checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = Turns::all($a)[0];
    app(AssistantTurns::class)->abandon($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $turn->id, 1, FallbackReason::RetriesExhausted);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('obnovený tah po zamítnuté odpovědi: kontrola se neopakuje a zamítnutý text neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([replyCall('Dám vám 20 % slevu.'), checkFinds('20 % sleva'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $model->push(checkPasses(), Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(checkCalls($model))->toHaveCount(1)
        ->and(replyResults($model)[0][0])->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and(replyResults($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT]);
});

it('tah, který spadl až po šabloně zálohy stropu: zamítnutá odpověď při obnově neodejde, zákazník má jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $note = fn (int $i) => Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => "Poznámka {$i}"], id: "call_note_{$i}");
    $model = FakeModel::swap([$note(1), $note(2), $note(3), $note(4), replyCall('Dám vám 20 % slevu.'), checkFinds('20 % sleva')]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT]);

    Turns::repairInserts();
    $model->push(checkPasses());
    Turns::run($a, $room);

    expect(checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([REPLY_HANDOFF_TEXT])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('selhání kontrolního volání: nic neodejde, job to zkusí znovu a pak odpověď odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([replyCall('Kde to je?'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);

    $model->push(checkPasses(), Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('useknutá odpověď kontroly je selhání, ne souhlas: nic neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    FakeModel::swap([replyCall('Kde to je?'), new Reply([new Text('{"unsupported_claims":false')], StopReason::MaxTokens)]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);
});

it('odchozí zprávy odpověď odmítnou: zákazník dostane šablonu a řemeslník předání', function () {
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $model = FakeModel::swap([replyCall('Kde to je?'), checkPasses(), function () {
        RecordingOutbound::$rejectWith = null;

        return Reply::withText('Hotovo.');
    }]);

    Turns::run($a, $room);

    expect(RecordingOutbound::$sent)->toHaveCount(2)
        ->and(RecordingOutbound::$sent[1]['message']->content)->toBeInstanceOf(HandoffTemplate::class)
        ->and(replyResults($model)[0][0])->toStartWith(ReplyCustomerTool::CANNOT_REPLY)
        ->and(replyResults($model)[0][1])->toBeTrue()
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('odpověď na posledním volání stropu: tah skončí zálohou stropu, ale druhá zpráva zákazníkovi nejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = replyRoom($a);
    $note = fn (int $i) => Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => "Poznámka {$i}"], id: "call_note_{$i}");
    FakeModel::swap([$note(1), $note(2), $note(3), $note(4), replyCall('Kde to je?'), checkPasses()]);

    Turns::run($a, $room);
    $turn = Turns::all($a)[0];

    // TODO(#626): odpověď na stropu už předání zakládat nebude, rezerva ve stropu.
    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::ToolLimit->value, false)]);
});

/** Druh tvrzení s frází jen pro test kontraktu; skutečné přidá #625. */
final readonly class PhraseClaim implements ClaimKind
{
    public function name(): string
    {
        return 'test_phrase';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['test_phrase']], 'topic_id' => ['type' => 'string']], 'required' => ['kind', 'topic_id'], 'additionalProperties' => false];
    }

    public function support(array $claim, ScriptContent $script): array
    {
        return ['note' => 'test'];
    }

    public function phrase(array $claim, ScriptContent $script): string
    {
        return 'od 350 Kč za m²';
    }
}
