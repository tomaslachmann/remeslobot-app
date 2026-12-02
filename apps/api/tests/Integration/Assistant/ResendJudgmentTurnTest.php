<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Resends\UnjudgedResendNotice;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ResendJudgment\JudgedMessages;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Outbound;
use Tests\Support\Outbound\BlockedResend;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Úsudek myšlení nad „Poslat znovu?“, když zákazník mezitím napsal (#199, zakladatel 3. 11. 2026: „zalezi co napsal,
 * ne ? kazdy kontext neni stejny muze to byt 1 a muze to byt 2 nebo 3“), šev 3 s fake modelem nad scénou
 * {@see BlockedResend}. Co zákazník napsal, posoudí model; tady jen, že každá cesta dopadne, jak má:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | složka místnosti | `resend_waiting` se zprávou, časem souhlasu a důvodem zastavení |
 * | 1: `resend_message` | nový pokus bez okna na vrácení, odejde; tah `acted` s kartou; úsudek už nečeká |
 * | 2: `withdraw_message` s důvodem | zpráva zůstane neodeslaná, krok „zahodil“ s důvodem; tah `acted`; úsudek už nečeká |
 * | 3: `withdraw_message` + `notify_tradesman` | totéž a řemeslník má oznámení |
 * | mlčení modelu, záloha `no_decision` | zpráva neodejde, řemeslník dostane jedno oznámení, že čeká na jeho slovo; úsudek se uzavře |
 * | pozdější tah po oznámení | `resend_message` zprávu nepošle (úsudek nečeká) |
 * | mlčící tah začal před zastavením | oznámení nevznikne, úsudek čeká na tah z podnětu zastavení |
 * | povolená oblast („proveď a oznam“) | zpráva odejde a řemeslník má oznámení z výsledku nástroje |
 * | zpráva, nad kterou úsudek nečeká, prázdný důvod | chyba nástroje, nic se nestane |
 * | tah přejde přes tvrdý strop | `resend_message` zprávu nezařadí, mlčení úsudek uzavře oznámením |
 * | obnovené volání (stejný klíč) | původní výsledek, druhý pokus ani druhý krok nevznikne |
 * | zákazník napíše mezi začátkem tahu a `resend_message` | nový pokus při převzetí zastaví, zpráva neodejde |
 * | `resend_message` se zprávou z jiné místnosti téže firmy | chyba nástroje, cizí úsudek čeká dál |
 * | konzument mlčení proběhne nad touž událostí znovu | oznámení zůstane jedno |
 *
 * TODO(#746): evaly 1 („nic mi nepřišlo“), 2 („díky, už to mám“) a 3 („a kolik by stála i chodba?“) se skutečným
 * modelem. Čas firmy je úterý 3. 11. 2026, tah běží v 10:20.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Outbound::registerTestModules();
});
afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Scéna se zastavenou zprávou a tah Hlídače nad její místností v 10:20; odpovědi modelu dá `$replies` podle ID zprávy.
 *
 * @param  Closure(Company, string): list<Reply|Closure(Prompt): Reply>  $replies
 * @return array{company: Company, message: string, room: string, proposal: string, model: FakeModel}
 */
function judgedTurn(Closure $replies): array
{
    $company = Companies::create('Hájek podlahy');
    $scene = BlockedResend::approved($company);
    Outbound::at('2026-11-03 10:20');
    CompanyActions::run($company, new RecordCue('room', $scene['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-03'));
    $model = FakeModel::swap($replies($company, $scene['message']));
    Turns::run($company, $scene['room'], AssistantMode::Watcher);
    app(EventConsumers::class)->run();

    return [...$scene, 'company' => $company, 'model' => $model];
}

/**
 * První výsledek nástroje v tahu: začátek textu (bez dovětku o zbývajících voláních) a jestli je to chyba.
 *
 * @return array{string, bool}
 */
function judgedFirstResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n", $text)[0], $error];
}

/** @return list<array{string, string, string|null}> druh, důvod a karta rozhodnutí firmy */
function judgedDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_decisions')->orderBy('created_at')->get()
        ->map(fn (object $d) => [$d->kind, $d->reason, $d->proposal_id])->all());
}

/** @return list<string> texty oznámení řemeslníkovi */
function judgedNotices(Company $company): array
{
    return array_values(array_map(fn (Proposal $card) => $card->payload['text'], array_filter(Outbound::proposals($company), fn (Proposal $card) => $card->type === 'notice')));
}

/** @return list<array<string, mixed>> položky `resend_waiting` ve složce místnosti */
function judgedFolder(Company $company, string $room): array
{
    return Dossiers::of($company, CueSubject::ROOM, $room)['open_items'][ResendItems::NAME] ?? [];
}

/**
 * Dvakrát totéž volání nástroje `$tool` se stejným klíčem, jako když obnova po pádu tah přehraje; vrátí oba výsledky.
 *
 * @param  array<string, mixed>  $input
 * @return list<string>
 */
function judgedReplay(Company $company, string $room, string $tool, array $input): array
{
    $turnId = Turns::finished($company, AssistantMode::Watcher, $room);

    return [judgedCall($company, $turnId, $room, $tool, $input), judgedCall($company, $turnId, $room, $tool, $input)];
}

/**
 * Volání nástroje `$tool` v tahu `$turnId` Hlídače nad místností `$room` (vždy týž klíč volání); vrátí text výsledku.
 *
 * @param  array<string, mixed>  $input
 */
function judgedCall(Company $company, string $turnId, string $room, string $tool, array $input): string
{
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->findOrFail($turnId))->turn();
    $actor = Actor::assistant($company->id)->under(VerdictCeiling::gate(Verdict::Execute, Outbound::roomPerson($company, $room), false));
    $call = new ToolCall('call_replay', $tool, json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    return app(TurnTools::class)->get($tool)->run($call, new ToolRun($turn, TurnKey::call($turnId, 1, 0), $actor))->text;
}

it('složka místnosti ukáže zprávu, nad kterou čeká úsudek, s časem souhlasu a důvodem zastavení', function () {
    $company = Companies::create('Hájek podlahy');
    ['message' => $message, 'room' => $room] = BlockedResend::approved($company);

    [$item] = judgedFolder($company, $room);

    expect(judgedFolder($company, $room))->toHaveCount(1)
        ->and($item)->message_id->toBe($message)->channel->toBe('email')->stopped_because->toBe('customer_wrote')
        ->and($item['body'])->toBe(Outbound::message($company, $message)->body)
        ->and($item['resend_approved_at'])->toBeString();
});

it('cesta 1: resend_message zprávu zařadí bez okna na vrácení a odejde; tah tím rozhodl', function () {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $message], id: 'call_resend'), Reply::withText('Hotovo.'),
    ]);
    ['company' => $company, 'message' => $message] = $scene;

    // Bez okna na vrácení: job zařazený tahem zprávu převezme hned, bez dalšího běhu plánovače.
    expect(judgedFirstResult($scene['model']))->toBe([ResendMessageTool::RESENT, false])
        ->and(Outbound::message($company, $message))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount(2)
        ->and(TestTransport::$sent[1]->reference)->toBe("{$message}:2")
        ->and(judgedDecisions($company))->toBe([['acted', 'other', $scene['proposal']]])
        ->and(judgedFolder($company, $scene['room']))->toBe([])
        ->and(judgedNotices($company))->toBe([]);
});

it('cesta 2: withdraw_message zprávu znovu nepošle a v deníku je „zahodil“ s důvodem', function () {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        Reply::withToolCall(WithdrawMessageTool::NAME, ['message_id' => $message, 'reason' => '  Zákazník píše, že ji už má.  '], id: 'call_withdraw'), Reply::withText('Hotovo.'),
    ]);
    ['company' => $company, 'message' => $message, 'room' => $room] = $scene;
    $withdrawn = array_values(array_filter(Outbound::steps($company), fn ($step) => ($step->result['tool'] ?? null) === WithdrawMessageTool::NAME));

    Outbound::dispatch('2026-11-03 10:21');

    expect(judgedFirstResult($scene['model']))->toBe([WithdrawMessageTool::WITHDRAWN, false])
        ->and(array_map(fn ($step) => [$step->kind, $step->result], $withdrawn))->toEqual([[StepKind::Discarded, [
            'message_id' => $message, 'room_id' => $room, 'tool' => WithdrawMessageTool::NAME, 'reason' => 'Zákazník píše, že ji už má.',
        ]]])
        ->and(Outbound::message($company, $message))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(judgedDecisions($company))->toBe([['acted', 'other', $scene['proposal']]])
        ->and(judgedFolder($company, $room))->toBe([])
        ->and(judgedNotices($company))->toBe([]);
});

it('cesta 3: withdraw_message a notify_tradesman: zpráva neodejde a řemeslník má oznámení', function () {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        Reply::withToolCall(WithdrawMessageTool::NAME, ['message_id' => $message, 'reason' => 'Zákazník se ptá na jinou práci.'], id: 'call_withdraw'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák se ptá, kolik by stála i chodba.'], id: 'call_notify'),
        Reply::withText('Hotovo.'),
    ]);

    Outbound::dispatch('2026-11-03 10:21');

    expect(judgedNotices($scene['company']))->toBe(['Novák se ptá, kolik by stála i chodba.'])
        ->and(Outbound::message($scene['company'], $scene['message'])->status)->toBe(OutboundStatus::Unknown)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(judgedFolder($scene['company'], $scene['room']))->toBe([]);
});

it('mlčení i záloha bez rozhodnutí: zpráva neodejde a řemeslník dostane jedno oznámení, že čeká na jeho slovo', function (array $replies) {
    $scene = judgedTurn(fn () => $replies);
    app(EventConsumers::class)->run();

    Outbound::dispatch('2026-11-03 10:21');

    expect(judgedNotices($scene['company']))->toBe(['Zákazník mezitím napsal, tak jsem mu tu zprávu znovu neposlala. Čeká na tvoje slovo: když ji chceš poslat, napiš mu po svém.'])
        ->and(judgedDecisions($scene['company'])[0][0])->toBe('silent')
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(TestTransport::$sent)->toHaveCount(1)
        // Úsudek je s oznámením uzavřený: rozhoduje řemeslník, v deníku je „zahodil“ s kódem důvodu.
        ->and(judgedFolder($scene['company'], $scene['room']))->toBe([])
        ->and(array_values(array_map(fn ($step) => $step->result, array_filter(Outbound::steps($scene['company']), fn ($step) => ($step->result['reason'] ?? null) === UnjudgedResendNotice::REASON))))
        ->toEqual([['message_id' => $scene['message'], 'room_id' => $scene['room'], 'reason' => UnjudgedResendNotice::REASON]]);
})->with([
    'stay_silent' => [[ReplyTurns::silent()]],
    'no_decision' => [[Reply::withText('Hmm.'), ReplyTurns::forcedFails()]],
]);

it('po oznámení „čeká na tvoje slovo“ pozdější tah zprávu poslat nemůže', function () {
    $scene = judgedTurn(fn () => [ReplyTurns::silent()]);
    Outbound::at('2026-11-03 10:40');
    CompanyActions::run($scene['company'], new RecordCue('room', $scene['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-03'));
    $model = FakeModel::swap([Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $scene['message']], id: 'call_late'), ReplyTurns::silent()]);

    Turns::run($scene['company'], $scene['room'], AssistantMode::Watcher);
    app(EventConsumers::class)->run();

    expect(judgedFirstResult($model))->toBe([JudgedMessages::NOT_PENDING, true])
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedNotices($scene['company']))->toHaveCount(1);
});

it('mlčící tah, který začal před zastavením, oznámení nezaloží: o zprávě rozhodne tah z jejího podnětu', function () {
    $company = Companies::create('Hájek podlahy');
    $scene = BlockedResend::asked($company);
    Outbound::write($company, ['room' => $scene['room'], 'input' => '', 'person' => (string) Outbound::roomPerson($company, $scene['room'])], 'email');
    TestTransport::$send = 'sent';
    Outbound::at('2026-11-03 10:20');
    CompanyActions::run($company, new RecordCue('room', $scene['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-03'));
    // Řemeslník schválí „Poslat znovu?“ až během tahu: zastavení vznikne po jeho začátku a ve složce tahu není.
    FakeModel::swap([function () use ($company, $scene): Reply {
        Proposals::answer($company, Proposals::tradesman($company), $scene['proposal'], ['decision' => 'approve']);
        app(EventConsumers::class)->run();

        return ReplyTurns::silent();
    }]);

    Turns::run($company, $scene['room'], AssistantMode::Watcher);
    app(EventConsumers::class)->run();

    expect(BlockedResend::blockedEvent($company, $scene['message']))->not->toBeNull()
        ->and(judgedNotices($company))->toBe([])
        ->and(judgedFolder($company, $scene['room']))->toHaveCount(1);
});

it('s povolenou oblastí resend_message zprávu pošle a řemeslník dostane oznámení, co Bára udělala', function () {
    GrantedAreas::install(granted: true);

    $scene = judgedTurn(fn (Company $c, string $message) => [
        Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $message], id: 'call_resend'), Reply::withText('Hotovo.'),
    ]);

    expect(judgedFirstResult($scene['model']))->toBe([ResendMessageTool::RESENT, false])
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(judgedNotices($scene['company']))->toBe(['Zákazník mezitím napsal; podle toho, co napsal, jsem mu tu zprávu znovu zařadila k odeslání.']);
});

/** Vymyšlené id zprávy pro test chyby. */
function judgedUnknownId(): string
{
    BlindFake::knows($id = (string) Str::uuid7(), 'test chyby: id zprávy, nad kterou úsudek nečeká (vymyšlené), v promptu není; fake ho posílá schválně');

    return $id;
}

it('zpráva, nad kterou úsudek nečeká, nebo prázdný důvod: chyba nástroje a zpráva zůstane, jak je', function (string $tool, Closure $input, string $error) {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        // Tah skončí vrácením se později, ne mlčením: mlčení by úsudek uzavřelo oznámením (`UnjudgedResendNotice`).
        Reply::withToolCall($tool, $input($message), id: 'call_wrong'), Reply::withToolCall(RevisitAtTool::NAME, ['when' => '2026-11-03T12:00:00+01:00', 'reason' => 'waiting_for_customer'], id: 'call_revisit'),
    ]);

    expect(judgedFirstResult($scene['model']))->toBe([$error, true])
        ->and(judgedDecisions($scene['company'])[0][0])->toBe('revisit')
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedFolder($scene['company'], $scene['room']))->toHaveCount(1)
        ->and(judgedNotices($scene['company']))->toBe([]);
})->with([
    'poslat cizí ID' => [ResendMessageTool::NAME, fn (string $message) => ['message_id' => judgedUnknownId()], JudgedMessages::NOT_PENDING],
    'stáhnout cizí ID' => [WithdrawMessageTool::NAME, fn (string $message) => ['message_id' => judgedUnknownId(), 'reason' => 'Už ji má.'], JudgedMessages::NOT_PENDING],
    'stáhnout bez důvodu' => [WithdrawMessageTool::NAME, fn (string $message) => ['message_id' => $message, 'reason' => '   '], WithdrawMessageTool::EMPTY_REASON],
]);

it('tah přejde přes tvrdý strop útraty: resend_message zprávu nezařadí a mlčení úsudek uzavře oznámením', function () {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        function (Prompt $prompt) use ($c, $message): Reply {
            CompanySpends::spentToday($c, 300);

            return Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $message], id: 'call_resend');
        },
        ReplyTurns::silent(),
    ]);

    // Tah skončí mlčením, takže úsudek uzavře oznámení jako u každého mlčení; konzument nesmí tiše spadnout
    // (`EventConsumers` výjimku spolkne a zapíše jen selhání kurzoru).
    expect(judgedFirstResult($scene['model']))->toBe([ResendMessageTool::OVER_CAP, true])
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedNotices($scene['company']))->toBe(['Zákazník mezitím napsal, tak jsem mu tu zprávu znovu neposlala. Čeká na tvoje slovo: když ji chceš poslat, napiš mu po svém.'])
        ->and(judgedFolder($scene['company'], $scene['room']))->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('event_consumers')->where('name', app(UnjudgedResendNotice::class)->name())->value('failures'))->toBe(0);
});

it('obnovené volání se stejným klíčem vrátí původní výsledek: druhý pokus ani druhý krok nevznikne', function (string $tool, array $input, string $result) {
    $company = Companies::create('Hájek podlahy');
    ['message' => $message, 'room' => $room] = BlockedResend::approved($company);
    Outbound::at('2026-11-03 10:20');

    $outputs = judgedReplay($company, $room, $tool, ['message_id' => $message, ...$input]);
    $withdrawSteps = array_filter(Outbound::steps($company), fn ($step) => ($step->result['tool'] ?? null) === WithdrawMessageTool::NAME);

    expect($outputs)->toBe([$result, $result])
        ->and(Outbound::message($company, $message)->attempt)->toBe($tool === ResendMessageTool::NAME ? 2 : 1)
        ->and($withdrawSteps)->toHaveCount($tool === WithdrawMessageTool::NAME ? 1 : 0);
})->with([
    'poslat' => [ResendMessageTool::NAME, [], ResendMessageTool::RESENT],
    'stáhnout' => [WithdrawMessageTool::NAME, ['reason' => 'Už ji má.'], WithdrawMessageTool::WITHDRAWN],
]);

it('zákazník napíše mezi začátkem tahu a resend_message: souhlas platí jen k začátku tahu, zpráva neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    ['message' => $message, 'room' => $room] = BlockedResend::approved($company);
    // Tah začal v 10:20 (`Turns::finished` by vzal skutečné hodiny databáze, ne zastavené hodiny scény).
    $turnId = (string) Str::uuid7();
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => $turnId, 'company_id' => $company->id, 'mode' => AssistantMode::Watcher->value, 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'done',
        'created_at' => Outbound::at('2026-11-03 10:20')->toIso8601String(),
    ]);
    Outbound::at('2026-11-03 10:21');
    Outbound::write($company, ['room' => $room, 'input' => '', 'person' => (string) Outbound::roomPerson($company, $room)], 'email');

    expect(judgedCall($company, $turnId, $room, ResendMessageTool::NAME, ['message_id' => $message]))->toStartWith(ResendMessageTool::RESENT)
        ->and(Outbound::message($company, $message))->attempt->toBe(2)->status_reason->toBe('customer_wrote')
        ->and(TestTransport::$sent)->toHaveCount(1);
});

it('resend_message se zprávou z jiné místnosti téže firmy: chyba nástroje a cizí úsudek čeká dál', function () {
    $company = Companies::create('Hájek podlahy');
    $other = BlockedResend::approved($company);
    BlindFake::knows($other['message'], 'test chyby: zpráva jiné místnosti, kterou složka této místnosti neukazuje; fake ji posílá schválně');
    $room = Outbound::customer($company, 'email', '+420731000222')['room'];
    Outbound::at('2026-11-03 10:20');
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-03'));
    $model = FakeModel::swap([
        Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $other['message']], id: 'call_foreign'),
        Reply::withToolCall(RevisitAtTool::NAME, ['when' => '2026-11-03T12:00:00+01:00', 'reason' => 'waiting_for_customer'], id: 'call_revisit'),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);
    app(EventConsumers::class)->run();

    expect(judgedFirstResult($model))->toBe([JudgedMessages::NOT_PENDING, true])
        ->and(Outbound::message($company, $other['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedFolder($company, $other['room']))->toHaveCount(1);
});

it('konzument mlčení proběhne nad touž událostí znovu: oznámení zůstane jedno', function () {
    $scene = judgedTurn(fn () => [ReplyTurns::silent()]);
    $company = $scene['company'];
    $seq = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'assistant.decision_recorded')->orderByDesc('seq')->value('seq'));

    CompanyContext::run($company->id, fn () => DB::transaction(fn () => app(UnjudgedResendNotice::class)->handle(app(EventLog::class)->find((int) $seq))));

    expect(judgedNotices($company))->toHaveCount(1)
        ->and(judgedFolder($company, $scene['room']))->toBe([]);
});
