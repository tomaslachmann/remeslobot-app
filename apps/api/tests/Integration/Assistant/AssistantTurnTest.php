<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\CountingGate;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Jádro tahu parťáka (#29) přes veřejné rozhraní: tah nad místností s fake modelem za portem
 * (záznamy volání se zapisují jako v provozu). Kroky a záznamy volání jdou vlastním spojením
 * mimo transakci testu, proto čistá databáze místo obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

const CUSTOMER_PHONE = '+420777123456';

/** Výchozí persona (Bára, žena): oznámení AI a šablona předání. */
const DISCLOSURE = 'Dobrý den, jsem Bára, AI asistentka řemeslníka.';

const HANDOFF = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

function toolCallReply(ToolCall ...$calls): Reply
{
    return new Reply(array_values($calls), StopReason::ToolCall);
}

it('první zpráva parťáka v kanálu říká jménem persony, že píše AI asistentka řemeslníka; další v tomtéž kanálu už ne', function () {
    $a = Companies::create('Hájek instalatérství');
    $sms = Rooms::sms($a, CUSTOMER_PHONE, 'Kolik stojí výměna baterie?');
    $room = Rooms::room($a, (string) $sms->roomId);
    FakeModel::swap([Reply::withText('Stojí to 500 Kč.'), ReplyTurns::forcedFails(), Reply::withText('Přijedu zítra.'), ReplyTurns::forcedFails(), Reply::withText('Díky.'), ReplyTurns::forcedFails()]);

    // Předání odejde podruhé až po odpovědi zákazníkovi (#1182). Tu mezi tahy zapíše odpověď parťáka, která čeká ve frontě:
    // zákazníkovi nedošla, takže o oznámení AI dál rozhoduje jen šablona předání.
    $answered = fn () => DB::connection(Connections::OWNER)->table('room_messages')->where('id', RecordingOutbound::write($a, $room->id))->update(['status' => 'queued']);
    Turns::run($a, $room->id);
    $answered();
    Rooms::sms($a, CUSTOMER_PHONE, 'A kdy můžete přijet?');
    Turns::run($a, $room->id);
    $answered();
    Rooms::receive($a, new IncomingMessage('email', 'postmark', 'mail-1', 'Posílám fotku.', senderAddress: 'jana@example.cz', roomPersonId: $room->person_id));
    Turns::run($a, $room->id);

    // Text modelu mimo `reply_customer` (#104) k zákazníkovi nejde: odejde šablona předání.
    expect(Turns::outbound($a, $room->id))->toBe([
        ['channel' => 'sms', 'body' => DISCLOSURE.' '.HANDOFF],
        ['channel' => 'sms', 'body' => 'Ozvu se.'],
        ['channel' => 'sms', 'body' => HANDOFF],
        ['channel' => 'sms', 'body' => 'Ozvu se.'],
        ['channel' => 'email', 'body' => DISCLOSURE.' '.HANDOFF],
    ])->and(array_column(Turns::all($a), 'state'))->toBe(['done', 'done', 'done']);
});

it('parťák muž se představí svým jménem a mužským tvarem', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Kolik stojí výměna baterie?')->roomId;
    FakeModel::swap([Reply::withText('Stojí to 500 Kč.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toBe([
        ['channel' => 'sms', 'body' => 'Dobrý den, jsem Karel, AI asistent řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.'],
    ]);
});

it('na pojistce kol tah zákazníka končí předáním a šablonou a model se už nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Je volno ve čtvrtek?')->roomId;
    $model = FakeModel::swap([
        ...array_map(fn (int $i) => Reply::withToolCall('lookup', ['n' => $i], id: "call_{$i}"), range(1, TurnRounds::LIMIT)),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(1)
        ->and(LookupTool::$runs)->toHaveCount(TurnRounds::LIMIT)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => DISCLOSURE.' '.HANDOFF]])
        ->and($turn->state)->toBe('done')
        ->and(Turns::steps($a))->toBe([
            ...array_merge(...array_fill(0, TurnRounds::LIMIT, ['model_reply', 'gate_decision:execute', 'tool_result'])),
            'proposal',
        ]);
});

it('po pádu uprostřed nástrojů se model znovu nevolá: rozhovor se složí ze záznamu volání, zápis se neprovede dvakrát a brána nerozhoduje znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se kvůli kotli.')->roomId;
    $model = FakeModel::swap([
        toolCallReply(new ToolCall('call_note', 'write_note', '{"text":"Zavolat kvůli kotli"}'), new ToolCall('call_lookup', 'lookup', '{}')),
        Reply::withText('Hotovo, poznamenal jsem si to.'),
    ]);
    LookupTool::$crashes = 1;

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(RuntimeException::class, 'uprostřed nástrojů');
    expect(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'gate_decision:execute'])
        ->and(WriteNote::$executed)->toBe(['Zavolat kvůli kotli']);

    // Kdyby se kontext skládal znovu, vrstva firmy by teď byla jiná.
    DB::connection(Connections::OWNER)->table('companies')->where('id', $a->id)->update(['name' => 'Jiné jméno']);
    Turns::run($a, $room, AssistantMode::Tradesman);

    [$first, $continued] = $model->prompts();
    $key = fn (string $index) => TurnKey::call(Turns::all($a)[0]->id, 1, (int) $index);
    expect(ModelCallRecords::all())->toHaveCount(2)
        ->and($model->remaining())->toBe(0)
        ->and(WriteNote::$executed)->toHaveCount(1)
        ->and(Turns::notesWritten($a))->toBe(1)
        ->and(CountingGate::$decided)->toBe(['call_note', 'call_lookup'])
        ->and(LookupTool::$runs)->toBe([$key('1'), $key('1')])
        ->and($continued->stablePrefix)->toEqual($first->stablePrefix)
        ->and($continued->system)->toBe($first->system)
        ->and($continued->messages)->toHaveCount(3)
        ->and($continued->messages[0])->toEqual($first->messages[0])
        ->and($continued->messages[1]->toolCallIds())->toBe(['call_note', 'call_lookup'])
        ->and($continued->messages[2])->toEqual(Message::toolResults(new ToolResult('call_note', 'Zapsáno: {"note":"Zavolat kvůli kotli"}'),
            new ToolResult('call_lookup', 'Stav: vše v pořádku.'),
        ))
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'gate_decision:execute', 'tool_result', 'model_reply'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(array_map(fn ($end) => $end->reply?->text(), TradesmanTestMode::$ended))->toBe(['Hotovo, poznamenal jsem si to.']);
});

it('když se záznam volání nezapíše, nástroje se neprovedou a další pokus začne novým voláním, ne naslepo', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Kape mi baterie.')->roomId;
    Exceptions::fake();
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => 'nezapsaná odpověď'], id: 'call_note'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    // Retence nad strop databáze: zápis záznamu volání selže.
    config(['ai.calls.retention_days' => 31]);

    expect(fn () => Turns::run($a, $room))->toThrow(fn (TurnFailed $e) => expect($e->getPrevious())->toBeInstanceOf(ModelFailed::class));
    expect(WriteNote::$executed)->toBe([])
        ->and(Turns::steps($a))->toBe([])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['running']);

    config(['ai.calls.retention_days' => 30]);
    Turns::run($a, $room);

    // Třetí volání je vynucená odpověď (#1070) po textu bez odpovědi; mimo schéma, takže záloha.
    expect($model->prompts())->toHaveCount(3)
        ->and($model->prompts()[1]->messages)->toEqual($model->prompts()[0]->messages)
        ->and(WriteNote::$executed)->toBe([])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_failure', 'proposal'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('rozpracovaný tah, jehož záznam volání už nejde přečíst, skončí jako neúspěšný předáním s čekajícím nástrojem a šablonou předání, bez nového volání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Tohle se nezavolá.')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);

    // Záznam volání mezitím zmizel (retence, výmaz).
    DB::connection(Connections::RETENTION)->table('model_calls')->delete();
    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and($turn->state)->toBe('failed')
        ->and($turn->error)->toContain('nejde obnovit')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'unrecoverable_record', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::run($a, $room))->toBeFalse();
});

it('rozpracovaný tah s nástrojem, který katalog po nasazení už nemá (přejmenování #800), nespadne: skončí předáním a nástroj se znovu neprovede', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Tohle se nezavolá.')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);
    $runs = LookupTool::$runs;

    // Tah spadl po rozhodnutí brány „proveď“ pod jménem, které nový kód nezná: jméno v záznamu volání i v krocích.
    $owner = DB::connection(Connections::OWNER);
    $owner->update('update model_calls set request = replace(request::text, ?, ?)::jsonb, response = replace(response::text, ?, ?)::jsonb', ['"lookup"', '"retired_lookup"', '"lookup"', '"retired_lookup"']);
    $owner->update('update assistant_turn_steps set tool_name = ? where tool_name = ?', ['retired_lookup', 'lookup']);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(LookupTool::$runs)->toBe($runs)
        ->and($turn->state)->toBe('failed')
        ->and($turn->error)->toContain('retired_lookup')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'unrecoverable_record', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'retired_lookup'],
        ])])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::run($a, $room))->toBeFalse();
});

it('druhý podnět během tahu se neztratí: tah ho nevezme, ale job po sobě pošle další tah, který vezme jen jeho', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([
        function () use ($a) {
            Rooms::sms($a, CUSTOMER_PHONE, 'A ještě protéká kohoutek.');

            return Reply::withText('Předám to.');
        },
        ReplyTurns::forcedFails(),
        Reply::withText('I tohle předám.'),
        ReplyTurns::forcedFails(),
    ]);
    Queue::fake();

    app()->call([new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer), 'handle']);

    Queue::assertPushed(RunAssistantTurn::class, 1);
    $next = Queue::pushed(RunAssistantTurn::class)->first();
    app()->call([$next, 'handle']);
    [$first, $second] = Turns::all($a);

    expect(Turns::inputsOf($model->prompts()[0]))->toContain('Kape mi baterie.')->not->toContain('kohoutek')
        ->and(Turns::inputsOf($model->prompts()[2]))->toContain('kohoutek')->not->toContain('Kape')
        ->and($second->after_input_id)->toBe($first->last_input_id)
        ->and(Queue::pushed(RunAssistantTurn::class))->toHaveCount(1);
});

it('zákazník dopíše, zatímco tah čeká na nástroj: tah zprávu nevezme a další tah vezme jen ji (#844)', function () {
    $a = Companies::create('Hájek instalatérství');
    $sms = Rooms::sms($a, CUSTOMER_PHONE, 'Kape mi baterie.');
    $room = (string) $sms->roomId;
    $model = FakeModel::swap([
        function () use ($a) {
            Rooms::sms($a, CUSTOMER_PHONE, 'A ještě protéká kohoutek.');

            return Reply::withToolCall('lookup', [], id: 'call_lookup');
        },
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
        Reply::withText('I tohle předám.'),
        ReplyTurns::forcedFails(),
    ]);
    Queue::fake();

    app()->call([new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer), 'handle']);
    [$first] = Turns::all($a);

    // Druhé volání po výsledku nástroje nese jen vstup, výzvu k nástroji a jeho výsledek; třetí je vynucená odpověď.
    expect($model->prompts())->toHaveCount(3)
        ->and($model->prompts()[1]->messages)->toHaveCount(3)
        ->and(Turns::inputsOf($model->prompts()[1]))->toContain('Kape mi baterie.')->not->toContain('kohoutek')
        ->and($first->last_input_id)->toBe($sms->messageId);

    Queue::assertPushed(RunAssistantTurn::class, 1);
    app()->call([Queue::pushed(RunAssistantTurn::class)->first(), 'handle']);
    [, $second] = Turns::all($a);

    expect(Turns::inputsOf($model->prompts()[3]))->toContain('kohoutek')->not->toContain('Kape')
        ->and($second->after_input_id)->toBe($sms->messageId);
});

it('diktát a Hlídač vstupy za běhu tahu neberou (#844)', function (AssistantMode $mode) {
    expect(app(TurnModes::class)->of($mode)->takesInputsMidTurn())->toBeFalse();
})->with([AssistantMode::Dictation, AssistantMode::Watcher]);

it('režim registrovaný jen v testu jádro obslouží beze změny: jeho instrukce, nástroje a nastavení modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    $model = FakeModel::swap([Reply::withText('Rozumím.')]);

    expect(Turns::run($a, $room, AssistantMode::Tradesman))->toBeFalse();
    $prompt = $model->prompts()[0];

    expect($prompt->stablePrefix[1]->text)->toBe('Testovací režim řemeslníka.')
        ->and(array_map(fn ($tool) => $tool->name, $prompt->tools))->toBe(['ask_for_decision', 'cancel_calendar_entry', 'clarify_cost', 'close_handoff', 'draft_customer_message', 'forget_memory', 'get_day_schedule', 'get_free_time', 'get_month_schedule', 'get_person_contact', 'get_record', 'get_total', 'get_week_schedule', 'list_bank_accounts', 'list_calendar_entries', 'list_records', 'list_visits', 'lookup', 'name_person', 'propose_bank_account', 'propose_billing_details', 'propose_company_details', 'propose_credit_note', 'propose_invoice', 'propose_person_merge', 'propose_rule', 'propose_trade_and_region', 'propose_working_hours', 'read_receipt', 'record_absence', 'record_busy_time', 'record_cost', 'record_payment', 'remember', 'reverse_payment', 'search_business_register', 'search_records', 'update_job_brief', 'withdraw_proposal', 'write_note'])
        ->and($prompt->parallelToolCalls)->toBeTrue()
        ->and($prompt->purpose)->toBe(Prompt::PURPOSE_TURN)
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and(Turns::all($a)[0]->mode)->toBe('tradesman');
});

it('firma tah jiné firmy nevidí a nad cizí místností tah nespustí', function () {
    [$a, $b] = Companies::two();
    $room = (string) Rooms::sms($a, CUSTOMER_PHONE)->roomId;
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($a, $room);

    expect(Turns::all($a))->toHaveCount(1)
        ->and(Turns::all($b))->toBe([])
        ->and(app(AssistantTurns::class)->run($b->id, 'room', $room, AssistantMode::Customer))->toBeFalse()
        ->and(Turns::all($b))->toBe([]);
});
