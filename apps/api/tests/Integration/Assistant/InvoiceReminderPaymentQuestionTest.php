<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredPaymentQuestions\AnsweredPaymentQuestions;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\RoutesMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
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
 * Co udělají odpovědi na kartě, je v `PaymentCardAnswersTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká otázka na platbu | připomínka ani karta nevznikne, Bára ví proč |
 * | otázka je jiného zákazníka, je vyřízená, nebo čeká jen poznámka o penězích | připomínka se zařadí |
 * | otázka přijde mezi zařazením a odesláním a čeká | zpráva stažená (`payment_question`), důvod je ve složce zákazníka |
 * | otázka čeká v místnosti sloučené do zákazníkovy | drží stejně; odpověď na ni je ve složce |
 * | zákazník po zařazení napíše a otázka vznikne | stažená pro otázku, ne „zákazník napsal“ |
 * | potvrzená zpráva (`confirmed_at`): otázka čeká / byla vyřízená před souhlasem | stažená bez nové otázky / odejde |
 * | čeká otázka vlastním textem s tématem `payment` (`ask_tradesman`) | drží připomínku stejně jako karta s volbami |
 * | čeká otázka na platbu a zapsaná částečná platba probudí myšlení nad zakázkou | složka zakázky otázku ukáže (bez `job_id`) a druhá otázka `payment` nevznikne; otázka na jiné téma ano |
 * | otázka čeká u jiného zákazníka | složka zakázky ji neukáže a otázka `payment` nad zakázkou vznikne |
 * | řemeslník zapíše úhradu faktury jinudy, zatímco otázka na ni čeká | otázka se stáhne; s částečnou úhradou čeká dál |
 * | karta připomínky čeká, přijde otázka, řemeslník kartu schválí | nic neodejde, karta skončí s důvodem |
 * | čeká otázka a faktura je zaplacená | Bára se dozví, že není co připomínat, ne o otázce |
 * | čeká karta připomínky a přijde otázka | karta ve výpisu nemá příjemce |
 * | karta s platným zbytkem čeká, log teprve zpracuje platbu, čeká otázka | karta čeká dál |
 * | otázka se zapíše, zatímco odesílání čeká na zámek místnosti | připomínka neodejde |
 * | jiná zahajovaná zpráva u zákazníka s otázkou | odejde |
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

it('čeká otázka na platbu: připomínka ani karta nevznikne a Bára ví proč', function (bool $granted) {
    GrantedAreas::install(granted: $granted);
    InvoiceReminders::question($this->company, $this->room, $this->invoice);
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
    'otázka jiného zákazníka' => [fn (object $test) => InvoiceReminders::question($test->company, Proposals::room($test->company, '+420777999888'))],
    'čekající poznámka zákazníka o penězích' => [fn (object $test) => Proposals::raise($test->company, 'question', ['kind' => 'customer_note', 'text' => 'Už je to vyřízené.', 'about_money' => true], $test->room)],
    'řemeslník odpověděl Zatím nepřipomínat' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, InvoiceReminders::question($test->company, $test->room), ['option' => PaymentChoices::HOLD])],
    'řemeslník odpověděl Nezaplatil, připomeň' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, InvoiceReminders::question($test->company, $test->room), ['option' => PaymentChoices::REMIND])],
    'řemeslník odpověděl vlastními slovy' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, InvoiceReminders::question($test->company, $test->room), ['text' => 'Nezaplatil.'])],
]);

it('otázka mezi zařazením a odesláním připomínku zastaví a důvod je ve složce zákazníka', function () {
    $message = InvoiceReminders::queued($this->company, $this->job, $this->invoice, $this->room);
    InvoiceReminders::question($this->company, $this->room, $this->invoice);

    Outbound::dispatch('2026-11-24 09:00');
    $messages = Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['recent_messages'];

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME)
        ->and(array_column($messages, 'why_not_sent'))->toBe(['Neodešla, protože se zákazník mezitím ozval k platbě a rozhodoval o tom řemeslník.']);
});

it('otázka v místnosti sloučené do zákazníkovy drží připomínku stejně a odpověď na ni je ve složce', function () {
    GrantedAreas::install(granted: true);
    $merged = Proposals::room($this->company, '+420777999888');
    $note = InvoiceReminders::question($this->company, $merged);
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
    $message = InvoiceReminders::queued($this->company, $this->job, $this->invoice, $this->room);
    Outbound::at('2026-11-23 21:45');
    $phone = CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($this->company, $this->room))->value('value_normalized'));
    expect(Rooms::sms($this->company, (string) $phone, 'Platil jsem hotově.')->roomId)->toBe($this->room);
    $note = InvoiceReminders::question($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    }

    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
})->with(['otázka čeká' => false, 'otázka vyřízená' => true]);

it('potvrzená připomínka: čekající starší otázka ji stáhne bez „Poslat i tak?“, vyřízená před souhlasem nedrží', function (bool $settled) {
    $message = InvoiceReminders::queued($this->company, $this->job, $this->invoice, $this->room);
    Outbound::at('2026-11-23 21:45');
    // Otázka vlastním textem: odpověď na ni nemá příkaz, takže zařazenou zprávu nestáhne hned a rozhoduje až přeověření.
    $note = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Zaplatil Novák?', 'topic_kind' => DecisionTopic::PAYMENT], $this->room));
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

it('otázka vlastním textem s tématem payment drží připomínku stejně jako karta s volbami', function () {
    GrantedAreas::install(granted: true);
    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Zaplatil Novák?', 'options' => ['Ano', 'Ne'], 'topic_kind' => DecisionTopic::PAYMENT], $this->room);
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceReminderOffer::PAYMENT_QUESTION_WAITS)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);
});

it('myšlení nad zakázkou čekající otázku na platbu z místnosti zákazníka vidí a druhou nepoloží', function (bool $sameCustomer, string $topic, int $asked) {
    $question = InvoiceReminders::question($this->company, $sameCustomer ? $this->room : Proposals::room($this->company, '+420777999888'), $sameCustomer ? $this->invoice : null);
    CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman));
    $waiting = Dossiers::of($this->company, CueSubject::JOB, $this->job, now()->toImmutable())['open_items']['waiting_for_tradesman'] ?? [];

    $model = InvoiceReminders::thinks($this->company, $this->job, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['question' => 'Má zákazník doplatit zbytek, nebo mu to mám připomenout?', DecisionTopic::FIELD => $topic], id: 'call_ask'),
        ReplyTurns::silent(),
    ]);
    $result = ReplyTurns::results($model)[0][0];

    expect(array_column($waiting, 'id'))->toBe($sameCustomer ? [$question] : [])
        ->and(array_column($waiting, 'topic'))->toBe($sameCustomer ? [DecisionTopic::PAYMENT] : [])
        // Karta visí u zákazníka: ke které jeho zakázce patří, kód netvrdí.
        ->and(array_column($waiting, 'job_id'))->toBe([])
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'question')->where('subject_type', 'job')->count()))->toBe($asked)
        ->and(str_contains($result, $question))->toBe($asked === 0);
})->with([
    'táž otázka' => [true, DecisionTopic::PAYMENT, 0],
    'jiné téma' => [true, DecisionTopic::DISCOUNT, 1],
    'otázka jiného zákazníka' => [false, DecisionTopic::PAYMENT, 1],
]);

it('úhrada zapsaná jinudy stáhne čekající otázku na tu fakturu; s částečnou úhradou otázka čeká dál', function (int $paid, ProposalStatus $status) {
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    $other = InvoiceReminders::question($this->company, Proposals::room($this->company, '+420777999888'));
    InvoiceReminders::consume();

    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, $paid), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    InvoiceReminders::consume();
    $card = Proposals::load($this->company, $question);

    expect($card->status)->toBe($status)
        ->and([$card->withdrawal['reason'] ?? null, $card->withdrawal['facts']['settled'] ?? null])->toBe($status === ProposalStatus::Withdrawn ? ['invoice_changed', true] : [null, null])
        // Otázka jiného zákazníka bez faktury na kartě čeká dál.
        ->and(Proposals::load($this->company, $other)->status)->toBe(ProposalStatus::Pending);
})->with(['celá' => [InvoiceReminders::PAYABLE, ProposalStatus::Withdrawn], 'část' => [500000, ProposalStatus::Pending]]);

it('u zaplacené faktury Bára neslyší o otázce, ale že není co připomínat', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 09:00');
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, InvoiceReminders::PAYABLE), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    InvoiceReminders::question($this->company, $this->room);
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

    InvoiceReminders::question($this->company, $this->room);

    expect($route())->toBeNull();
});

it('karta připomínky čeká a přijde otázka: schválená nic nepošle a skončí s důvodem; po vyřízení otázky odejde', function (bool $settled) {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    $note = InvoiceReminders::question($this->company, $this->room);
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
    InvoiceReminders::question($this->company, $this->room);

    InvoiceReminders::consume();

    expect(Proposals::load($this->company, InvoiceReminders::cards($this->company)[0]->id)->status)->toBe(ProposalStatus::Pending);
});

it('otázka zapsaná, zatímco odesílání čeká na zámek místnosti, připomínku zastaví', function () {
    $message = InvoiceReminders::queued($this->company, $this->job, $this->invoice, $this->room);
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
        AppProcess::waitUntilBlocked('payment_question_race', 1, [$process], seconds: null);
        InvoiceReminders::question($this->company, $this->room);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaymentQuestionRecheck::NAME);
});

it('jinou zahajovanou zprávu otázka na platbu nedrží', function () {
    InvoiceReminders::question($this->company, $this->room);
    Outbound::at('2026-11-23 09:00');
    $other = Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-23 09:05');

    expect(Outbound::message($this->company, $other->id)->status)->toBe(OutboundStatus::Sent);
});
