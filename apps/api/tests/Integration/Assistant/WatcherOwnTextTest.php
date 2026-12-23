<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\WatcherDelivery;
use App\Domain\Assistant\Modes\Watcher\Writing\WatcherWriting;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Vlastní text zákazníkovi z myšlení po kontrole tvrzení (#1281 A2, ADR 0044; zakladatel 21. 11. 2026: „Odejde sama,
 * stopa v deníku (Recommended)“), šev 3 s fake modelem nad podnětem místnosti a šev 1 přes skutečné odchozí zprávy
 * (fronta, plánovač, hodiny databáze). Odpovědi fake modelu jdou v pořadí volání: tah, kontrola, tah…
 *
 * | Situace | Výsledek |
 * |---|---|
 * | vlastní text bez tvrzení, kontrola nic nenašla | jedna zpráva s původem `assistant` a oblastí, kterou Bára označila, bez karty, rozhodnutí `acted`; řemeslník dostane oznámení s textem (výchozí dohoda „udělá a dá vědět“, #2023); po odeslání oznámení AI a krok v deníku |
 * | kontrola najde slib bez opory, druhý pokus taky | nic neodejde, pokusy došly a tah pokračuje: otázka řemeslníkovi projde, třetí volání už ke kontrole nejde |
 * | nález a opravený druhý pokus | odejde jen opravená zpráva |
 * | formální chyba (prázdný text), nález a opravený pokus | odejde: formální chyba pokus na nález nespotřebuje (#1716) |
 * | dvě formální chyby | pokusy došly i bez nálezu, kontrola se nevolá |
 * | volání s tvrzeními nebo bez textu | odmítnuto (brána podle schématu, prázdný text nástroj), kontrola se nevolá |
 * | „mluvím jen já“ | odmítnuto bez kontroly, zákazníkovi nic |
 * | „mluvím jen já“ zapnuté až po zařazení | zpráva se stáhne (`silent_mode`) |
 * | čtvrtá zahájená zpráva dne | zpráva se stáhne (`initiated_limit`), řemeslník dostane otázku |
 * | zpráva ve 20:00 | čeká ve frontě na okno firmy; oznámení řemeslníkovi říká, že odejde s oknem zpráv (přes den, že napsala) |
 * | zákaz kontaktu | odmítnuto bez kontroly (`REFUSED`), tah pokračuje |
 * | u zákazníka platí dohoda o zprávách „zeptej se“ (vedle výchozí pro firmu) | dohoda zákazníka vyhrává: karta se zněním, zákazníkovi nic (#2023, #1281 A4) |
 * | zákaz kontaktu zapsaný až mezi kontrolou a předáním | odchozí zprávy text odmítnou (`NOT_SENT`), tah pokračuje |
 * | obnovený tah přehraje volání, které kontrola zamítla | kontrola se neplatí podruhé, model dostane výzvu k přepsání |
 * | subjekt bez zákazníka (firma) | odmítnuto bez kontroly (`NO_CUSTOMER`) |
 * | místnost zákazníka bez příchozí zprávy, se zapsaným číslem | projde ke kontrole a zařadí se na zapsaný kontakt (#1936; doručení hlídá `WatcherFirstMessageTest`) |
 * | vlastní text a šablona v jedné odpovědi | druhé volání odmítne brána, odejde jedna zpráva |
 * | po vlastním textu šablona, po šabloně vlastní text (týž tah) | druhá neodejde (`ALREADY_SENT`), kontrola se nevolá |
 * | tah spadne po zařazení zprávy a obnoví se | jedna zpráva, kontrola podruhé neběží |
 *
 * Tvrdý strop útraty hlídá `WatcherSpendingCapTest`, seznam nástrojů režimu `ToolCatalogTest`. „Teď“ je pondělí
 * 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

const OWN_TEXT = 'Poslal jste už ty fotky koupelny? Bez nich to pan Hájek nenacení.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms');
    // Výchozí dohoda nové firmy: zprávy, které Bára zahajuje sama, smí (#2023).
    Rules::messagesDefault($this->company);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností `$room` s odpověďmi `$replies` (tah i kontrola v pořadí volání); vrátí model. @param list<Reply|Closure(Prompt): Reply> $replies */
function ownTextThought(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

function ownText(string $text = OWN_TEXT, string $id = 'call_write', string $topic = 'messages'): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['text' => $text, 'topic' => $topic], id: $id);
}

function askTradesman(): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník neposlal fotky, mám mu slíbit, že se stavíš?'], id: 'call_ask');
}

/** @return list<Prompt> kontrolní volání zahajované zprávy */
function ownTextChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** @return list<RoomMessage> odchozí zprávy místnosti bez šablony */
function ownTextMessages(Company $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === null));
}

/** @return list<string> texty karet druhu oznámení (`notice`) ve firmě */
function ownTextNotices(Company $company): array
{
    return array_values(array_map(fn ($card) => $card->payload['text'] ?? null, array_filter(Outbound::proposals($company), fn ($card) => $card->type === 'notice')));
}

/** @return list<DecisionKind> */
function ownTextDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->map(fn (AssistantDecision $decision) => $decision->kind)->all());
}

it('vlastní text bez tvrzení projde kontrolou a odejde sám: původ assistant, bez karty, řemeslník oznámení, oznámení AI a krok v deníku', function () {
    $model = ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses()]);

    [$queued] = ownTextMessages($this->company, $this->customer['room']);
    $checks = ownTextChecks($model);
    expect(ownTextMessages($this->company, $this->customer['room']))->toHaveCount(1)
        ->and($queued->body)->toBe(OWN_TEXT)
        ->and($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($queued->allowed_when_silent)->toBeFalse()
        ->and($queued->topic)->toBe('messages')
        ->and($checks)->toHaveCount(1)
        ->and(ReplyTurns::checkInput($checks[0]))->toMatchArray(['reply' => OWN_TEXT, 'claims' => [], 'topic' => 'messages'])
        ->and(ownTextNotices($this->company))->toBe([sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::SENT), OWN_TEXT)])
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Acted]);

    Outbound::dispatch('2026-11-09 10:05');
    app(EventConsumers::class)->run();
    $sent = Outbound::message($this->company, $queued->id);
    $steps = array_values(array_filter(Outbound::steps($this->company), fn ($step) => ($step->result['message_id'] ?? null) === $queued->id));

    expect($sent->status)->toBe(OutboundStatus::Sent)
        ->and($sent->body)->toStartWith(AiDisclosure::text(app(CustomerPersonas::class)->of($this->company->id)))
        ->and($sent->body)->toEndWith(OWN_TEXT)
        ->and($steps)->toHaveCount(1)
        ->and($steps[0]->result)->toMatchArray(['initiated_by' => 'assistant', 'status' => 'sent'])
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($this->company)))->toBe(['notice']);
});

it('slib bez opory neodejde: po druhém nálezu pokusy došly, tah pokračuje otázkou řemeslníkovi a třetí volání už ke kontrole nejde', function () {
    $model = ownTextThought($this->company, $this->customer['room'], [
        ownText('Pan Hájek se vám ozve do pátku.', 'call_a'), ReplyTurns::checkFinds('Pan Hájek se vám ozve do pátku.'),
        ownText('Pan Hájek se vám určitě ozve.', 'call_b'), ReplyTurns::checkFinds('Pan Hájek se vám určitě ozve.'),
        ownText('Ozve se vám zítra.', 'call_c'),
        askTradesman(),
        Reply::withText('Zeptala jsem se.'),
    ]);

    $results = ReplyTurns::results($model);
    expect($results[0][0])->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „Pan Hájek se vám ozve do pátku.“')
        ->and($results[0][1])->toBeTrue()
        ->and($results[1][0])->toStartWith(WriteCustomerTool::NO_ATTEMPTS)
        ->and($results[2][0])->toStartWith(WriteCustomerTool::NO_ATTEMPTS)
        ->and($results[3][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(ownTextChecks($model))->toHaveCount(2)
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([])
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($this->company)))->toBe(['question'])
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Acted]);
});

it('nález a opravený druhý pokus: odejde jen opravená zpráva', function () {
    $model = ownTextThought($this->company, $this->customer['room'], [
        ownText('Pošlete prosím fotky, pan Hájek přijede ve čtvrtek.', 'call_a'), ReplyTurns::checkFinds('pan Hájek přijede ve čtvrtek'),
        ownText(OWN_TEXT, 'call_b'), ReplyTurns::checkPasses(),
    ]);

    expect(array_map(fn (RoomMessage $message) => $message->body, ownTextMessages($this->company, $this->customer['room'])))->toBe([OWN_TEXT])
        ->and(ownTextChecks($model))->toHaveCount(2)
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Acted]);
});

it('formální chyba pokus na nález nespotřebuje: prázdný text, nález a opravená zpráva odejde (#1716)', function () {
    $model = ownTextThought($this->company, $this->customer['room'], [
        ownText('  ', 'call_a'),
        ownText('Pošlete prosím fotky, pan Hájek přijede ve čtvrtek.', 'call_b'), ReplyTurns::checkFinds('pan Hájek přijede ve čtvrtek'),
        ownText(OWN_TEXT, 'call_c'), ReplyTurns::checkPasses(),
    ]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WriteCustomerTool::EMPTY)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith('Zpráva neodešla, tohle v ní nemá oporu')
        ->and(array_map(fn (RoomMessage $message) => $message->body, ownTextMessages($this->company, $this->customer['room'])))->toBe([OWN_TEXT])
        ->and(ownTextChecks($model))->toHaveCount(2);
});

it('formální chyby mají vlastní strop: po druhé pokusy došly, třetí volání ke kontrole nejde a tah pokračuje (#1716)', function () {
    $model = ownTextThought($this->company, $this->customer['room'], [
        ownText('  ', 'call_a'), ownText(' ', 'call_b'), ownText(OWN_TEXT, 'call_c'),
        askTradesman(), Reply::withText('Zeptala jsem se.'),
    ]);

    $results = ReplyTurns::results($model);
    expect($results[0][0])->toStartWith(WriteCustomerTool::EMPTY)
        ->and($results[1][0])->toStartWith(WriteCustomerTool::NO_ATTEMPTS)
        ->and($results[2][0])->toStartWith(WriteCustomerTool::NO_ATTEMPTS)
        ->and(ownTextChecks($model))->toBe([])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([]);
});

it('volání mimo kontrakt části A2 neodejde a kontrola se nevolá', function (array $input, string $refusal) {
    $model = ownTextThought($this->company, $this->customer['room'], [Reply::withToolCall(WriteCustomerTool::NAME, $input, id: 'call_write'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith($refusal)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ownTextChecks($model))->toBe([])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([]);
})->with([
    's tvrzeními (schéma je nemá)' => [['text' => 'Přijedeme {claim:1}.', 'topic' => 'appointments', 'claims' => [['kind' => 'appointment', 'appointment_id' => 'x']]], ToolInputStep::INVALID_INPUT],
    'prázdný text' => [['text' => '  ', 'topic' => 'messages'], WriteCustomerTool::EMPTY],
]);

it('člověk v režimu „mluvím jen já“: vlastní text odmítnutý bez kontroly, otázka řemeslníkovi projde', function () {
    Outbound::silent($this->company, $this->customer['person']);

    $model = ownTextThought($this->company, $this->customer['room'], [ownText(), askTradesman(), Reply::withText('Zeptala jsem se.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TemplateGuards::SILENT)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(ownTextChecks($model))->toBe([])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([]);
});

it('vlastní text čeká na ráno a řemeslník zapne „mluvím jen já“: ráno se stáhne', function () {
    Outbound::at('2026-11-09 21:00');
    ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses()]);
    [$queued] = ownTextMessages($this->company, $this->customer['room']);

    Outbound::silent($this->company, $this->customer['person']);
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::SILENT_MODE);
});

it('čtvrtá zahájená zpráva dne: vlastní text se stáhne a řemeslník dostane otázku ke stropu', function () {
    foreach (range(1, 3) as $ignored) {
        Outbound::send($this->company, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses()]);
    [$queued] = ownTextMessages($this->company, $this->customer['room']);
    Outbound::dispatch('2026-11-09 10:05');
    app(EventConsumers::class)->run();
    $limit = array_values(array_filter(Outbound::proposals($this->company), fn ($proposal) => ($proposal->payload['kind'] ?? null) === 'initiated_limit'));

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')
        ->and($limit)->toHaveCount(1)
        ->and($limit[0]->payload['withdrawal']['message_id'])->toBe($queued->id);
});

it('vlastní text ve 20:00: zpráva čeká ve frontě na okno firmy a oznámení řemeslníkovi říká, že odejde s oknem zpráv', function () {
    $evening = Outbound::at('2026-11-09 20:00');

    ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses()]);
    [$queued] = ownTextMessages($this->company, $this->customer['room']);

    expect($queued->status)->toBe(OutboundStatus::Queued)
        ->and($queued->held_until?->greaterThan($evening))->toBeTrue()
        ->and(ownTextNotices($this->company))->toBe([sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::NOTICE), OWN_TEXT)]);
});

it('zákazník se zákazem kontaktu: vlastní text odmítnutý bez kontroly, tah pokračuje a zákazník nic nedostane', function () {
    expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer['person'], true))->ok())->toBeTrue();

    $model = ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TemplateGuards::REFUSED)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ownTextChecks($model))->toBe([])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([])
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Silent]);
});

it('vlastní text a šablona v jedné odpovědi: druhé volání odmítne brána a zákazník dostane jednu zprávu', function () {
    Proposals::question($this->company, $this->customer['room']);
    $write = new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['text' => OWN_TEXT, 'topic' => 'messages'], JSON_THROW_ON_ERROR));
    $template = new ToolCall('call_send', SendCustomerTemplateTool::NAME, json_encode(['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], JSON_THROW_ON_ERROR));

    ownTextThought($this->company, $this->customer['room'], [new Reply([$write, $template], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    expect(array_map(fn (RoomMessage $message) => $message->body, Outbound::outgoing($this->company, $this->customer['room'])))->toBe([OWN_TEXT])
        ->and(Turns::steps($this->company))->toContain('gate_decision:reject');
});

it('nejvýš jedna zpráva na tah i dohromady se šablonou: druhý nástroj v témž tahu neodešle a kontrola se nevolá', function (string $first) {
    Proposals::question($this->company, $this->customer['room']);
    $templateInput = ['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []];
    ownTextThought($this->company, $this->customer['room'], $first === WriteCustomerTool::NAME
        ? [ownText(), ReplyTurns::checkPasses()]
        : [Reply::withToolCall(SendCustomerTemplateTool::NAME, $templateInput, id: 'call_send')]);
    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->sole()->turn());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 9, 0), Actor::assistant($this->company->id));
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $second = $first === WriteCustomerTool::NAME
        ? app(SendCustomerTemplateTool::class)->run(new ToolCall('call_again', SendCustomerTemplateTool::NAME, json_encode($templateInput, JSON_THROW_ON_ERROR)), $run)
        : app(WriteCustomerTool::class)->run(new ToolCall('call_again', WriteCustomerTool::NAME, json_encode(['text' => OWN_TEXT], JSON_THROW_ON_ERROR)), $run);

    expect($second->text)->toBe(SendCustomerTemplateTool::ALREADY_SENT)
        ->and($second->isError)->toBeTrue()
        ->and($second->reply)->toBeNull()
        ->and($second->template)->toBeNull()
        ->and($model->prompts())->toBe([])
        ->and(app(WatcherDelivery::class)->sent($turn))->toBeTrue()
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toHaveCount(1);
})->with(['nejdřív vlastní text' => WriteCustomerTool::NAME, 'nejdřív šablona' => SendCustomerTemplateTool::NAME]);

it('tah spadne po zařazení zprávy a obnoví se: zákazník dostane jednu zprávu a kontrola podruhé neběží', function () {
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses()]))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $resumed = FakeModel::swap([]);
    Turns::run($this->company, $this->customer['room'], AssistantMode::Watcher);

    expect(ownTextMessages($this->company, $this->customer['room']))->toHaveCount(1)
        ->and($resumed->prompts())->toBe([])
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Acted]);
});

it('dohoda o zprávách „zeptej se“ u zákazníka vedle výchozí: vlastní text čeká na souhlas a zákazník nic nedostane (#2023)', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->customer['person'], Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    $model = ownTextThought($this->company, $this->customer['room'], [ownText(), ReplyTurns::checkPasses(), Reply::withText('Čeká to na něj.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WatcherWriting::PENDING)
        ->and(ownTextChecks($model))->toHaveCount(1)
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([])
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($this->company)))->toBe(['approval'])
        ->and(ownTextDecisions($this->company))->toBe([DecisionKind::Acted]);
});

it('zákaz kontaktu zapsaný až mezi kontrolou a předáním: odchozí zprávy text odmítnou a tah pokračuje', function () {
    $refuse = function (): Reply {
        expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer['person'], true))->ok())->toBeTrue();

        return ReplyTurns::checkPasses();
    };

    $model = ownTextThought($this->company, $this->customer['room'], [ownText(), $refuse, ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(Str::before(WatcherDelivery::NOT_SENT, '%s'))
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([]);
});

it('obnovený tah přehraje volání, které kontrola zamítla: kontrola se neplatí podruhé a text neprojde', function () {
    ownTextThought($this->company, $this->customer['room'], [ownText('Pan Hájek se vám ozve do pátku.'), ReplyTurns::checkFinds('ozve do pátku'), ReplyTurns::silent()]);
    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(WriteCustomerTool::NAME);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $replayed = app(WriteCustomerTool::class)->run(new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['text' => 'Pan Hájek se vám ozve do pátku.'], JSON_THROW_ON_ERROR)), new ToolRun($turn, $key, Actor::assistant($this->company->id)));

    expect($replayed->isError)->toBeTrue()
        ->and($replayed->text)->toStartWith('Zpráva neodešla, přepiš ji')
        ->and($replayed->reply)->toBeNull()
        ->and($model->prompts())->toBe([])
        ->and(Outbound::outgoing($this->company, $this->customer['room']))->toBe([]);
});

it('subjekt bez zákazníka (firma): vlastní text odmítnutý bez kontroly', function () {
    $turn = app(TurnJournal::class)->start($this->company->id, AssistantMode::Watcher, CueSubject::COMPANY, $this->company->id, null, null, 'test', CueStart::TRIGGER)
        ?? throw new LogicException('Tah nad firmou nevznikl.');
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $outcome = app(WriteCustomerTool::class)->run(new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['text' => OWN_TEXT], JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistant($this->company->id)));

    expect($outcome->text)->toBe(WriteCustomerTool::NO_CUSTOMER)
        ->and($outcome->isError)->toBeTrue()
        ->and($model->prompts())->toBe([]);
});

it('místnost zákazníka bez příchozí zprávy, se zapsaným číslem: vlastní text jde ke kontrole a na zapsaný kontakt', function () {
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $this->customer['room'])->delete();
    $turn = app(TurnJournal::class)->start($this->company->id, AssistantMode::Watcher, CueSubject::ROOM, $this->customer['room'], null, null, 'test', CueStart::TRIGGER)
        ?? throw new LogicException('Tah nad místností nevznikl.');
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $outcome = app(WriteCustomerTool::class)->run(new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['text' => OWN_TEXT], JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistant($this->company->id)));

    expect(Outbound::roomPerson($this->company, $this->customer['room']))->toBe($this->customer['person'])
        ->and($outcome->text)->toBe(WriteCustomerTool::QUEUED)
        ->and($outcome->isError)->toBeFalse()
        ->and(ownTextChecks($model))->toHaveCount(1);
});
