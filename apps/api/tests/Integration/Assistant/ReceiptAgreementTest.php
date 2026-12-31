<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;
use Tests\Support\Subscriptions;

/*
 * Potvrzení, že Bára zprávu od zákazníka předala, řídí z myšlení dohoda o potvrzení přijetí uvnitř zpráv (#56, zakladatel
 * 25. 12. 2026: „vsechny akce jsou rizene dohodou“, „Ano, takto (Doporučeno)“). Skutečné dohody (žádné `GrantedAreas`): firma
 * má výchozí dohody jako po registraci. Šev tahu Hlídače s fake modelem, skutečná fronta odchozích zpráv s hodinami databáze.
 * Zákazník napsal v pondělí 9. 11. 2026 v 10:00 a u řemeslníka kvůli tomu čeká otázka.
 *
 * | Dohoda | Potvrzení přijetí |
 * |---|---|
 * | výchozí „jednej sama“ | odejde a řemeslník dostane jedno oznámení s textem zprávy |
 * | k tomu „nedávej vědět“ o potvrzení, nebo o zprávách (zúžená dohoda o komunikaci) | odejde, oznámení ne |
 * | „zeptej se“ o potvrzení, o zprávách, ve všem, u tohohle zákazníka, nebo žádná dohoda | jen karta; po schválení odejde |
 * | o zprávách „zeptej se“, potom o potvrzení „jednej sama“ | odejde: platí poslední slovo |
 * | „zeptej se“ u jiného zákazníka | odejde |
 * | zákaz zahajovat zprávy o potvrzení, o ostatním, nebo všechny | nic: ani zpráva, ani karta |
 * | schválené v noci na ráno, řemeslník mezitím potvrzení zakáže | ráno neodejde |
 * | karta čeká a řemeslník odpoví na otázku, nebo zákazník dostane odpověď | karta se stáhne, další zpráva zákazníka má novou |
 * | úsporný režim, „zeptej se“ i zákaz | odejde místo odpovědi: dohody se ho netýkají |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // Výchozí dohody dřív než změny: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-09 09:55');
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->agreed = QuoteFollowUps::defaults($this->company);
    Outbound::at('2026-11-09 10:00');
    $this->customer = Outbound::customer($this->company, 'sms');
    $this->question = Proposals::question($this->company, $this->customer['room']);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

function receiptMinuteLater(): void
{
    Outbound::at(now('Europe/Prague')->addMinute()->format('Y-m-d H:i'));
}

/** Řemeslník o minutu později řekne dohodu o samostatnosti `$level` v oblasti `$area`; `$supersedes` je verze, kterou nahradí. */
function receiptAgree(Company $company, string $level, ?string $area, ?string $supersedes = null, ?string $person = null): void
{
    receiptMinuteLater();
    Rules::id(Rules::agree($company, 'autonomy', $person === null ? 'company' : 'person', $person, Rules::COMPOSED, ['level' => $level, ...($area === null ? [] : ['area' => $area])], supersedes: $supersedes));
}

/** O minutu později myslící tah nad místností `$room`, ve kterém model pošle potvrzení přijetí a pak mlčí; vrátí model. */
function receiptThinking(Company $company, string $room): FakeModel
{
    receiptMinuteLater();
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], id: 'call_receipt'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @return list<Proposal> karty a oznámení firmy kromě otázek */
function receiptProposals(Company $company): array
{
    return array_values(array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => $proposal->type !== 'question'));
}

/** @return list<ProposalStatus> stavy karet s potvrzením přijetí */
function receiptCards(Company $company): array
{
    $cards = array_filter(receiptProposals($company), fn (Proposal $card): bool => ($card->payload['command']['input']['reply']['template'] ?? null) === ReceiptConfirmationTemplate::NAME);

    return array_values(array_map(fn (Proposal $card): ProposalStatus => $card->status, $cards));
}

/** Karta s potvrzením čeká. Konzument, který karty stahuje, čte log až od svého prvního běhu, proto log doběhne teď. */
function receiptPendingCard(Company $company): void
{
    Turns::drainEvents();
    expect(receiptCards($company))->toBe([ProposalStatus::Pending]);
}

/** @return list<RoomMessage> potvrzení přijetí v místnosti */
function receiptMessages(Company $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message): bool => $message->template === ReceiptConfirmationTemplate::NAME));
}

/** Frontu zpracuje plánovač o minutu později; stav jediného potvrzení přijetí. */
function receiptDelivered(Company $company, string $room): OutboundStatus
{
    $messages = receiptMessages($company, $room);
    expect($messages)->toHaveCount(1);
    receiptMinuteLater();
    Outbound::dispatch();

    return Outbound::message($company, $messages[0]->id)->status;
}

it('výchozí dohoda: potvrzení odejde bez ptaní a řemeslník dostane jedno oznámení s jeho textem', function () {
    receiptThinking($this->company, $this->customer['room']);
    $proposals = receiptProposals($this->company);
    [$message] = receiptMessages($this->company, $this->customer['room']);

    expect(array_map(fn (Proposal $proposal) => $proposal->type, $proposals))->toBe(['notice'])
        ->and($proposals[0]->payload['text'])->toContain($message->body)
        ->and(receiptDelivered($this->company, $this->customer['room']))->toBe(OutboundStatus::Sent);
});

it('k výchozí dohodě „o zprávách, které píšeš sama, mi nedávej vědět“: potvrzení odejde a oznámení řemeslník nedostane', function (string $area) {
    Rules::agreeInitiatedNotify($this->company, 'log', $area);

    receiptThinking($this->company, $this->customer['room']);

    expect(receiptProposals($this->company))->toBe([])
        ->and(receiptDelivered($this->company, $this->customer['room']))->toBe(OutboundStatus::Sent);
})->with(['o potvrzení přijetí' => 'message_receipts', 'o zprávách' => 'messages']);

it('„zeptej se“ nebo žádná dohoda: potvrzení čeká na kartě, zákazník nic nedostane a po schválení odejde', function (Closure $change) {
    $change($this);

    receiptThinking($this->company, $this->customer['room']);
    $before = receiptMessages($this->company, $this->customer['room']);
    $cards = receiptProposals($this->company);
    Turns::drainEvents();
    expect(receiptCards($this->company))->toBe([ProposalStatus::Pending]);
    receiptMinuteLater();
    Proposals::answer($this->company, $this->tradesman, $cards[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(array_map(fn (Proposal $card) => $card->type, $cards))->toBe(['approval'])
        ->and($before)->toBe([])
        ->and(receiptDelivered($this->company, $this->customer['room']))->toBe(OutboundStatus::Sent);
})->with([
    'o potvrzení přijetí' => [fn ($test) => receiptAgree($test->company, 'ask', 'message_receipts', $test->agreed['message_receipts'])],
    'o zprávách: ukončí i výchozí dohodu o potvrzení' => [fn ($test) => receiptAgree($test->company, 'ask', 'messages', $test->agreed['messages'])],
    've všem' => [fn ($test) => receiptAgree($test->company, 'ask', null)],
    'u tohohle zákazníka' => [fn ($test) => receiptAgree($test->company, 'ask', 'message_receipts', person: $test->customer['person'])],
    'o zprávách u tohohle zákazníka' => [fn ($test) => receiptAgree($test->company, 'ask', 'messages', person: $test->customer['person'])],
    'řemeslník dohody o potvrzení a o zprávách zrušil' => [function ($test) {
        receiptMinuteLater();
        foreach (['message_receipts', 'messages'] as $area) {
            expect(CompanyActions::run($test->company, new EndRule($test->agreed[$area]), actor: Rules::tradesman($test->company))->ok())->toBeTrue();
        }
    }],
]);

it('užší nebo cizí dohoda potvrzení pustí: odejde s oznámením', function (Closure $change) {
    $change($this);

    receiptThinking($this->company, $this->customer['room']);

    expect(array_map(fn (Proposal $proposal) => $proposal->type, receiptProposals($this->company)))->toBe(['notice'])
        ->and(receiptMessages($this->company, $this->customer['room']))->toHaveCount(1);
})->with([
    'o zprávách „zeptej se“, potom o potvrzení „jednej sama“' => [function ($test) {
        receiptAgree($test->company, 'ask', 'messages', $test->agreed['messages']);
        receiptAgree($test->company, 'act', 'message_receipts');
    }],
    '„zeptej se“ u jiného zákazníka' => [fn ($test) => receiptAgree($test->company, 'ask', 'message_receipts', person: People::create($test->company, 'Petr Svoboda', '+420731000222'))],
]);

it('zákaz zahajovat zprávy: potvrzení neodejde a karta nevznikne', function (?string $topic, string $sentence) {
    receiptMinuteLater();
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, ...($topic === null ? [] : ['topic' => $topic])]));

    $model = receiptThinking($this->company, $this->customer['room']);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, $sentence), true])
        ->and(receiptProposals($this->company))->toBe([])
        ->and(receiptMessages($this->company, $this->customer['room']))->toBe([]);
})->with([
    'o potvrzení přijetí' => ['message_receipts', 'Přijetí zpráv zákazníkům sama nepotvrzuj.'],
    'o ostatním' => ['messages', 'Běžné zprávy zákazníkům sama nepiš.'],
    'všechny' => [null, 'Sama nezahajuj zprávy.'],
]);

// Zakladatel 17. 12. 2026: zákaz dohody zastaví i schválenou zprávu čekající ve frontě.
it('potvrzení schválené v noci na ráno: když ho řemeslník mezitím zakáže, neodejde', function () {
    receiptAgree($this->company, 'ask', 'message_receipts', $this->agreed['message_receipts']);
    receiptThinking($this->company, $this->customer['room']);
    Outbound::at('2026-11-09 23:00');
    Proposals::answer($this->company, $this->tradesman, receiptProposals($this->company)[0]->id, SendAt::later($this->company, receiptProposals($this->company)[0]->id));
    Turns::drainEvents();
    [$queued] = receiptMessages($this->company, $this->customer['room']);
    Outbound::at('2026-11-09 23:10');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'message_receipts']));
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS);
});

it('karta s potvrzením, které už nemá co potvrdit, se stáhne a další zpráva zákazníka dostane vlastní', function (Closure $meanwhile) {
    receiptAgree($this->company, 'ask', 'message_receipts', $this->agreed['message_receipts']);
    receiptThinking($this->company, $this->customer['room']);
    receiptPendingCard($this->company);
    receiptMinuteLater();
    $meanwhile($this);
    Turns::drainEvents();
    $withdrawn = receiptCards($this->company);

    Outbound::at('2026-11-10 10:00');
    Outbound::write($this->company, $this->customer, 'sms');
    Proposals::question($this->company, $this->customer['room']);
    receiptThinking($this->company, $this->customer['room']);

    expect($withdrawn)->toBe([ProposalStatus::Withdrawn])
        ->and(receiptCards($this->company))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending]);
})->with([
    'řemeslník odpověděl na otázku' => [fn ($test) => expect(Proposals::answer($test->company, $test->tradesman, $test->question, ['text' => 'V pátek.'])->ok())->toBeTrue()],
    'zákazník dostal odpověď' => [fn ($test) => expect(Outbound::send($test->company, $test->customer['room'], new ReminderTemplate, InitiatedBy::Reply, $test->customer['input'])->ok())->toBeTrue()],
]);

it('odpověď jinému zákazníkovi a na jeho otázku platnou kartu s potvrzením nestáhne', function () {
    $other = Outbound::customer($this->company, 'sms', '+420731000222');
    $question = Proposals::question($this->company, $other['room']);
    receiptAgree($this->company, 'ask', 'message_receipts', $this->agreed['message_receipts']);
    receiptThinking($this->company, $this->customer['room']);
    receiptPendingCard($this->company);
    receiptMinuteLater();

    Proposals::answer($this->company, $this->tradesman, $question, ['text' => 'V pátek.']);
    Outbound::send($this->company, $other['room'], new HandoffTemplate, InitiatedBy::Reply, $other['input']);
    Turns::drainEvents();

    expect(receiptCards($this->company))->toBe([ProposalStatus::Pending]);
});

it('úsporný režim: potvrzení odejde místo odpovědi, i když se u něj Bára má ptát a sama ho zahajovat nesmí', function () {
    receiptAgree($this->company, 'ask', 'message_receipts', $this->agreed['message_receipts']);
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'message_receipts']));
    receiptMinuteLater();
    Subscriptions::payments(false);
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    $model = FakeModel::swap([]);

    Turns::run($this->company, $this->customer['room']);

    expect($model->prompts())->toBe([])
        ->and(receiptMessages($this->company, $this->customer['room']))->toHaveCount(1)
        ->and(receiptCards($this->company))->toBe([]);
});
