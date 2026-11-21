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
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ResendJudgment\JudgedMessages;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
 * | mlčení modelu, záloha `no_decision` | zpráva neodejde, řemeslník dostane jedno oznámení, že čeká na jeho slovo |
 * | zpráva, nad kterou úsudek nečeká, prázdný důvod | chyba nástroje, nic se nestane |
 * | tah přejde přes tvrdý strop | `resend_message` zprávu nezařadí |
 * | obnovené volání (stejný klíč) | původní výsledek, druhý pokus ani druhý krok nevznikne |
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
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->findOrFail($turnId))->turn();
    $actor = Actor::assistant($company->id)->under(VerdictCeiling::gate(Verdict::Execute, Outbound::roomPerson($company, $room), false));
    $run = new ToolRun($turn, TurnKey::call($turnId, 1, 0), $actor);
    $call = new ToolCall('call_replay', $tool, json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $module = app(TurnTools::class)->get($tool);

    return [$module->run($call, $run)->text, $module->run($call, $run)->text];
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
    $queued = Outbound::message($company, $message);

    Outbound::dispatch('2026-11-03 10:21');

    expect(judgedFirstResult($scene['model']))->toBe([ResendMessageTool::RESENT, false])
        ->and($queued)->status->toBe(OutboundStatus::Queued)->attempt->toBe(2)
        ->and($queued->dispatch_after?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(Outbound::message($company, $message))->status->toBe(OutboundStatus::Sent)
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
        ->and(array_map(fn ($step) => [$step->kind, $step->result], $withdrawn))->toBe([[StepKind::Discarded, [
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
        ->and(TestTransport::$sent)->toHaveCount(1);
})->with([
    'stay_silent' => [[ReplyTurns::silent()]],
    'no_decision' => [[Reply::withText('Hmm.'), ReplyTurns::forcedFails()]],
]);

it('zpráva, nad kterou úsudek nečeká, nebo prázdný důvod: chyba nástroje a zpráva zůstane, jak je', function (string $tool, Closure $input, string $error) {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        Reply::withToolCall($tool, $input($message), id: 'call_wrong'), ReplyTurns::silent(),
    ]);

    expect(judgedFirstResult($scene['model']))->toBe([$error, true])
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedFolder($scene['company'], $scene['room']))->toHaveCount(1);
})->with([
    'poslat cizí ID' => [ResendMessageTool::NAME, fn (string $message) => ['message_id' => (string) Str::uuid7()], JudgedMessages::NOT_PENDING],
    'stáhnout cizí ID' => [WithdrawMessageTool::NAME, fn (string $message) => ['message_id' => (string) Str::uuid7(), 'reason' => 'Už ji má.'], JudgedMessages::NOT_PENDING],
    'stáhnout bez důvodu' => [WithdrawMessageTool::NAME, fn (string $message) => ['message_id' => $message, 'reason' => '   '], WithdrawMessageTool::EMPTY_REASON],
]);

it('tah přejde přes tvrdý strop útraty: resend_message zprávu nezařadí', function () {
    $scene = judgedTurn(fn (Company $c, string $message) => [
        function (Prompt $prompt) use ($c, $message): Reply {
            CompanySpends::spentToday($c, 300);

            return Reply::withToolCall(ResendMessageTool::NAME, ['message_id' => $message], id: 'call_resend');
        },
        ReplyTurns::silent(),
    ]);

    expect(judgedFirstResult($scene['model']))->toBe([ResendMessageTool::OVER_CAP, true])
        ->and(Outbound::message($scene['company'], $scene['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(judgedFolder($scene['company'], $scene['room']))->toHaveCount(1);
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
