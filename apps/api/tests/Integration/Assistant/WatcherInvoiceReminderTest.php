<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\InvoiceChangedWithdrawal;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\WithdrawOutdatedReminderCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubjects;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * První připomínka platby faktury z myšlení (#53, story #1516 UC-1 krok 4b): Bára nad zakázkou pošle šablonu
 * `invoice_reminder` k faktuře ze složky. Šev 3 se slepým fake modelem nad podnětem, skutečná brána dohod a fronta
 * odchozích zpráv s hodinami databáze. Že se Bára napřed zeptá „zaplatil?“ a připomínku nabídne až po „ne, připomeň“,
 * měří eval (#1525). Faktura 12 400 Kč placená na účet, vystavená 5. 11. 2026 se splatností 19. 11.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výchozí dohoda ve zprávách „jednej sama a dej vědět“ (jen vlastní slova) | karta s textem připomínky, zákazníkovi nic |
 * | řemeslník kartu schválí | připomínka odejde; klíč nese fakturu; složka ji ukáže v `reminders_sent` |
 * | zaplaceno 5 000 z 12 400 | text chce zbývajících 7 400 Kč |
 * | zaplaceno mezi kartou a schválením | zpráva se nezařadí |
 * | karta čeká, řemeslník zapíše 5 000 nebo vyjde dobropis na 2 000 | karta stažená s důvodem `invoice_changed` (nový zbytek) v jeho rozhovoru; nová karta chce zbytek |
 * | karta čeká, řemeslník zapíše celou platbu | karta stažená s důvodem `invoice_changed` (`settled`); nová nevznikne (`NOT_OPEN`) |
 * | karta čeká, zaplacená je jiná faktura | karta čeká dál |
 * | karta vznikla už se zbytkem po platbě, kterou log ještě nezpracoval | karta čeká dál (text sedí) |
 * | karta se zbytkem po platbě čeká, řemeslník platbu stornuje | karta stažená, `invoice_changed` s celou částkou |
 * | řemeslník kartu schválí dřív, než log zpracuje platbu | log doběhne, karta schválená bez stažení, nic neodejde |
 * | táž událost zpracovaná podruhé | jedno stažení, jeden záznam v rozhovoru |
 * | připomínka čeká na ráno, mezitím zaplaceno celé nebo 5 000, nebo dobropis na celou částku | stažená (`invoice_not_open`) |
 * | faktura placená v hotovosti | text bez VS (VS jen u platby na účet) |
 * | předmět e-mailu | z kódu: „Faktura 2026000001 – připomenutí platby“ |
 * | první připomínka už odešla, další den znovu | odmítnuto (`ALREADY_SENT`, další je #1521) |
 * | schválená připomínka čeká na ráno, další tah před otevřením okna | odmítnuto (`SAME_TODAY`: čekající zpráva se počítá bez ohledu na den, review #2238 S1), jedna karta |
 * | faktura zaplacená, jiného zákazníka, nebo dobropis místo faktury | odmítnuto (`NOT_OPEN`), nic neodešlo |
 * | dohoda „nikdy nezahajuj o penězích“ u zákazníka | připomínka neodejde |
 */

uses(CleanDatabase::class);

const INVOICE_REMINDER_PAYABLE = 1240000;

const INVOICE_REMINDER_TEXT = 'Posílám jen připomínku k faktuře 2026000001 na 12 400 Kč se splatností 19. listopadu, VS 2026000001. Pokud už je zaplaceno, děkujeme a zprávu prosím neřešte.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-05 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->job = DocumentDrafts::job($this->company);
    Issuing::bankAccount($this->company);
    $this->invoice = invoiceReminderIssued($this->company, $this->job);
    $this->room = CreditNotes::room($this->company, $this->invoice);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Vystavená faktura na 12 400 Kč u zakázky `$job` placená `$method` (výchozí na účet firmy); vrátí její ID. */
function invoiceReminderIssued(mixed $company, string $job, PaymentMethod $method = PaymentMethod::Cashless): string
{
    $id = DocumentDrafts::create($company, job: $job);
    $draft = DocumentDrafts::content(lumpSum: INVOICE_REMINDER_PAYABLE);
    $totals = DocumentTotals::compute([new LineItem('1.000', INVOICE_REMINDER_PAYABLE, 'non_payer')], 'net', $draft->taxableDate, $method, new VatRateSchedule([]));
    $content = new DocumentContent($draft->lines, $totals, 'net', $draft->taxableDate, Issuing::terms($company, $method));
    expect(CompanyActions::run($company, new IssueDocumentContent($id, content: $content))->ok())->toBeTrue();

    return $id;
}

/** Ruční platba vlastníka k faktuře; `null` = celý zbytek. Vrátí ID platby. */
function invoiceReminderPaid(mixed $company, string $tradesman, string $invoice, ?int $amount = null): string
{
    $paid = CompanyActions::run($company, new RecordManualPayment($invoice, $amount), actor: Actor::tradesman($company->id, $tradesman));
    expect($paid->ok())->toBeTrue();

    return (string) $paid->data['payment_id'];
}

/** Myslící tah nad zakázkou, který pošle připomínku k dokladu `$document`; vrátí model. */
function invoiceReminderThought(mixed $company, string $job, string $document): FakeModel
{
    CompanyActions::run($company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => InvoiceReminderTemplate::NAME, 'claims' => [['kind' => 'invoice', 'id' => $document]]], id: 'call_reminder'),
        ReplyTurns::silent(),
    ]);
    app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

    return $model;
}

/** @return list<Proposal> karty z myšlení */
function invoiceReminderCards(mixed $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());
}

/** Zprávy šablony připomínky v místnosti zákazníka. @return list<RoomMessage> */
function invoiceReminders(mixed $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === InvoiceReminderTemplate::NAME));
}

function invoiceReminderApprove(mixed $company, string $tradesman): void
{
    $card = invoiceReminderCards($company)[0];
    Proposals::answer($company, $tradesman, $card->id, ['decision' => 'approve']);
    invoiceReminderConsume();
}

/** Konzumenti logu doběhnou: stažení karty vyřídí exekutor a teprve vyřízení zapíše výsledek do rozhovoru. */
function invoiceReminderConsume(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Karta připomínky čeká a `$change` změní fakturu; konzumenti logu začínají od teď, proto první běh před změnou.
 * Vrátí kartu po změně.
 */
function invoiceReminderCardAfter(mixed $test, Closure $change): Proposal
{
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    invoiceReminderThought($test->company, $test->job, $test->invoice);
    invoiceReminderConsume();
    $change($test);
    invoiceReminderConsume();

    return Proposals::load($test->company, invoiceReminderCards($test->company)[0]->id);
}

/** Výtah výsledku karty `$card`, jak ho Bára dostane v historii rozhovoru. @return array<string, mixed> */
function invoiceReminderOutcome(mixed $company, Proposal $card): array
{
    return CompanyContext::run($company->id, fn () => app(CardOutcomes::class)->of([$card->id => $card]))[$card->id] ?? [];
}

/** Výsledky karet od systému v rozhovoru řemeslníka. @return list<string|null> ID karet */
function invoiceReminderOutcomeEntries(mixed $company, string $tradesman): array
{
    return UserContext::run($tradesman, fn () => CompanyContext::run($company->id, fn () => ConversationEntry::query()->where('kind', 'proposal_outcome')->orderBy('seq')->pluck('proposal_id')->all()));
}

it('výchozí dohoda ve zprávách pouští jen vlastní slova: připomínka jde na kartu s textem z faktury a zákazníkovi nic neodejde', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => 'messages'], origin: 'default');
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    $cards = invoiceReminderCards($this->company);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->payload['command']['input']['reply'])->toMatchArray(['template' => InvoiceReminderTemplate::NAME, 'text' => INVOICE_REMINDER_TEXT])
        ->and(invoiceReminders($this->company, $this->room))->toBe([]);
});

it('řemeslník kartu schválí: připomínka odejde, klíč nese fakturu a složka ji ukáže mezi odeslanými připomínkami', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    invoiceReminderApprove($this->company, $this->tradesman);
    $queued = invoiceReminders($this->company, $this->room);
    expect($queued)->toHaveCount(1);
    Outbound::dispatch('2026-11-23 09:05');
    $sent = Outbound::message($this->company, $queued[0]->id);
    $item = Dossiers::of($this->company, CueSubject::JOB, $this->job, now()->toImmutable())['open_items'][DocumentItems::NAME][0] ?? [];

    expect($sent->status)->toBe(OutboundStatus::Sent)
        ->and($sent->body)->toEndWith(INVOICE_REMINDER_TEXT)
        ->and(mb_strtolower((string) $sent->body))->not->toContain('upomínk')
        ->and(ReminderMessageKey::documentId((string) $sent->idempotency_key))->toBe(Str::lower($this->invoice))
        ->and(CompanyContext::run($this->company->id, fn (): string => app(TemplateSubjects::class)->get(InvoiceReminderTemplate::NAME)->of($sent)))->toBe('Faktura 2026000001 – připomenutí platby')
        ->and($item['reminders_sent'] ?? null)->toBe([[
            'message_id' => $sent->id,
            'template' => InvoiceReminderTemplate::NAME,
            'channel' => $sent->channel,
            'status' => 'sent',
            'sent_on' => '2026-11-23',
        ]]);
});

it('po částečné platbě chce připomínka jen zbytek', function () {
    GrantedAreas::install();
    invoiceReminderPaid($this->company, $this->tradesman, $this->invoice, 500000);
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $this->invoice);

    expect(invoiceReminderCards($this->company)[0]->payload['command']['input']['reply']['text'] ?? null)
        ->toBe(str_replace('na 12 400 Kč', 'na 7 400 Kč', INVOICE_REMINDER_TEXT));
});

it('zaplaceno mezi kartou a schválením: připomínka se nezařadí', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    invoiceReminderPaid($this->company, $this->tradesman, $this->invoice);
    invoiceReminderApprove($this->company, $this->tradesman);

    expect(invoiceReminders($this->company, $this->room))->toBe([]);
});

it('připomínka čeká na ráno a faktura se mezitím uzavře: neodejde', function (Closure $settle) {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 21:30');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    $queued = invoiceReminders($this->company, $this->room);
    expect($queued)->toHaveCount(1);
    Outbound::at('2026-11-23 21:45');
    $settle($this);
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued[0]->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued[0]->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('invoice_not_open');
})->with([
    'řemeslník zapíše platbu' => [fn ($test) => invoiceReminderPaid($test->company, $test->tradesman, $test->invoice)],
    'řemeslník zapíše 5 000: zpráva chce starý zbytek' => [fn ($test) => invoiceReminderPaid($test->company, $test->tradesman, $test->invoice, 500000)],
    'dobropis na celou částku' => [fn ($test) => expect(CreditNotes::issue($test->company, $test->invoice, [CreditNotes::amount(1, INVOICE_REMINDER_PAYABLE)], -INVOICE_REMINDER_PAYABLE)->ok())->toBeTrue()],
]);

it('připomínka čeká na ráno a faktura zůstane otevřená: odejde', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 21:30');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    $queued = invoiceReminders($this->company, $this->room);
    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $queued[0]->id)->status)->toBe(OutboundStatus::Sent);
});

it('k faktuře, která není otevřená faktura tohoto zákazníka, připomínka neodejde a model se dozví proč', function (Closure $document) {
    GrantedAreas::install(granted: true);
    $id = $document($this);
    BlindFake::knows($id, 'doklad, který složka zakázky neukazuje; test hlídá, že ho nabídka odmítne');
    Outbound::at('2026-11-23 09:00');

    $model = invoiceReminderThought($this->company, $this->job, $id);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(InvoiceReminderOffer::NOT_OPEN, $id))
        ->and(invoiceReminders($this->company, $this->room))->toBe([])
        ->and(invoiceReminderCards($this->company))->toBe([]);
})->with([
    'zaplacená' => [function ($test) {
        invoiceReminderPaid($test->company, $test->tradesman, $test->invoice);

        return $test->invoice;
    }],
    'jiného zákazníka' => [fn ($test) => invoiceReminderIssued($test->company, DocumentDrafts::job($test->company))],
    'dobropis' => [function ($test) {
        $credit = CreditNotes::issue($test->company, $test->invoice, [CreditNotes::amount(1, 200000)], -200000);
        expect($credit->ok())->toBeTrue();

        return (string) $credit->data['document_id'];
    }],
]);

it('dohoda „nikdy nezahajuj o penězích“ u zákazníka: připomínka neodejde', function () {
    GrantedAreas::install(granted: true);
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    Rules::agree($this->company, 'never_initiate', 'person', $person, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    Outbound::dispatch('2026-11-23 09:05');

    expect(array_filter(invoiceReminders($this->company, $this->room), fn (RoomMessage $message) => $message->status === OutboundStatus::Sent))->toBe([]);
});

it('faktura placená v hotovosti: připomínka je bez VS, ten je jen u platby na účet', function () {
    GrantedAreas::install();
    $cash = invoiceReminderIssued($this->company, $this->job, PaymentMethod::Cash);
    Outbound::at('2026-11-23 09:00');

    invoiceReminderThought($this->company, $this->job, $cash);

    expect(invoiceReminderCards($this->company)[0]->payload['command']['input']['reply']['text'] ?? null)
        ->toBe('Posílám jen připomínku k faktuře 2026000002 na 12 400 Kč se splatností 19. listopadu. Pokud už je zaplaceno, děkujeme a zprávu prosím neřešte.');
});

it('předmět zprávy bez klíče připomínky je jen „Připomenutí platby“', function () {
    $message = new RoomMessage;
    $message->idempotency_key = 'test:other';

    expect(CompanyContext::run($this->company->id, fn (): string => app(TemplateSubjects::class)->get(InvoiceReminderTemplate::NAME)->of($message)))->toBe('Připomenutí platby');
});

it('první připomínka už odešla: další den ji nabídka znovu nepošle a model se dozví proč (další je #1521)', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    invoiceReminderThought($this->company, $this->job, $this->invoice);
    invoiceReminderApprove($this->company, $this->tradesman);
    Outbound::dispatch('2026-11-23 09:05');
    Outbound::at('2026-11-24 09:00');

    $model = invoiceReminderThought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(InvoiceReminderOffer::ALREADY_SENT, $this->invoice))
        ->and(invoiceReminders($this->company, $this->room))->toHaveCount(1)
        ->and(invoiceReminderCards($this->company))->toHaveCount(1);
});

it('schválená připomínka čeká ve frontě na ráno: tah před otevřením okna druhou nenabídne', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 21:00');
    invoiceReminderThought($this->company, $this->job, $this->invoice);
    invoiceReminderApprove($this->company, $this->tradesman);
    expect(invoiceReminders($this->company, $this->room))->toHaveCount(1)
        ->and(invoiceReminders($this->company, $this->room)[0]->status)->toBe(OutboundStatus::Queued);
    Outbound::at('2026-11-24 07:00');

    $model = invoiceReminderThought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(TemplateGuards::SAME_TODAY, InvoiceReminderTemplate::NAME))
        ->and(invoiceReminders($this->company, $this->room))->toHaveCount(1)
        ->and(invoiceReminderCards($this->company))->toHaveCount(1);
});

it('karta čeká a faktura dostane částečnou úhradu: karta se stáhne s novým zbytkem pro Báru a nová připomínka chce zbytek', function (Closure $change, string $outstanding) {
    $old = invoiceReminderCardAfter($this, $change);
    $facts = ['invoice' => '2026000001', 'outstanding' => $outstanding];

    // Za koho se stáhlo, je ten, kdo změnu zapsal (dobropis vystaví jiný řemeslník firmy než platbu).
    $for = (string) ($old->withdrawal['for'] ?? '');

    expect($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($old->withdrawal)->toEqual(['reason' => InvoiceChangedWithdrawal::NAME, 'for' => $for, 'facts' => $facts])
        ->and(invoiceReminderOutcome($this->company, $old))->toMatchArray(['result' => 'withdrawn', InvoiceChangedWithdrawal::NAME => $facts])
        ->and(invoiceReminderOutcomeEntries($this->company, $for))->toBe([$old->id]);

    invoiceReminderThought($this->company, $this->job, $this->invoice);
    $cards = invoiceReminderCards($this->company);

    expect($cards)->toHaveCount(2)
        ->and($cards[1]->status)->toBe(ProposalStatus::Pending)
        ->and($cards[1]->payload['command']['input']['reply']['text'] ?? null)->toBe(str_replace('na 12 400 Kč', "na {$outstanding}", INVOICE_REMINDER_TEXT));
})->with([
    'řemeslník zapíše 5 000' => [fn ($test) => invoiceReminderPaid($test->company, $test->tradesman, $test->invoice, 500000), '7 400 Kč'],
    'řemeslník vystaví dobropis na 2 000' => [fn ($test) => expect(CreditNotes::issue($test->company, $test->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue(), '10 400 Kč'],
]);

it('karta čeká a řemeslník zapíše celou platbu: karta se stáhne a nová připomínka nevznikne', function () {
    $old = invoiceReminderCardAfter($this, fn ($test) => invoiceReminderPaid($test->company, $test->tradesman, $test->invoice));

    expect($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($old->withdrawal['for'] ?? null)->toBe(Str::lower($this->tradesman))
        ->and(invoiceReminderOutcome($this->company, $old)[InvoiceChangedWithdrawal::NAME] ?? null)->toEqual(['invoice' => '2026000001', 'settled' => true]);
    BlindFake::knows($this->invoice, 'zaplacenou fakturu složka neukazuje; test hlídá, že ji nabídka odmítne');

    $model = invoiceReminderThought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(InvoiceReminderOffer::NOT_OPEN, $this->invoice))
        ->and(invoiceReminderCards($this->company))->toHaveCount(1);
});

it('karta čeká a zaplacená je jiná faktura: karta čeká dál', function () {
    $other = invoiceReminderIssued($this->company, $this->job);

    $card = invoiceReminderCardAfter($this, fn ($test) => invoiceReminderPaid($test->company, $test->tradesman, $other));

    expect($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->withdrawal)->toBeNull();
});

it('karta vznikla už se zbytkem po platbě, kterou log ještě nezpracoval: čeká dál', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    invoiceReminderConsume();
    invoiceReminderPaid($this->company, $this->tradesman, $this->invoice, 500000);
    invoiceReminderThought($this->company, $this->job, $this->invoice);

    invoiceReminderConsume();
    $card = Proposals::load($this->company, invoiceReminderCards($this->company)[0]->id);

    expect($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->payload['command']['input']['reply']['text'] ?? null)->toBe(str_replace('na 12 400 Kč', 'na 7 400 Kč', INVOICE_REMINDER_TEXT));
});

it('karta se zbytkem po platbě čeká a řemeslník platbu stornuje: karta se stáhne s celou částkou', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    $payment = invoiceReminderPaid($this->company, $this->tradesman, $this->invoice, 500000);
    invoiceReminderThought($this->company, $this->job, $this->invoice);
    invoiceReminderConsume();

    expect(CompanyActions::run($this->company, new ReversePayment($payment), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    invoiceReminderConsume();
    $card = Proposals::load($this->company, invoiceReminderCards($this->company)[0]->id);

    expect($card->status)->toBe(ProposalStatus::Withdrawn)
        ->and($card->withdrawal['facts'] ?? null)->toEqual(['invoice' => '2026000001', 'outstanding' => '12 400 Kč']);
});

it('řemeslník kartu schválí dřív, než log zpracuje platbu: log doběhne, karta je schválená a nic neodejde', function () {
    $card = invoiceReminderCardAfter($this, function ($test) {
        invoiceReminderPaid($test->company, $test->tradesman, $test->invoice, 500000);
        Proposals::answer($test->company, $test->tradesman, invoiceReminderCards($test->company)[0]->id, ['decision' => 'approve']);
    });

    expect($card->status)->toBe(ProposalStatus::Answered)
        ->and($card->withdrawal)->toBeNull()
        ->and(invoiceReminders($this->company, $this->room))->toBe([])
        ->and(app(EventConsumers::class)->run())->toBe(0);
});

it('táž událost platby zpracovaná podruhé kartu znovu nestahuje a nic nezdvojí', function () {
    $payment = null;
    $card = invoiceReminderCardAfter($this, function ($test) use (&$payment) {
        $payment = invoiceReminderPaid($test->company, $test->tradesman, $test->invoice, 500000);
    });
    $event = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(PaymentRecorded::class, (string) $payment));

    CompanyContext::run($this->company->id, fn () => app(WithdrawOutdatedReminderCards::class)->handle($event));
    invoiceReminderConsume();

    expect($card->status)->toBe(ProposalStatus::Withdrawn)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('idempotency_key', 'like', 'invoice_changed:%')->count()))->toBe(1)
        ->and(invoiceReminderOutcomeEntries($this->company, (string) $card->withdrawal['for']))->toBe([$card->id]);
});
