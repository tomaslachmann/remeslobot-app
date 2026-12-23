<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Co udělá odpověď na kartě „zákazník se ozval k platbě“ (#1522; zakladatel 22. 12. 2026: „Ano, zapsat úhradu“,
 * „Odejde schválená“; 23. 12. 2026: „Ano, neodejde ve všech třech případech“, „Den, kdy ťuknete“, „Připravit další
 * připomínku na kartu“). Ťuknutí i věta přes `answer_card` zapíšou touž odpověď (`AnswerCardTest`); tady je, co se s ní
 * stane. Kdy otázka připomínku drží, je v `InvoiceReminderPaymentQuestionTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Zaplatil“ s fakturou na kartě | úhrada zbytku se zapíše dnem odpovědi, ne dnem zprávy zákazníka; zařazená připomínka neodejde; myšlení se nebudí |
 * | „Zaplatil“, ale zbytek mezitím klesl | nic se nezapíše, karta skončí neprovedená |
 * | „Zaplatil“ bez faktury na kartě | nic se nezapíše, zařazená připomínka se stáhne hned, myšlení se probudí |
 * | „Nezaplatil, připomeň“, schválená připomínka čeká nebo ji stáhla otázka | odejde ve svém čase bez nové karty; souhlas platí od odpovědi |
 * | zákazník napíše mezi odpovědí a provedením | puštěnou připomínku jeho zpráva zastaví |
 * | „Nezaplatil, připomeň“ a žádná schválená nečeká (není, už odešla, zastavilo ji něco jiného, patří jiné faktuře) | nic neodejde, karta je vyřízená a myšlení se probudí, ať připraví další |
 * | „Nezaplatil, připomeň“ po částečné platbě | připomínka se starou částkou se stáhne hned a myšlení se probudí |
 * | „Nezaplatil, připomeň“ bez faktury na kartě | zařazená připomínka se stáhne hned (kód nehádá fakturu), myšlení se probudí |
 * | „Zatím nepřipomínat“ nebo vlastní slova | zařazená připomínka se stáhne hned; co rozhodl, má Bára ve složce zákazníka i zakázky |
 * | po vlastních slovech si myšlení řekne o připomínku | vznikne nová, o staré Bára neslyší, že odejde |
 * | další připomínka: žádná neodešla / jedna čeká / první odešla | odmítnuto s důvodem / odmítnuto s důvodem / vznikne s textem další připomínky |
 */

uses(CleanDatabase::class);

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

/** Připomínka faktury scény zařazená večer 23. 11.; vrátí ID zprávy. */
function paymentCardQueued(object $test): string
{
    return InvoiceReminders::queued($test->company, $test->job, $test->invoice, $test->room);
}

/** Řemeslník odpoví na otázku `$question` a konzumenti doběhnou. */
function paymentCardAnswered(object $test, string $question, array $answer): void
{
    // Konzument podnětů čte log od prvního běhu: bez něj by „myšlení se (ne)budí“ neříkalo nic.
    InvoiceReminders::consume();
    expect(Proposals::answer($test->company, $test->tradesman, $question, $answer)->ok())->toBeTrue();
    InvoiceReminders::consume();
}

/** Podněty „řemeslník chce připomenout, připrav další“ nad místností scény. */
function paymentCardWanted(object $test): int
{
    return CompanyContext::run($test->company->id, function () use ($test): int {
        $events = DB::table('domain_events')->where('type', 'invoice.reminder_wanted')->where('aggregate_id', $test->invoice)->pluck('id')->all();

        return AssistantCue::query()->whereIn('source_ref', $events)->where('subject_type', CueSubject::ROOM)->where('subject_id', $test->room)->count();
    });
}

/** Zákazník scény napíše SMS `$text`. */
function paymentCardCustomerWrote(object $test, string $text): void
{
    $phone = CompanyContext::run($test->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($test->company, $test->room))->value('value_normalized'));
    expect(Rooms::sms($test->company, (string) $phone, $text)->roomId)->toBe($test->room);
}

it('Zaplatil s fakturou na kartě zapíše úhradu zbytku dnem odpovědi a zařazená připomínka neodejde', function () {
    $message = paymentCardQueued($this);
    Outbound::at('2026-11-23 21:45');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    // Zákazník to napsal v pondělí večer, řemeslník ťukne v úterý těsně před půlnocí a zápis proběhne až ve středu:
    // platí den ťuknutí, ne den zprávy ani den provedení.
    Outbound::at('2026-11-24 23:50');
    InvoiceReminders::consume();
    expect(Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::PAID])->ok())->toBeTrue();
    Outbound::at('2026-11-25 00:10');
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-25 09:00');
    $payment = CompanyContext::run($this->company->id, fn () => DB::table('payments')->first());

    expect(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(InvoiceReminders::outstanding($this->company, $this->invoice))->toBe(0)
        ->and($payment?->amount)->toBe(InvoiceReminders::PAYABLE)
        ->and($payment?->paid_on)->toBe('2026-11-24')
        ->and(Outbound::message($this->company, $message)->status)->toBe(OutboundStatus::Withdrawn)
        // Volba všechno vyřídila sama: myšlení se nebudí a zákazníkovi se nic nepředává.
        ->and(Proposals::settledCue($this->company, $question))->toBeNull()
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1)
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toStartWith('Řemeslník potvrdil, že zákazník fakturu zaplatil.');
});

it('Zaplatil nic nezapíše, když zbytek mezitím klesl nebo karta fakturu nenese', function (bool $onCard, SettlementOutcome $outcome) {
    $message = paymentCardQueued($this);
    $question = InvoiceReminders::question($this->company, $this->room, $onCard ? $this->invoice : null);
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();

    paymentCardAnswered($this, $question, ['option' => PaymentChoices::PAID]);

    expect(Proposals::load($this->company, $question)->outcome)->toBe($outcome)
        ->and(InvoiceReminders::outstanding($this->company, $this->invoice))->toBe(InvoiceReminders::PAYABLE - 500000)
        // Neprovedená karta mezi odpověďmi ve složce není; bez faktury tam je a Bára se zamyslí, ke které platba patří.
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room))->toHaveCount($onCard ? 0 : 1)
        ->and(Proposals::settledCue($this->company, $question) !== null || $onCard)->toBeTrue()
        // Bez faktury se zařazená připomínka stáhne hned: řekl, že zaplatil.
        ->and(Outbound::message($this->company, $message)->status)->toBe($onCard ? OutboundStatus::Queued : OutboundStatus::Withdrawn);
})->with([
    'zbytek klesl' => [true, SettlementOutcome::Failed],
    'karta bez faktury' => [false, SettlementOutcome::Answered],
]);

it('Nezaplatil, připomeň pustí schválenou připomínku bez nové karty a souhlas platí od odpovědi', function (bool $afterStop) {
    $message = paymentCardQueued($this);
    Outbound::at('2026-11-23 21:45');
    paymentCardCustomerWrote($this, 'Platil jsem hotově.');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    if ($afterStop) {
        Outbound::dispatch('2026-11-24 09:00');
        expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
    }
    Outbound::at('2026-11-24 09:10');
    InvoiceReminders::consume();
    $cards = count(Outbound::proposals($this->company));
    $answered = now()->toImmutable();

    expect(Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::REMIND])->ok())->toBeTrue();
    // Provedení přijde o pět minut později: souhlas platí od odpovědi.
    Outbound::at('2026-11-24 09:15');
    InvoiceReminders::consume();
    $released = Outbound::message($this->company, $message);

    expect($released->status)->toBe(OutboundStatus::Queued)
        ->and($released->attempt)->toBe($afterStop ? 2 : 1)
        ->and($released->confirmed_at?->eq($answered))->toBeTrue();

    Outbound::dispatch('2026-11-24 09:30');

    expect(array_map(fn ($sent) => $sent->status, InvoiceReminders::messages($this->company, $this->room)))->toBe([OutboundStatus::Sent])
        ->and(Outbound::proposals($this->company))->toHaveCount($cards)
        // Volba všechno vyřídila sama: myšlení se nebudí, ať se řemeslníka neptá znovu (živá zkouška 22. 12.).
        ->and(Proposals::settledCue($this->company, $question))->toBeNull()
        ->and(paymentCardWanted($this))->toBe(0)
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toContain('se tím pustila a odejde sama');
})->with(['před odesláním' => false, 'po stažení' => true]);

it('zákazník napíše mezi odpovědí Nezaplatil, připomeň a jejím provedením: puštěnou připomínku jeho zpráva zastaví', function () {
    $message = paymentCardQueued($this);
    Outbound::at('2026-11-23 21:45');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    Outbound::at('2026-11-24 09:00');
    InvoiceReminders::consume();

    expect(Proposals::answer($this->company, $this->tradesman, $question, ['option' => PaymentChoices::REMIND])->ok())->toBeTrue();
    Outbound::at('2026-11-24 09:03');
    paymentCardCustomerWrote($this, 'Tady je potvrzení o platbě.');
    Outbound::at('2026-11-24 09:05');
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 09:30');

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('customer_wrote');
});

it('Nezaplatil, připomeň, když schválená připomínka nečeká: nic neodejde, karta je vyřízená a myšlení se probudí pro další', function (Closure $given, array $statuses) {
    $given($this);
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    $confirmed = fn () => array_map(fn ($message) => $message->confirmed_at?->toIso8601String(), InvoiceReminders::messages($this->company, $this->room));
    $before = $confirmed();
    Outbound::at('2026-11-24 09:10');

    paymentCardAnswered($this, $question, ['option' => PaymentChoices::REMIND]);

    expect(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(array_map(fn ($message) => $message->status, InvoiceReminders::messages($this->company, $this->room)))->toBe($statuses)
        // Souhlas se neobnovil ani u zprávy, která patří k jiné faktuře, a volba platby se zákazníkovi nepředává.
        ->and($confirmed())->toBe($before)
        ->and(CompanyContext::run($this->company->id, fn () => app(RelayedAnswers::class)->toCustomer(Proposal::query()->findOrFail($question))))->toBeFalse()
        ->and(paymentCardWanted($this))->toBe(1)
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toContain('Je potřeba připravit další připomínku');
})->with([
    'žádná připomínka' => [fn (object $test) => null, []],
    'připomínka už odešla' => [function (object $test) {
        paymentCardQueued($test);
        Outbound::dispatch('2026-11-24 09:00');
    }, [OutboundStatus::Sent]],
    'připomínku zastavilo něco jiného' => [function (object $test) {
        $message = paymentCardQueued($test);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['status' => 'withdrawn', 'status_reason' => 'customer_wrote']);
    }, [OutboundStatus::Withdrawn]],
    'připomínka k jiné faktuře' => [function (object $test) {
        $message = paymentCardQueued($test);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['idempotency_key' => ReminderMessageKey::of('jiny', '0190a0a0-0000-7000-8000-00000000000f')]);
    }, [OutboundStatus::Queued]],
]);

it('Nezaplatil, připomeň po částečné platbě: připomínka se starou částkou se stáhne hned a myšlení se probudí', function () {
    $message = paymentCardQueued($this);
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    Outbound::at('2026-11-23 21:50');

    paymentCardAnswered($this, $question, ['option' => PaymentChoices::REMIND]);

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('invoice_not_open')
        ->and(Proposals::load($this->company, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(paymentCardWanted($this))->toBe(1)
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room)[0]['choice'])->toContain('zatím nic neodešlo');
});

it('odpověď, kterou připomenutí nechtěl nebo u které kód nezná fakturu, stáhne zařazenou připomínku hned a Bára má ve složce, co rozhodl', function (bool $onCard, array $answer, array $said, bool $cues) {
    $message = paymentCardQueued($this);
    Outbound::at('2026-11-23 21:45');
    $question = InvoiceReminders::question($this->company, $this->room, $onCard ? $this->invoice : null);

    paymentCardAnswered($this, $question, $answer);

    // Před ranním odesláním: zpráva je stažená už teď, ne až při přeověření.
    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME)
        ->and(InvoiceReminders::answers($this->company, CueSubject::ROOM, $this->room))->toBe([['ref' => "proposals/{$question}", ...$said]])
        ->and(InvoiceReminders::answers($this->company, CueSubject::JOB, $this->job))->toBe([['ref' => "proposals/{$question}", ...$said]])
        ->and(Proposals::settledCue($this->company, $question) !== null)->toBe($cues)
        ->and(paymentCardWanted($this))->toBe(0);
})->with([
    'ano, zaplatil' => [true, ['text' => 'Ano, zaplatil.'], ['answer' => 'Ano, zaplatil.'], true],
    'zavolám mu sám' => [true, ['text' => 'Zavolám mu sám.'], ['answer' => 'Zavolám mu sám.'], true],
    'zatím nepřipomínat' => [true, ['option' => PaymentChoices::HOLD], ['choice' => 'Řemeslník nechce zákazníkovi platbu zatím připomínat. Připomínka, která čekala na odeslání, neodejde. Novou nepřipravuj, dokud se nestane něco nového: uplyne termín, který zákazník slíbil, nebo si o ni řemeslník řekne.'], false],
    'připomeň bez faktury na kartě' => [false, ['option' => PaymentChoices::REMIND], ['choice' => 'Řemeslník řekl, že zákazník nezaplatil a máš mu platbu připomenout. Připomínka, která čekala na odeslání, neodejde, protože u otázky nebyla jedna určitá faktura. Připrav připomínku k faktuře, které se to týká; když to nepoznáš, zeptej se řemeslníka, ke které.'], true],
]);

it('po vlastních slovech si myšlení řekne o připomínku: vznikne nová a o staré neslyší, že odejde', function () {
    $message = paymentCardQueued($this);
    Outbound::at('2026-11-23 21:45');
    paymentCardAnswered($this, InvoiceReminders::question($this->company, $this->room, $this->invoice), ['text' => 'Nezaplatil, pošli mu to.']);
    Outbound::at('2026-11-23 21:50');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->not->toContain(sprintf(TemplateGuards::QUEUED, InvoiceReminderTemplate::NAME))
        ->and(array_map(fn ($sent) => [$sent->id === $message, $sent->status], InvoiceReminders::messages($this->company, $this->room)))->toBe([[true, OutboundStatus::Withdrawn], [false, OutboundStatus::Queued]]);
});

it('další připomínka jde, jen když první už odešla a žádná nečeká', function (Closure $given, ?string $refusal) {
    GrantedAreas::install(granted: true);
    $given($this);

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice, InvoiceNextReminderTemplate::NAME);
    $next = array_values(array_filter(InvoiceReminders::messages($this->company, $this->room), fn ($message) => $message->template === InvoiceNextReminderTemplate::NAME));

    if ($refusal !== null) {
        expect(ReplyTurns::results($model)[0][0])->toContain(sprintf($refusal, $this->invoice))->and($next)->toBe([]);

        return;
    }
    expect($next)->toHaveCount(1)
        ->and($next[0]->body)->toEndWith('Připomínám fakturu 2026000001 na 12 400 Kč se splatností 19. listopadu, VS 2026000001. Prosíme o úhradu, případně se ozvěte, kdyby bylo něco v nepořádku.')
        ->and($next[0]->body)->not->toContain('upomín')
        // Ani první připomínka podruhé nejde a odkáže na další.
        ->and(ReplyTurns::results(InvoiceReminders::thought($this->company, $this->job, $this->invoice))[0][0])->toContain(sprintf(InvoiceReminderOffer::ALREADY_SENT, $this->invoice));

    // Před odesláním se přeověří proti své šabloně, ne proti první: text pořád platí, takže odejde.
    Outbound::dispatch('2026-11-25 09:30');

    expect(Outbound::message($this->company, $next[0]->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'žádná neodešla' => [fn (object $test) => Outbound::at('2026-11-24 09:00'), InvoiceNextReminderOffer::NONE_SENT],
    'první čeká na odeslání' => [fn (object $test) => paymentCardQueued($test), InvoiceNextReminderOffer::ONE_WAITS],
    'první odešla' => [function (object $test) {
        paymentCardQueued($test);
        Outbound::dispatch('2026-11-24 09:00');
        Outbound::at('2026-11-25 09:00');
    }, null],
]);
