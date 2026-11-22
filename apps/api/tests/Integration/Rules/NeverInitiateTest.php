<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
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
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Vynucení dohody „nikdy nezahajuj“ (`never_initiate`, #260 část b1, řádek 1 tabulky testů). Pojistka myšlení
 * (`TemplateGuards`) zprávu odmítne předem a odchozí zprávy (`CustomerStop`) ji nezařadí ani nepřevezmou: kód
 * `agreement_forbids`, zákazníkovi nic. Šev 3 s fake modelem nad podnětem místnosti a šev 1 nad odchozími zprávami.
 * Upomínka je testovací šablona v oblasti zpráv (`ReminderOffer`, TODO(#53)).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Tchánovi nikdy nepřipomínej“ (člověk, oblast `messages`), myšlení chce upomínku tchánovi | `agreement_forbids`, zákazníkovi nic, karta nevznikne; otázka řemeslníkovi (`ask_for_decision`) projde |
 * | totéž, myšlení připomene tchánovi domluvený termín (neutrální šablona) | dohoda oblasti zpráv ji nedrží, zpráva odejde |
 * | upomínka tchánovi přímo na hranici odchozích zpráv | odmítnuto `agreement_forbids`, nic se nezařadí |
 * | odpověď tchánovi na to, co napsal sám | odejde, dohoda drží jen zahajované zprávy |
 * | místnost bez člověka a dohoda firmy „nikdy nezahajuj“ | zahajovaná zpráva odmítnuta `agreement_forbids` |
 * | upomínka zařazená před dohodou | při převzetí stažená `agreement_forbids`, bez otázky řemeslníkovi |
 *
 * Výklad: tabulka jmenuje `ask_tradesman`; ten je jen v rozhovoru se zákazníkem, otázka řemeslníkovi z myšlení je
 * `ask_for_decision`. „Teď“ je pondělí 9. 11. 2026 10:00 (myšlení), úterý 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    RecordingOutbound::reset();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Scéna termínu, kde zákazník je tchán s dohodou „Tchánovi nikdy nepřipomínej“ v oblasti zpráv. */
function fatherInLaw(): Appointments
{
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, 'Tchánovi nikdy nepřipomínej.', ['forbids' => true, 'area' => 'messages']);

    return $scene;
}

/**
 * Firma a zákazník, který napsal SMS, nad skutečnou frontou odchozích zpráv.
 *
 * @return array{Company, array{room: string, input: string, person: string}}
 */
function outboxFatherInLaw(): array
{
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');

    return [$a, $customer];
}

it('myšlení chce upomínku tchánovi: agreement_forbids, zákazníkovi nic a otázka řemeslníkovi projde', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ReminderOffer::register();
    $scene = fatherInLaw();
    WatcherThoughts::cue($scene);
    $model = FakeModel::swap([
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => []], id: 'call_reminder'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Tchán pořád neodpověděl na nabídku, mám mu připomenout?'], id: 'call_ask'),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->pluck('type')->all());

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Tchánovi nikdy nepřipomínej.'), true])
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and($cards)->toBe(['question'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('dohoda oblasti zpráv nedrží neutrální šablonu: připomenutí domluveného termínu tchánovi odejde', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = fatherInLaw();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    WatcherThoughts::cue($scene);

    WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'));

    expect(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([TomorrowConfirmTemplate::NAME]);
});

it('upomínka tchánovi na hranici odchozích zpráv: odmítnuto agreement_forbids, nic se nezařadí', function () {
    [$a, $customer] = outboxFatherInLaw();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], 'Tchánovi nikdy nepřipomínej.', ['forbids' => true, 'area' => 'messages']);

    $result = Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
});

it('odpověď tchánovi na to, co napsal sám, dohoda nedrží', function () {
    [$a, $customer] = outboxFatherInLaw();
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], 'Tchánovi nikdy nepřipomínej.', ['forbids' => true, 'area' => 'messages']);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('místnost bez člověka: dohoda firmy „nikdy nezahajuj“ zahajovanou zprávu odmítne', function () {
    [$a] = outboxFatherInLaw();
    Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]);
    $received = Rooms::sms($a, null, 'Kolik stojí podlaha?');

    $result = Outbound::send($a, (string) $received->roomId, new ReminderTemplate, InitiatedBy::Assistant, (string) $received->messageId);

    expect($result->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, (string) $received->roomId))->toBe([]);
});

it('upomínka zařazená před dohodou se při převzetí stáhne bez otázky řemeslníkovi', function () {
    [$a, $customer] = outboxFatherInLaw();
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    Rules::agree($a, 'never_initiate', 'person', $customer['person'], 'Tchánovi nikdy nepřipomínej.', ['forbids' => true, 'area' => 'messages']);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => ClaimMessage::AGREEMENT_FORBIDS, 'ask' => null])
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::proposals($a))->toBe([])
        ->and(Outbound::sms())->toBe([]);
});
