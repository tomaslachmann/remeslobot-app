<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\RemindInvoice\RemindInvoiceTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\RequestedInvoiceReminder;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * „Připomeň mu tu nezaplacenou fakturu“ v rozhovoru s řemeslníkem (`remind_invoice`, #53; zakladatel 17. 12. 2026: „Použít
 * šablonu (Doporučeno)“) přes šev tahu se slepým falešným modelem. Tatáž připomínka z myšlení je ve
 * `WatcherInvoiceReminderTest`, po „Nezaplatil, připomeň“ v `PaymentCardAnswersTest` a `RequestedReminderDeliveryTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dohoda o zprávách „sama a dá vědět“ (výchozí), „zeptej se“ i žádná | karta s textem šablony, nic neodejde: dohoda o zprávách šablonu nepouští |
 * | řemeslník kartu schválí | připomínka odejde hned, i ve 22:10; původ `tradesman`, autor parťák, klíč nese fakturu |
 * | zaplaceno 5 000 z 12 400 | text chce zbytek |
 * | karta čeká a faktura se zaplatí | karta se stáhne; schválená dřív, než se to zpracuje, nic nepošle |
 * | táž připomínka už čeká na jeho ano (z rozhovoru i z myšlení) | druhá karta nevznikne |
 * | oblast šablony povolená | odejde hned bez karty, i ve 22:10; původ `tradesman` |
 * | totéž s `show_first` | karta, nic neodejde |
 * | totéž z tahu bez jeho slov: 21:00 / 11:00 | karta / odejde s původem `assistant` |
 * | odeslaná čeká ve frontě a faktura se zaplatí | neodejde (`invoice_not_open`) |
 * | první připomínka už odešla | druhá jde šablonou další připomínky |
 * | první připomínka ještě čeká na odeslání | nic nového (`ONE_WAITS`) |
 * | zaplacená faktura, zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“ (na kartu i s povolením) | nic nevznikne, Bára ví proč |
 * | „nikdy nezahajuj“ na zakázce faktury (#137) | jako na člověku; přijde-li až po vzniku karty, schválení nic nepošle |
 * | „nikdy nezahajuj“ na člověku a povolení na zakázce faktury / jiné (#137) | odejde se zakázkou faktury / nic nevznikne |
 * | čeká otázka „zaplatil?“ (na kartu i s povolením) | nic nevznikne; výsledek řekne, která otázka čeká, jestli je k téhle faktuře a že jeho slova můžou být odpověď |
 * | čeká otázka a on napsal „Nezaplatil, připomeň mu to“ (hned, nebo až po doptání) | zapíše se jako odpověď, vznikne jedna připomínka na jeho ano a po „Ano.“ odejde jednou |
 * | zákazník bez kontaktu / neznámý doklad | nic nevznikne, Bára ví proč |
 * | obnovený tah (karta i odeslání) | nic se nezdvojí |
 */

uses(CleanDatabase::class);

const REMIND_FIRST = 'Posílám jen připomínku k faktuře 2026000001 na 12 400 Kč se splatností 19. listopadu, VS 2026000001. Pokud už je zaplaceno, děkujeme a zprávu prosím neřešte.';

const REMIND_NEXT = 'Připomínám fakturu 2026000001 na 12 400 Kč se splatností 19. listopadu, VS 2026000001. Prosíme o úhradu, případně se ozvěte, kdyby bylo něco v nepořádku.';

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-05 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Issuing::bankAccount($this->company);
    $this->job = DocumentDrafts::job($this->company, '777555444');
    $this->invoice = InvoiceReminders::issued($this->company, $this->job);
    BlindFake::knows($this->invoice, 'z přípravy testu; v rozhovoru ji Bára má z hledání ve šuplíku, test ten krok vynechává');
    $this->room = CreditNotes::room($this->company, $this->invoice);
    Outbound::at('2026-11-24 09:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @param array<string, mixed> $input @return list<Reply> */
function remindReplies(object $test, array $input = [], string $id = 'call_remind'): array
{
    return [Reply::withToolCall(RemindInvoiceTool::NAME, ['document_id' => $test->invoice, ...$input], id: $id), Reply::withText('Vyřízeno.')];
}

/** Řemeslník řekne, ať fakturu připomene; vrátí výsledek nástroje [text, chyba]. @param array<string, mixed> $input @return array{string, bool} */
function remindAsked(object $test, array $input = [], string $id = 'call_remind'): array
{
    return ReplyTurns::results(TradesmanTurns::ask($test->scene, 'Připomeň Novákovi tu nezaplacenou fakturu.', remindReplies($test, $input, $id)))[0];
}

/** Karty se zprávou zákazníkovi faktury v pořadí vzniku. @return list<Proposal> */
function remindCards(object $test): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('type', 'approval')->where('subject_id', $test->room)->orderBy('created_at')->orderBy('id')->get()->all()));
}

function remindApprove(object $test): void
{
    expect(Proposals::answer($test->company, $test->scene->workerId, remindCards($test)[0]->id, ['decision' => 'approve'])->ok())->toBeTrue();
    InvoiceReminders::consume();
}

function remindPaid(object $test, int $amount = InvoiceReminders::PAYABLE): void
{
    expect(CompanyActions::run($test->company, new RecordManualPayment($test->invoice, $amount), actor: Actor::tradesman($test->company->id, $test->scene->workerId))->ok())->toBeTrue();
}

/** Tah bez jeho slov: karta z předchozího tahu se po schválení neprovede a Bára dostane výsledek od systému. */
function remindAfterFailedCard(object $test): FakeModel
{
    Proposals::registerTestModules();
    TradesmanTurns::ask($test->scene, 'Pošli mu potvrzení.', [Reply::withText('Dám ti to ke schválení.')]);
    $turn = CompanyContext::run($test->company->id, fn () => TurnRecord::query()->sole()->id);
    $other = Proposals::room($test->company);
    $card = Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['text' => 'Poslat potvrzení?', 'command' => ['type' => 'test_command', 'input' => ['fail' => true]]], $other, turnId: $turn)));
    Proposals::answer($test->company, $test->scene->workerId, $card, ['decision' => 'approve']);
    InvoiceReminders::consume();
    $model = FakeModel::swap(remindReplies($test));
    TradesmanTurns::run($test->scene);

    return $model;
}

it('dohoda o zprávách šablonu nepouští: připomínka čeká na jeho ano s textem z faktury a zákazníkovi nic neodejde', function (?string $level) {
    if ($level !== null) {
        Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'messages'], origin: 'default');
    }

    [$text, $error] = remindAsked($this);
    $cards = remindCards($this);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->payload['command']['input']['reply'])->toMatchArray(['template' => InvoiceReminderTemplate::NAME, 'text' => REMIND_FIRST])
        ->and($cards[0]->payload['text'])->toStartWith('Komu: Jan Novák, ')->toEndWith('Můžu to poslat?')
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(ProposeDecision::PENDING)->toContain('Jan Novák')->toContain(sprintf(CardInResult::TEMPLATE_MESSAGE, REMIND_FIRST))
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
})->with(['bez dohody' => null, 'zeptej se' => 'ask', 'sama a dá vědět' => 'act']);

it('schválená připomínka odejde hned, i ve 22:10', function (string $at, string $after) {
    GrantedAreas::install();
    Outbound::at($at);
    remindAsked($this);
    remindApprove($this);
    Outbound::dispatch($after);
    $sent = InvoiceReminders::messages($this->company, $this->room);

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->status->toBe(OutboundStatus::Sent)->initiated_by->toBe(InitiatedBy::Tradesman)->author_kind->toBe(AuthorKind::Assistant)
        ->and($sent[0]->body)->toEndWith(REMIND_FIRST)
        ->and(ReminderMessageKey::documentId((string) $sent[0]->idempotency_key))->toBe(strtolower($this->invoice));
})->with([['2026-11-24 09:00', '2026-11-24 09:05'], ['2026-11-24 22:10', '2026-11-24 22:15']]);

it('po částečné platbě chce jen zbytek', function () {
    GrantedAreas::install();
    remindPaid($this, 500000);

    remindAsked($this);

    expect(remindCards($this)[0]->payload['command']['input']['reply']['text'])->toBe(str_replace('12 400 Kč', '7 400 Kč', REMIND_FIRST));
});

it('faktura zaplacená, než připomínku schválí: nic neodejde', function (bool $processed) {
    GrantedAreas::install();
    remindAsked($this);
    InvoiceReminders::consume();
    remindPaid($this);
    if ($processed) {
        InvoiceReminders::consume();
        expect(remindCards($this)[0]->status)->toBe(ProposalStatus::Withdrawn);
    } else {
        remindApprove($this);
    }

    expect(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
})->with(['platba se zpracovala dřív' => true, 'schválil dřív' => false]);

it('táž připomínka už na jeho ano čeká: druhá nevznikne', function (bool $fromThinking, bool $granted) {
    GrantedAreas::install();
    $fromThinking ? InvoiceReminders::thought($this->company, $this->job, $this->invoice) : remindAsked($this);
    expect(remindCards($this))->toHaveCount(1);
    GrantedAreas::install(granted: $granted);

    [$text, $error] = remindAsked($this, id: 'call_again');

    expect(remindCards($this))->toHaveCount(1)
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(ProposeDecision::PENDING)->toContain(remindCards($this)[0]->payload['text']);
})->with(['z rozhovoru' => false, 'z myšlení' => true])->with(['na kartu' => false, 's povolenou oblastí' => true]);

it('s povolenou oblastí odejde na jeho pokyn hned bez karty, i ve 22:10', function (string $at, string $after) {
    GrantedAreas::install(granted: true);
    Outbound::at($at);

    $result = remindAsked($this);
    Outbound::dispatch($after);
    $sent = InvoiceReminders::messages($this->company, $this->room);

    expect($result)->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jan Novák'), false])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->status->toBe(OutboundStatus::Sent)->initiated_by->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->body)->toEndWith(REMIND_FIRST)
        ->and(Outbound::proposals($this->company))->toBe([]);
})->with([['2026-11-24 09:00', '2026-11-24 09:05'], ['2026-11-24 22:10', '2026-11-24 22:15']]);

it('s povolenou oblastí, ale chce ji napřed vidět: čeká na jeho ano a po něm odejde', function () {
    GrantedAreas::install(granted: true);

    [$text] = remindAsked($this, [TradesmanWriting::SHOW_FIRST => true]);

    expect($text)->toStartWith(ProposeDecision::PENDING)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([])
        ->and(remindCards($this))->toHaveCount(1);

    remindApprove($this);

    expect(InvoiceReminders::messages($this->company, $this->room))->toHaveCount(1);
});

it('s povolenou oblastí v tahu bez jeho slov: mimo okno zpráv čeká na jeho ano, v okně odejde jako z vlastní iniciativy', function (string $at, bool $sends) {
    GrantedAreas::install(granted: true);
    Outbound::at($at);

    remindAfterFailedCard($this);
    $sent = InvoiceReminders::messages($this->company, $this->room);

    expect(remindCards($this))->toHaveCount($sends ? 0 : 1)
        ->and(array_map(fn ($message) => $message->initiated_by, $sent))->toBe($sends ? [InitiatedBy::Assistant] : []);
})->with(['21:00' => ['2026-11-24 21:00', false], '11:00' => ['2026-11-24 11:00', true]]);

it('zařazená připomínka se před odesláním přeověří: zaplacená faktura ji zastaví', function () {
    GrantedAreas::install(granted: true);
    remindAsked($this);
    remindPaid($this);

    Outbound::dispatch('2026-11-24 09:05');

    expect(InvoiceReminders::messages($this->company, $this->room)[0])->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('invoice_not_open');
});

it('druhá připomínka jde šablonou další připomínky, dokud první čeká na odeslání, nevznikne', function () {
    GrantedAreas::install(granted: true);
    remindAsked($this);

    expect(remindAsked($this, id: 'call_waits'))->toBe([sprintf(RequestedInvoiceReminder::REFUSED, sprintf(InvoiceNextReminderOffer::ONE_WAITS, '2026000001')), true]);

    Outbound::dispatch('2026-11-24 09:05');
    Outbound::at('2026-12-01 09:00');
    remindAsked($this, id: 'call_next');
    $messages = InvoiceReminders::messages($this->company, $this->room);

    expect(array_map(fn ($message) => $message->template, $messages))->toEqualCanonicalizing([InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME])
        ->and(array_any($messages, fn ($message) => str_ends_with((string) $message->body, REMIND_NEXT)))->toBeTrue();
});

it('připomínka, která odejít nesmí, nevznikne ani na kartu a Bára ví proč', function (Closure $given, string $why, bool $granted) {
    GrantedAreas::install(granted: $granted);
    $given($this);
    $before = count(remindCards($this));

    [$text, $error] = remindAsked($this);

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(RequestedInvoiceReminder::REFUSED, $why))
        ->and(remindCards($this))->toHaveCount($before)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
})->with([
    'zaplacená faktura' => [fn (object $test) => remindPaid($test), sprintf(InvoiceReminderOffer::NOT_OPEN, '2026000001')],
    'zákaz kontaktu' => [fn (object $test) => CompanyActions::run($test->company, new SetContactRefusal((string) Outbound::roomPerson($test->company, $test->room), true)), 'Zákazník nechce, aby mu parťák sám psal: odpoví mu, jen když napíše nebo zavolá sám.'],
    'mluvím jen já' => [fn (object $test) => Outbound::silent($test->company, (string) Outbound::roomPerson($test->company, $test->room)), 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.'],
    'nikdy nezahajuj' => [fn (object $test) => Rules::agree($test->company, 'never_initiate', 'person', Outbound::roomPerson($test->company, $test->room), Rules::COMPOSED, ['forbids' => true]), 'Tomuhle zákazníkovi parťák sám nepíše, řemeslník to s ním má domluvené: Sama nezahajuj zprávy.'],
    'nikdy nezahajuj na zakázce faktury (#137)' => [fn (object $test) => Rules::agree($test->company, 'never_initiate', 'job', $test->job, Rules::COMPOSED, ['forbids' => true]), 'Tomuhle zákazníkovi parťák sám nepíše, řemeslník to s ním má domluvené: Sama nezahajuj zprávy.'],
])->with(['na kartu' => false, 's povolením' => true]);

it('zákaz na člověku: povolení na zakázce faktury připomínku pustí a zpráva zakázku nese, povolení na jiné zakázce ne (#137)', function (bool $granted, bool $own) {
    GrantedAreas::install(granted: $granted);
    $person = (string) Outbound::roomPerson($this->company, $this->room);
    Rules::agree($this->company, 'never_initiate', 'person', $person, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'never_initiate', 'job', $own ? $this->job : Jobs::create($this->company, $person), Rules::COMPOSED, ['forbids' => false]);

    [, $error] = remindAsked($this);
    if ($own && ! $granted) {
        remindApprove($this);
    }
    Outbound::dispatch('2026-11-24 09:05');

    expect($error)->toBe(! $own)
        ->and(array_map(fn ($message) => [$message->job_id, $message->status], InvoiceReminders::messages($this->company, $this->room)))->toBe($own ? [[$this->job, OutboundStatus::Sent]] : []);
})->with(['na kartu' => false, 's povolením' => true])->with(['na zakázce faktury' => true, 'na jiné zakázce' => false]);

it('zákaz na zakázce faktury, který přijde až po kartě, schválená připomínka neodejde (#137)', function () {
    GrantedAreas::install();
    remindAsked($this);
    Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]);

    remindApprove($this);

    expect(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
});

it('čeká otázka na platbu: připomínka nevznikne a Bára ví, která otázka to je a co s ní', function (bool $onInvoice, bool $granted) {
    GrantedAreas::install(granted: $granted);
    $first = InvoiceReminders::question($this->company, $this->room);
    $question = $onInvoice ? InvoiceReminders::question($this->company, $this->room, $this->invoice) : $first;

    [$text, $error] = remindAsked($this);

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(RequestedInvoiceReminder::REFUSED, InvoiceReminderOffer::PAYMENT_QUESTION_WAITS).' '
            .sprintf(RemindInvoiceTool::ANSWER_QUESTION, $question, $onInvoice ? RemindInvoiceTool::AFTER_ANSWER : RemindInvoiceTool::AFTER_OTHER_ANSWER))
        ->and(Outbound::proposals($this->company))->toHaveCount($onInvoice ? 2 : 1)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
})->with(['otázka na tuhle fakturu, i když starší čeká bez faktury' => true, 'otázka bez faktury' => false])->with(['na kartu' => false, 's povolením' => true]);

it('„Nezaplatil, připomeň mu to“ při čekající otázce: je to odpověď na ni, připomínka čeká na jeho ano jednou a po „Ano.“ odejde jednou', function (bool $onInvoice, bool $askedFirst) {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    GrantedAreas::install();
    InvoiceReminders::consume();
    $question = InvoiceReminders::question($this->company, $this->room, $onInvoice ? $this->invoice : null);
    if ($askedFirst) {
        // Neodpověděl na ni: Bára se jen doptá a jeho další věta patří k té otázce.
        Outbound::at('2026-11-24 09:05');
        TradesmanTurns::ask($this->scene, 'Připomeň Novákovi tu fakturu.', [remindReplies($this)[0], Reply::withText('Zaplatil už?')]);
        // Rada platí jen o slovech svého tahu: do paměti nástrojů se neuloží.
        expect(ToolMemories::records($this->company))->toBe([]);
    }
    Outbound::at('2026-11-24 09:10');

    $model = TradesmanTurns::ask($this->scene, 'Nezaplatil, připomeň mu to.', [
        ...($askedFirst ? [] : [remindReplies($this)[0]]),
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $question, 'said' => 'Nezaplatil, připomeň mu to', 'answer' => ['option' => PaymentChoices::REMIND]], id: 'call_answer'),
        ...($onInvoice ? [] : [remindReplies($this, id: 'call_again')[0]]),
        Reply::withText('Můžu mu to poslat?'),
    ]);
    InvoiceReminders::consume();
    $cards = remindCards($this);

    expect(array_column(ReplyTurns::results($model), 1))->toBe([...($askedFirst ? [] : [true]), false, ...($onInvoice ? [] : [false])])
        ->and(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->status)->toBe(ProposalStatus::Pending)
        ->and($cards[0]->payload['command']['input']['reply']['text'])->toBe(REMIND_FIRST)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);

    Outbound::at('2026-11-24 09:15');
    TradesmanTurns::ask($this->scene, 'Ano.', [Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $cards[0]->id, 'said' => 'Ano.', 'answer' => SendAt::now($this->company, $cards[0]->id)], id: 'call_yes'), Reply::withText('Poslala jsem mu to.')]);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 09:20');

    expect(array_map(fn ($message) => $message->status, InvoiceReminders::messages($this->company, $this->room)))->toBe([OutboundStatus::Sent])
        ->and(remindCards($this))->toHaveCount(1);
})->with(['otázka na tuhle fakturu' => true, 'otázka bez faktury' => false])->with(['odpověděl rovnou' => false, 'až po doptání' => true]);

it('zákazník bez kontaktu nebo neznámý doklad: nic nevznikne a Bára ví proč', function (bool $known, bool $granted) {
    GrantedAreas::install(granted: $granted);
    if ($known) {
        // Zákazník, který nepsal a kontakt nemá; testovací e-mail by jinak doručil komukoli.
        $job = DocumentDrafts::job($this->company, '777666555');
        $this->invoice = InvoiceReminders::issued($this->company, $job);
        People::unreachable((string) Jobs::load($this->company, $job)->customer_person_id);
        TestTransport::$reaches = false;
    } else {
        $this->invoice = '0190a0a0-0000-7000-8000-0000000000ff';
    }
    BlindFake::knows($this->invoice, 'z přípravy testu');

    [$text] = remindAsked($this);

    expect($text)->toBe($known ? TradesmanWriting::UNREACHABLE : sprintf(RequestedInvoiceReminder::REFUSED, RemindInvoiceTool::NO_DOCUMENT))
        ->and(Outbound::proposals($this->company))->toBe([]);
})->with(['bez kontaktu' => true, 'neznámý doklad' => false])->with(['na kartu' => false, 's povolenou oblastí' => true]);

it('obnovený tah nic nezdvojí', function (bool $granted, bool $showFirst) {
    GrantedAreas::install(granted: $granted);
    $input = $showFirst ? [TradesmanWriting::SHOW_FIRST => true] : [];
    [$text] = remindAsked($this, $input);
    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(RemindInvoiceTool::NAME);
    $call = new ToolCall('call_remind', RemindInvoiceTool::NAME, json_encode(['document_id' => $this->invoice, ...$input], JSON_THROW_ON_ERROR));
    // Zaplaceno mezitím: obnovené volání nic neověřuje, vrátí, co už se stalo.
    remindPaid($this);

    $replayed = app(RemindInvoiceTool::class)->run($call, new ToolRun($turn, $key, Actor::assistantFor($this->company->id, $this->scene->workerId)));

    expect($replayed)->text->toBe($text)->isError->toBeFalse()
        ->and($replayed->handover->template)->toBeNull()
        ->and(remindCards($this))->toHaveCount($granted && ! $showFirst ? 0 : 1)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toHaveCount($granted && ! $showFirst ? 1 : 0);
})->with(['karta' => [false, false], 'karta na přání' => [true, true], 'odeslání' => [true, false]]);
