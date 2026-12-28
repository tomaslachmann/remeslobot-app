<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Stops\InitiatedActs;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleTarget;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReminderOffer;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\MoneyTopicTemplate;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Vynucení dohody „nikdy nezahajuj“ (`never_initiate`, #260 část b1, řádek 1 tabulky testů). Věta řádku („Tchánovi
 * nikdy nepřipomínej“) je podle zakladatele špatný příklad (22. 11. 2026), test proto používá jednoznačnou dohodu:
 * zákaz zahajovat člověku zprávy v oblasti `money` (orchestrátor 22. 11. 2026). Pojistka myšlení (`TemplateGuards`)
 * zprávu odmítne předem a odchozí zprávy (`CustomerStop`) ji nezařadí ani nepřevezmou: kód `agreement_forbids`,
 * zákazníkovi nic. Šev 3 s fake modelem nad podnětem místnosti a šev 1 nad odchozími zprávami.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákaz zpráv o penězích (člověk), upomínka na fakturu (šablona s tématem `money`) na hranici odchozích zpráv | odmítnuto `agreement_forbids`, nic se nezařadí; při zákazu termínů se zařadí |
 * | zákaz zpráv o penězích (člověk), myšlení chce vlastním textem upomínku na fakturu s tématem `money` i `appointments` | `agreement_forbids` bez kontroly, zákazníkovi nic; otázka řemeslníkovi (`ask_for_decision`) projde |
 * | vlastní text s jakýmkoli tématem na hranici odchozích zpráv, zákaz peněz | odmítnut `agreement_forbids`, nic se nezařadí |
 * | vlastní text zařazený před zákazem peněz | při převzetí stažen s jakýmkoli tématem i bez něj; zpráva téma dál nese |
 * | šablona zařazená před zákazem peněz (téma `messages`) | odejde, šablonu drží jen zákaz jejího tématu |
 * | dohoda rozhoduje o tématu mimo seznam oblastí (review #1405 S1) | drží ho každý zákaz |
 * | po odmítnuté šabloně v témže tahu vlastní text (review #1398 B1) | i ten `agreement_forbids`, zákazníkovi nic |
 * | zákaz zpráv o penězích, myšlení připomene domluvený termín | zpráva odejde (téma šablony `appointments`) |
 * | zákaz zpráv o termínech, myšlení připomene domluvený termín | `agreement_forbids` |
 * | ostatní zprávy zakázané (oblast `messages`), upomínka přímo na hranici odchozích zpráv | odmítnuto `agreement_forbids`, nic se nezařadí |
 * | odpověď na to, co zákazník napsal sám | odejde, dohoda drží jen zahajované zprávy |
 * | každý původ zprávy pod dohodou firmy | zastaví jen `assistant` (`stoppedByAgreement`), odpověď, předání, „ověřím a ozvu se“ ani řemeslníka ne |
 * | zákaz pro roli zákazník | zahajovaná zpráva člověku s tou rolí odmítnuta |
 * | místnost bez člověka a dohoda firmy „nikdy nezahajuj“ | zahajovaná zpráva odmítnuta `agreement_forbids` |
 * | upomínka zařazená před dohodou | při převzetí stažená `agreement_forbids`, bez otázky řemeslníkovi |
 *
 * Téma vlastního textu (`topic`) označí Bára u `write_customer` (zakladatel 22. 11. 2026: „Bára oblast označí“); zpráva
 * bez tématu nebo s tématem mimo seznam oblastí se drží každým zákazem (orchestrátor 22. 11. 2026: „Při pochybnosti se zpráva zastaví“).
 * Vlastní text drží do karty schválení (#1281 A4) jakýkoli zákaz bez ohledu na označené téma (orchestrátor 23. 11. 2026,
 * `InitiatedActs::ownText()`): kontrola smíšenou zprávu na Haiku chytila jen v 1 ze 3 běhů (živý běh #1405).
 * Výklad: tabulka jmenuje `ask_tradesman`; ten je
 * jen v rozhovoru se zákazníkem, otázka řemeslníkovi z myšlení je `ask_for_decision`. Upomínka na hranici je testovací
 * šablona v oblasti zpráv bez tvrzení (`ReminderTemplate`); skutečnou připomínku faktury (#53) se zákazem peněz hlídá
 * `WatcherInvoiceReminderTest`. „Teď“ je pondělí 9. 11. 2026 10:00 (myšlení), úterý
 * 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

/** Kanonická věta zákazu peněz, kterou skládá druh z parametrů (#260 b3); věta volajícího se nepoužije. */
const MONEY_BAN = 'Sama nezahajuj zprávy o penězích.';

const OTHER_BAN = 'Sama nezahajuj zprávy o ostatním.';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    RecordingOutbound::reset();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Scéna termínu, kde zákazník má zákaz zahajovaných zpráv v oblasti `$area`. */
function bannedScene(string $area): Appointments
{
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => $area]);

    return $scene;
}

/**
 * Firma a zákazník, který napsal SMS, nad skutečnou frontou odchozích zpráv.
 *
 * @return array{Company, array{room: string, input: string, person: string}}
 */
function outboxCustomer(): array
{
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');

    return [$a, $customer];
}

/** Myslící tah nad místností zákazníka scény s odpověďmi `$replies`; vrátí model. */
function bannedThought(Appointments $scene, Reply ...$replies): FakeModel
{
    WatcherThoughts::cue($scene);
    $model = FakeModel::swap($replies);
    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);

    return $model;
}

/** @return list<string> typy karet z tahu */
function bannedCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->pluck('type')->all());
}

/** @return list<Prompt> kontrolní volání zahajované zprávy */
function bannedChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

const INVOICE_REMINDER = 'Dobrý den, připomínám nezaplacenou fakturu za podlahu.';

it('upomínka na fakturu na hranici: zákaz peněz ji odmítne agreement_forbids, zákaz termínů ji pustí', function (string $area, ?string $code, int $queued) {
    [$a, $customer] = outboxCustomer();
    app()->tag([MoneyTopicTemplate::class], RoomsServiceProvider::TEMPLATES);
    app()->forgetInstance(MessageTemplates::class);
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => $area]);

    $result = Outbound::send($a, $customer['room'], new MoneyTopicTemplate, InitiatedBy::Assistant, $customer['input']);

    expect($result->data['code'] ?? null)->toBe($code)
        ->and(Outbound::outgoing($a, $customer['room']))->toHaveCount($queued);
})->with([
    'zákaz peněz' => ['money', ClaimMessage::AGREEMENT_FORBIDS, 0],
    'zákaz termínů' => ['appointments', null, 1],
]);

it('myšlení chce upomínku na fakturu vlastním textem: agreement_forbids s jakýmkoli tématem, bez kontroly, zákazníkovi nic a otázka řemeslníkovi projde', function (string $topic) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = bannedScene('money');

    $model = bannedThought($scene,
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => INVOICE_REMINDER, 'topic' => $topic], id: 'call_write'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Pan Novák pořád nezaplatil fakturu, mám mu ji připomenout?'], id: 'call_ask'),
        Reply::withText('Hotovo.'),
    );

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, MONEY_BAN), true])
        ->and(ReplyTurns::results($model)[0][0])->not->toContain(AskForDecisionTool::NAME)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(bannedChecks($model))->toBe([])
        ->and(bannedCards($scene))->toBe(['question'])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with([
    'téma money' => ['money'],
    'téma appointments (smíšená zpráva, orchestrátor 23. 11. 2026)' => ['appointments'],
]);

it('vlastní text na hranici odchozích zpráv: zákaz peněz ho odmítne s jakýmkoli tématem, téma šablony ne', function (?string $topic) {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    $result = app(CustomerOutbox::class)->send(Actor::assistant($a->id), $customer['room'], (new CheckedReply(INVOICE_REMINDER, topic: $topic))->initiated(), InitiatedBy::Assistant, 'test:'.$topic, $customer['input']);

    expect($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
})->with([
    'téma appointments' => ['appointments'],
    'téma messages' => ['messages'],
]);

it('vlastní text zařazený před zákazem peněz: převzetí ho stáhne s jakýmkoli tématem i bez něj', function (?string $area, string $outcome) {
    [$a, $customer] = outboxCustomer();
    $content = (new CheckedReply(INVOICE_REMINDER, topic: $area))->initiated();
    $queued = app(CustomerOutbox::class)->send(Actor::assistant($a->id), $customer['room'], $content, InitiatedBy::Assistant, 'test:'.($area ?? 'none'), $customer['input']);
    $message = Outbound::queued($a, $queued);
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($message->topic)->toBe($area)
        ->and($claim->data['outcome'] ?? null)->toBe($outcome);
})->with([
    'oblast peněz' => ['money', 'withdrawn'],
    'oblast termínů (orchestrátor 23. 11. 2026)' => ['appointments', 'withdrawn'],
    'bez oblasti' => [null, 'withdrawn'],
    'oblast mimo seznam' => ['warranty', 'withdrawn'],
]);

it('šablona zařazená před zákazem peněz se řídí svým tématem: převzetí ji pustí', function () {
    [$a, $customer] = outboxCustomer();
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($message->topic)->toBe('messages')
        ->and($claim->data['outcome'] ?? null)->toBe('dispatching');
});

it('téma mimo seznam oblastí drží každý zákaz (review #1405 S1)', function () {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    $forbidding = fn (?string $topic) => CompanyContext::run($a->id, fn () => app(NeverInitiateRules::class)->forbidding(RuleTarget::forCustomer(RoomCustomer::person($customer['room'])), $topic)?->sentence);

    expect([$forbidding('warranty'), $forbidding(null), $forbidding('appointments')])->toBe([MONEY_BAN, MONEY_BAN, null]);
});

it('po odmítnuté šabloně v témže tahu neodejde ani vlastní text (review #1398 B1)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ReminderOffer::register();
    $scene = bannedScene('messages');

    $model = bannedThought($scene,
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => []], id: 'call_reminder'),
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, připomínám nabídku na podlahu.', 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::silent('agreement_forbids'),
    );

    expect(array_slice(ReplyTurns::results($model), 0, 2))->toBe([[sprintf(TemplateGuards::AGREEMENT, OTHER_BAN), true], [sprintf(TemplateGuards::AGREEMENT, OTHER_BAN), true]])
        ->and(bannedChecks($model))->toBe([])
        ->and(bannedCards($scene))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('připomenutí domluveného termínu podle tématu šablony: zákaz peněz ho pustí, zákaz termínů ne', function (string $area, array $sent) {
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = bannedScene($area);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    bannedThought($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'), ReplyTurns::silent());

    expect(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe($sent);
})->with([
    'zákaz peněz' => ['money', [TomorrowConfirmTemplate::NAME]],
    'zákaz termínů' => ['appointments', []],
]);

it('ostatní zprávy zakázané: upomínka na hranici odchozích zpráv: odmítnuto agreement_forbids, nic se nezařadí', function () {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    $result = Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
});

it('odpověď na to, co zákazník napsal sám, dohoda nedrží', function () {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('dohodu drží jen původ, který Bára zahajuje sama (stoppedByAgreement)', function () {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    $origins = app(MessageOrigins::class);

    $stopped = CompanyContext::run($a->id, fn () => array_map(fn (InitiatedBy $by) => CustomerStop::agreement($origins->of($by), app(InitiatedActs::class)->composed($customer['room'], null, null))?->reason, InitiatedBy::cases()));

    expect(array_combine(array_map(fn (InitiatedBy $by) => $by->value, InitiatedBy::cases()), $stopped))
        ->toEqual(['assistant' => ClaimMessage::AGREEMENT_FORBIDS, 'tradesman' => null, 'reply' => null, 'handoff' => null, 'reply_pending' => null]);
});

it('zákaz pro roli zákazník drží zahajovanou zprávu člověku s tou rolí', function () {
    [$a, $customer] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'role', 'customer', Rules::COMPOSED, ['forbids' => true]);

    $result = Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']);

    expect($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
});

it('místnost bez člověka: dohoda firmy „nikdy nezahajuj“ zahajovanou zprávu odmítne', function () {
    [$a] = outboxCustomer();
    Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    $received = Rooms::sms($a, null, 'Kolik stojí podlaha?');

    $result = Outbound::send($a, (string) $received->roomId, new ReminderTemplate, InitiatedBy::Assistant, (string) $received->messageId);

    expect($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, (string) $received->roomId))->toBe([]);
});

it('upomínka zařazená před dohodou se při převzetí stáhne bez otázky řemeslníkovi', function () {
    [$a, $customer] = outboxCustomer();
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => ClaimMessage::AGREEMENT_FORBIDS, 'ask' => null])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::proposals($a))->toBe([])
        ->and(Outbound::sms())->toBe([]);
});
