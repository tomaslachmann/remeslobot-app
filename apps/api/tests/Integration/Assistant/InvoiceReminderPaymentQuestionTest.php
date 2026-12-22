<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredPaymentQuestions\AnsweredPaymentQuestions;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\RoutesMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Steps\AssistantStep;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Připomínka platby faktury a otázka „zákazník se ozval k platbě“ (#1522, příběh 105, UC-5; zakladatel 22. 12. 2026:
 * „Ano, jedna karta o platbě“, „Ano, zapsat úhradu“, „Odejde schválená“). Otázka je předání s tématem `payment`, které
 * založí Bára; text testy nechávají stejný, kód ho nečte. Poznámka zákazníka pro paměť připomínky neovlivňuje.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká otázka na platbu | připomínka ani karta nevznikne, Bára ví proč |
 * | otázka je jiného zákazníka, je vyřízená, nebo čeká jen poznámka o penězích | připomínka se zařadí |
 * | otázka přijde mezi zařazením a odesláním a čeká | zpráva stažená (`payment_question`), důvod je ve složce zákazníka |
 * | „Zaplatil“ s fakturou na kartě | úhrada zbytku se zapíše dnem, kdy to zákazník řekl; zařazená připomínka neodejde; myšlení se nebudí |
 * | „Zaplatil“, ale zbytek se mezitím změnil | nic se nezapíše, karta skončí neprovedená |
 * | „Zaplatil“ bez faktury na kartě | nic se nezapíše, myšlení se probudí |
 * | „Nezaplatil, připomeň“ před odesláním | schválená připomínka odejde ve svém čase, žádná nová karta |
 * | „Nezaplatil, připomeň“ po stažení připomínky | zařadí se jako nový pokus a odejde, žádná nová karta |
 * | „Nezaplatil, připomeň“ a žádná schválená připomínka nečeká, zastavilo ji něco jiného nebo už odešla | nic se nezařadí, karta skončí neprovedená |
 * | „Zatím nepřipomínat“ nebo vlastní slova před odesláním | zařazená neodejde; co rozhodl, má Bára ve složce zákazníka i zakázky |
 * | otázka čeká v místnosti sloučené do zákazníkovy | drží stejně; odpověď na ni je ve složce |
 * | otázka, jejíž vyřízení se neprovedlo (stav `failed`) | mezi odpověďmi ve složce není |
 * | zákazník po zařazení napíše a otázka vznikne | stažená pro otázku, ne „zákazník napsal“ |
 * | potvrzená zpráva (`confirmed_at`): otázka čeká / byla vyřízená před souhlasem | stažená bez nové otázky / odejde |
 * | karta připomínky čeká, přijde otázka, řemeslník kartu schválí | nic neodejde, karta skončí s důvodem |
 * | čeká otázka a faktura je zaplacená | Bára se dozví, že není co připomínat, ne o otázce |
 * | čeká karta připomínky a přijde otázka | karta ve výpisu nemá příjemce |
 * | karta s platným zbytkem čeká, log teprve zpracuje platbu, čeká otázka | karta čeká dál |
 * | otázka se zapíše, zatímco odesílání čeká na zámek místnosti | připomínka neodejde |
 * | jiná zahajovaná zpráva u zákazníka s otázkou | odejde |
 */

uses(CleanDatabase::class);

/** Zpráva zákazníka, na kterou otázka na platbu vznikla. */
const PAYMENT_QUESTION_INPUT = '0190a0a0-0000-7000-8000-000000000001';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-05 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->job = DocumentDrafts::job($this->company);
    Issuing::bankAccount($this->company);
    $this->invoice = InvoiceReminders::issued($this->company, $this->job);
    $this->room = CreditNotes::room($this->company, $this->invoice);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Čekající otázka na platbu v místnosti `$room`, s fakturou `$invoice` na kartě (zbývá `$outstanding`); vrátí ID otázky.
 * Zákazník to řekl teď na hodinách testu.
 */
function paymentQuestionRaised(Company $company, string $room, ?string $invoice = null, int $outstanding = InvoiceReminders::PAYABLE): string
{
    // Otázku zakládá tah se zákazníkem jako ve skutečnosti: výsledek karty bez tahu by šel jen do rozhovoru řemeslníka.
    return Proposals::id(Proposals::send($company, Proposals::make('question', [
        'kind' => HandoffContent::NAME, 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => PAYMENT_QUESTION_INPUT,
        'pending_tools' => [], 'customer_notified' => true, 'topic_kind' => DecisionTopic::PAYMENT, 'requested_discount_bp' => null, 'quote_id' => null,
        PaymentChoices::FIELD => ['said_at' => now()->utc()->toAtomString(), ...($invoice === null ? [] : ['invoice' => ['document_id' => $invoice, 'number' => '2026000001', 'outstanding' => $outstanding, 'currency' => 'CZK']])],
    ], $room, turnId: Turns::finished($company, AssistantMode::Customer, $room))));
}

/** Kolik na faktuře `$invoice` zbývá zaplatit. */
function paymentQuestionOutstanding(Company $company, string $invoice): int
{
    return CompanyContext::run($company->id, fn () => DocumentBilling::outstanding(Document::query()->findOrFail($invoice)));
}

/** @return list<array<string, mixed>> odpovědi na otázky na platbu ve složce, bez času */
function paymentQuestionAnswers(Company $company, string $type, string $id): array
{
    return array_map(fn (array $row) => array_diff_key($row, ['at' => true]), Dossiers::of($company, $type, $id, now()->toImmutable())['observations'][AnsweredPaymentQuestions::NAME] ?? []);
}

/** Připomínka zařazená večer 23. 11., která čeká na ráno; vrátí ID zprávy. */
function paymentQuestionQueuedReminder(object $test): string
{
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 21:30');
    InvoiceReminders::thought($test->company, $test->job, $test->invoice);
    $queued = InvoiceReminders::messages($test->company, $test->room);
    expect($queued)->toHaveCount(1)->and($queued[0]->status)->toBe(OutboundStatus::Queued);

    return $queued[0]->id;
}

it('čeká otázka na platbu: připomínka ani karta nevznikne a Bára ví proč', function (bool $granted) {
    GrantedAreas::install(granted: $granted);
    paymentQuestionRaised($this->company, $this->room, $this->invoice);
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceReminderOffer::PAYMENT_QUESTION_WAITS)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([])
        ->and(InvoiceReminders::cards($this->company))->toBe([]);
})->with(['zprávy povolené' => true, 'zprávy na kartu' => false]);

it('co připomínku nedrží: připomínka se zařadí', function (Closure $given) {
    GrantedAreas::install(granted: true);
    $given($this);
    InvoiceReminders::consume();
    Outbound::at('2026-11-23 09:00');

    InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(InvoiceReminders::messages($this->company, $this->room))->toHaveCount(1);
})->with([
    'otázka jiného zákazníka' => [fn (object $test) => paymentQuestionRaised($test->company, Proposals::room($test->company, '+420777999888'))],
    'čekající poznámka zákazníka o penězích' => [fn (object $test) => Proposals::raise($test->company, 'question', ['kind' => 'customer_note', 'text' => 'Už je to vyřízené.', 'about_money' => true], $test->room)],
    'řemeslník odpověděl Zatím nepřipomínat' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, paymentQuestionRaised($test->company, $test->room), ['option' => PaymentChoices::HOLD])],
    'řemeslník odpověděl Nezaplatil, připomeň' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, paymentQuestionRaised($test->company, $test->room), ['option' => PaymentChoices::REMIND])],
    'řemeslník odpověděl vlastními slovy' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, paymentQuestionRaised($test->company, $test->room), ['text' => 'Nezaplatil.'])],
]);

it('otázka mezi zařazením a odesláním připomínku zastaví a důvod je ve složce zákazníka', function () {
    $message = paymentQuestionQueuedReminder($this);
    paymentQuestionRaised($this->company, $this->room, $this->invoice);

    Outbound::dispatch('2026-11-24 09:00');
    $messages = Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['recent_messages'];

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME)
        ->and(array_column($messages, 'why_not_sent'))->toBe(['Neodešla, protože se zákazník mezitím ozval k platbě a rozhodoval o tom řemeslník.']);
});

it('Zaplatil s fakturou na kartě zapíše úhradu zbytku dnem, kdy to zákazník řekl, a zařazená připomínka neodejde', function () {
    $message = paymentQuestionQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $question = paymentQuestionRaised($this->company, $this->room, $this->invoice);
    Outbound::at('2026-11-24 07:30');
    // Konzument podnětů čte log od prvního běhu: bez něj by „myšlení se nebudí“ neříkalo nic.
    InvoiceReminders::consume();

    expect(Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::PAID])->ok())->toBeTrue();
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 09:00');
    $payment = CompanyContext::run($this->company->id, fn () => DB::table('payments')->first());

    expect(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(paymentQuestionOutstanding($this->company, $this->invoice))->toBe(0)
        ->and($payment?->amount)->toBe(InvoiceReminders::PAYABLE)
        ->and($payment?->paid_on)->toBe('2026-11-23')
        ->and(Outbound::message($this->company, $message)->status)->toBe(OutboundStatus::Withdrawn)
        // Volba všechno vyřídila sama: myšlení se nebudí a zákazníkovi se nic nepředává.
        ->and(Proposals::settledCue($this->company, $question))->toBeNull()
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1)
        ->and(paymentQuestionAnswers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toStartWith('Řemeslník potvrdil, že zákazník fakturu zaplatil.');
});

it('Zaplatil nic nezapíše, když se zbytek mezitím změnil nebo karta fakturu nenese', function (bool $onCard, SettlementOutcome $outcome) {
    $question = paymentQuestionRaised($this->company, $this->room, $onCard ? $this->invoice : null);
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();

    // Konzument podnětů čte log od prvního běhu: bez něj by odpověď na kartu minul.
    InvoiceReminders::consume();
    Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::PAID]);
    InvoiceReminders::consume();

    expect(Proposals::load($this->company, $question)->outcome)->toBe($outcome)
        ->and(paymentQuestionOutstanding($this->company, $this->invoice))->toBe(InvoiceReminders::PAYABLE - 500000)
        // Neprovedená karta mezi odpověďmi ve složce není; bez faktury tam je a Bára se zamyslí, ke které platba patří.
        ->and(paymentQuestionAnswers($this->company, CueSubject::ROOM, $this->room))->toHaveCount($onCard ? 0 : 1)
        ->and(Proposals::settledCue($this->company, $question) !== null || $onCard)->toBeTrue();
})->with([
    'zbytek se změnil' => [true, SettlementOutcome::Failed],
    'karta bez faktury' => [false, SettlementOutcome::Answered],
]);

it('Nezaplatil, připomeň pustí schválenou připomínku bez nové karty', function (bool $afterStop, ?string $invoiceOnCard) {
    $message = paymentQuestionQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $phone = CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($this->company, $this->room))->value('value_normalized'));
    Rooms::sms($this->company, (string) $phone, 'Platil jsem hotově.');
    $question = paymentQuestionRaised($this->company, $this->room, $invoiceOnCard === null ? null : $this->invoice);
    if ($afterStop) {
        Outbound::dispatch('2026-11-24 09:00');
        expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
    }
    Outbound::at('2026-11-24 09:10');
    InvoiceReminders::consume();
    $cards = count(Outbound::proposals($this->company));

    expect(Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::REMIND])->ok())->toBeTrue();
    InvoiceReminders::consume();
    $released = Outbound::message($this->company, $message);

    expect($released->status)->toBe(OutboundStatus::Queued)
        ->and($released->attempt)->toBe($afterStop ? 2 : 1)
        ->and($released->confirmed_at?->eq(now()))->toBeTrue();

    Outbound::dispatch('2026-11-24 09:30');

    expect(array_map(fn ($sent) => $sent->status, InvoiceReminders::messages($this->company, $this->room)))->toBe([OutboundStatus::Sent])
        ->and(Outbound::proposals($this->company))->toHaveCount($cards)
        // Volba všechno vyřídila sama: myšlení se nebudí, ať se řemeslníka neptá znovu (živá zkouška 22. 12.).
        ->and(Proposals::settledCue($this->company, $question))->toBeNull()
        ->and(paymentQuestionAnswers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toStartWith('Řemeslník řekl, že zákazník nezaplatil a máš mu platbu připomenout.');
})->with(['před odesláním' => false, 'po stažení' => true])->with(['faktura na kartě' => 'invoice', 'karta bez faktury' => null]);

it('Nezaplatil, připomeň nic nezařadí, když schválená připomínka nečeká: karta skončí neprovedená', function (Closure $given, array $statuses) {
    $given($this);
    $question = paymentQuestionRaised($this->company, $this->room, $this->invoice);

    InvoiceReminders::consume();
    $confirmed = fn () => array_map(fn ($message) => $message->confirmed_at?->toIso8601String(), InvoiceReminders::messages($this->company, $this->room));
    $before = $confirmed();
    Outbound::at('2026-11-24 09:10');
    Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::REMIND]);
    InvoiceReminders::consume();

    expect(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(array_map(fn ($message) => $message->status, InvoiceReminders::messages($this->company, $this->room)))->toBe($statuses)
        // Souhlas se neobnovil ani u zprávy, která patří k jiné faktuře, a volba platby se zákazníkovi nepředává.
        ->and($confirmed())->toBe($before)
        ->and(CompanyContext::run($this->company->id, fn () => app(RelayedAnswers::class)->toCustomer(Proposal::query()->findOrFail($question))))->toBeFalse()
        // Neprovedená karta mezi odpověďmi ve složce není: výsledek jde řemeslníkovi do rozhovoru.
        ->and(paymentQuestionAnswers($this->company, CueSubject::ROOM, $this->room))->toBe([]);
})->with([
    'žádná připomínka' => [fn (object $test) => null, []],
    'připomínka už odešla' => [function (object $test) {
        paymentQuestionQueuedReminder($test);
        Outbound::dispatch('2026-11-24 09:00');
    }, [OutboundStatus::Sent]],
    'připomínku zastavilo něco jiného' => [function (object $test) {
        $message = paymentQuestionQueuedReminder($test);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['status' => 'withdrawn', 'status_reason' => 'customer_wrote']);
    }, [OutboundStatus::Withdrawn]],
    'připomínka k jiné faktuře' => [function (object $test) {
        $message = paymentQuestionQueuedReminder($test);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['idempotency_key' => ReminderMessageKey::of('jiny', '0190a0a0-0000-7000-8000-00000000000f')]);
    }, [OutboundStatus::Queued]],
]);

it('otázku, která přišla po zařazení, řemeslník do odeslání vyřídí bez připomenutí: zařazená neodejde a co rozhodl, má Bára ve složce', function (array $answer, array $said, ?string $at) {
    $message = paymentQuestionQueuedReminder($this);
    // Bez posunu vznikne otázka v téže sekundě jako zařazená zpráva: i ta ji zastaví (`>=` v `PaymentQuestions::raisedSince()`).
    if ($at !== null) {
        Outbound::at($at);
    }
    $question = paymentQuestionRaised($this->company, $this->room, $this->invoice);
    Proposals::answer($this->company, $this->tradesman, $question, $answer);
    InvoiceReminders::consume();

    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME)
        ->and(paymentQuestionAnswers($this->company, CueSubject::ROOM, $this->room))->toBe([['ref' => "proposals/{$question}", ...$said]])
        ->and(paymentQuestionAnswers($this->company, CueSubject::JOB, $this->job))->toBe([['ref' => "proposals/{$question}", ...$said]]);
})->with([
    'ano, zaplatil' => [['text' => 'Ano, zaplatil.'], ['answer' => 'Ano, zaplatil.']],
    'zaplatí v pátek' => [['text' => 'Pošle to v pátek, do té doby ho nech.'], ['answer' => 'Pošle to v pátek, do té doby ho nech.']],
    'zatím nepřipomínat' => [['option' => PaymentChoices::HOLD], ['choice' => 'Řemeslník nechce zákazníkovi platbu zatím připomínat. Připomínka, která čekala na odeslání, neodejde. Novou nepřipravuj, dokud se nestane něco nového: uplyne termín, který zákazník slíbil, nebo si o ni řemeslník řekne.']],
])->with(['o čtvrt hodiny později' => ['2026-11-23 21:45'], 'v téže sekundě' => [null]]);

it('otázka v místnosti sloučené do zákazníkovy drží připomínku stejně a odpověď na ni je ve složce', function () {
    GrantedAreas::install(granted: true);
    $merged = Proposals::room($this->company, '+420777999888');
    $note = paymentQuestionRaised($this->company, $merged);
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $merged)->update(['assigned_room_id' => $this->room]);
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceReminderOffer::PAYMENT_QUESTION_WAITS)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);

    Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    InvoiceReminders::consume();

    expect(array_column(Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['observations'][AnsweredPaymentQuestions::NAME], 'answer'))->toBe(['Nezaplatil.']);
});

it('zákazník po zařazení napíše a vznikne otázka: stáhne ji otázka, i když ji řemeslník vyřídí', function (bool $settled) {
    $message = paymentQuestionQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $phone = CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($this->company, $this->room))->value('value_normalized'));
    expect(Rooms::sms($this->company, (string) $phone, 'Platil jsem hotově.')->roomId)->toBe($this->room);
    $note = paymentQuestionRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    }

    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
})->with(['otázka čeká' => false, 'otázka vyřízená' => true]);

it('potvrzená připomínka: čekající starší otázka ji stáhne bez „Poslat i tak?“, vyřízená před souhlasem nedrží', function (bool $settled) {
    $message = paymentQuestionQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $note = paymentQuestionRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    }
    Outbound::at('2026-11-23 22:00');
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['confirmed_at' => now()]);

    Outbound::dispatch('2026-11-24 09:00');
    InvoiceReminders::consume();

    expect(Outbound::message($this->company, $message))->status->toBe($settled ? OutboundStatus::Sent : OutboundStatus::Withdrawn)
        ->and(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal) => isset($proposal->payload['withdrawal'])))->toBe([]);
})->with(['otázka čeká' => false, 'otázka vyřízená' => true]);

it('u zaplacené faktury Bára neslyší o otázce, ale že není co připomínat', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 09:00');
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, InvoiceReminders::PAYABLE), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    paymentQuestionRaised($this->company, $this->room);
    BlindFake::knows($this->invoice, 'zaplacená faktura ve složce mezi doklady k úhradě není; fake ji posílá schválně');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(InvoiceReminderOffer::NOT_OPEN, $this->invoice));
});

it('karta připomínky s čekající otázkou nemá ve výpisu příjemce', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    $route = fn (): ?MessageRoute => CompanyContext::run($this->company->id, function (): ?MessageRoute {
        $card = InvoiceReminders::cards($this->company)[0];
        [$command, $call] = ApprovalCall::stored($card->payload, app(DeferredCommands::class)) ?? throw new LogicException('Karta nemá uložený příkaz.');

        return $command instanceof RoutesMessage ? $command->route($call->input, $card) : null;
    });
    expect($route())->not->toBeNull();

    paymentQuestionRaised($this->company, $this->room);

    expect($route())->toBeNull();
});

it('karta připomínky čeká a přijde otázka: schválená nic nepošle a skončí s důvodem; po vyřízení otázky odejde', function (bool $settled) {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    $note = paymentQuestionRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['option' => PaymentChoices::HOLD]);
    }
    Outbound::at('2026-11-23 09:05');

    InvoiceReminders::approve($this->company, $this->tradesman);
    $card = Proposals::load($this->company, InvoiceReminders::cards($this->company)[0]->id);
    $reasons = CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('proposal_id', $card->id)->where('kind', 'discarded')->get()->map(fn (AssistantStep $step) => $step->result['reason'] ?? null)->all());

    expect($card->outcome)->toBe($settled ? SettlementOutcome::Approved : SettlementOutcome::Failed)
        ->and($reasons)->toBe($settled ? [] : [InvoiceReminderOffer::PAYMENT_QUESTION_WAITS])
        ->and(InvoiceReminders::messages($this->company, $this->room))->toHaveCount($settled ? 1 : 0);
})->with(['otázka čeká' => false, 'otázka vyřízená' => true]);

it('karta s platným zbytkem čeká dál, i když ji drží otázka a log teprve zpracuje platbu', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::consume();
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    paymentQuestionRaised($this->company, $this->room);

    InvoiceReminders::consume();

    expect(Proposals::load($this->company, InvoiceReminders::cards($this->company)[0]->id)->status)->toBe(ProposalStatus::Pending);
});

it('otázka zapsaná, zatímco odesílání čeká na zámek místnosti, připomínku zastaví', function () {
    $message = paymentQuestionQueuedReminder($this);
    $person = (string) Outbound::roomPerson($this->company, $this->room);
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('room', "{$this->company->id}:person:{$person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start(<<<'PHP'
            Tests\Support\Outbound::at('2026-11-24 09:00');
            Illuminate\Support\Facades\DB::statement("set application_name = 'payment_question_race'");
            app(App\Domain\Rooms\Outbound\Dispatch\Dispatcher::class)->dispatchQueued($argv[1], $argv[2]);
            PHP, [$this->company->id, $message]);
        AppProcess::waitUntilBlocked('payment_question_race', 1, [$process]);
        paymentQuestionRaised($this->company, $this->room);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
});

it('jinou zahajovanou zprávu otázka na platbu nedrží', function () {
    paymentQuestionRaised($this->company, $this->room);
    Outbound::at('2026-11-23 09:00');
    $other = Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-23 09:05');

    expect(Outbound::message($this->company, $other->id)->status)->toBe(OutboundStatus::Sent);
});
