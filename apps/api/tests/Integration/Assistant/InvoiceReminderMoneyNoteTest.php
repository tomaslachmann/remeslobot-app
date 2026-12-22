<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredMoneyNotes\AnsweredMoneyNotes;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\RoutesMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\CustomerNoteContent;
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
 * Připomínka platby faktury počká, až řemeslník vyřídí poznámku zákazníka o penězích (#1522, příběh 105, UC-5). Že je
 * poznámka o penězích, říká příznak `about_money`; text testy schválně nechávají stejný, kód ho nečte.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká poznámka o penězích (i bez příznaku) | připomínka ani karta nevznikne, Bára ví proč |
 * | poznámka o penězích není, je jiného zákazníka, nebo ji řemeslník vyřídil | připomínka se zařadí |
 * | poznámka přijde mezi zařazením a odesláním a čeká | zpráva stažená (`money_note_waiting`), důvod je ve složce zákazníka |
 * | táž, řemeslník ji do odeslání vyřídí (jakkoli, i „zaplatil“, i v téže sekundě) | zařazená stejně neodejde; jeho odpověď má Bára ve složce zákazníka i zakázky (`answered_customer_money_notes`) |
 * | řemeslník odpoví až po stažení zařazené připomínky | odpověď probudí myšlení nad zákazníkem |
 * | poznámka čeká v místnosti sloučené do zákazníkovy | drží stejně; odpověď na ni je ve složce |
 * | odpověď na poznámku, která není o penězích | mezi odpověďmi o penězích ve složce není |
 * | poznámka o penězích, jejíž vyřízení se neprovedlo (stav `failed`) | mezi odpověďmi o penězích ve složce není |
 * | zákazník po zařazení napíše a poznámka vznikne | stažená pro poznámku, ne „zákazník napsal“ |
 * | potvrzená zpráva (`confirmed_at`): poznámka čeká / byla vyřízená před souhlasem | stažená bez nové otázky / odejde |
 * | karta připomínky čeká, přijde poznámka, řemeslník kartu schválí | nic neodejde, karta skončí s důvodem |
 * | karta čeká, řemeslník napřed vyřídí poznámku a pak kartu schválí | připomínka odejde |
 * | čeká poznámka a faktura je zaplacená | Bára se dozví, že není co připomínat, ne o poznámce |
 * | čeká karta připomínky a přijde poznámka | karta ve výpisu nemá příjemce |
 * | karta s platným zbytkem čeká, log teprve zpracuje platbu, čeká poznámka | karta čeká dál |
 * | poznámka se zapíše, zatímco odesílání čeká na zámek místnosti | připomínka neodejde |
 * | jiná zahajovaná zpráva u zákazníka s poznámkou | odejde |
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

/**
 * Čekající poznámka zákazníka v místnosti `$room`; vrátí ID otázky.
 *
 * @param  array<string, bool>  $flag
 */
function moneyNoteRaised(Company $company, string $room, array $flag = ['about_money' => true]): string
{
    return Proposals::id(Proposals::raise($company, 'question', ['kind' => CustomerNoteContent::NAME, 'text' => 'Už je to vyřízené.', ...$flag], $room));
}

/** Připomínka zařazená večer 23. 11., která čeká na ráno; vrátí ID zprávy. */
function moneyNoteQueuedReminder(object $test): string
{
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 21:30');
    InvoiceReminders::thought($test->company, $test->job, $test->invoice);
    $queued = InvoiceReminders::messages($test->company, $test->room);
    expect($queued)->toHaveCount(1)->and($queued[0]->status)->toBe(OutboundStatus::Queued);

    return $queued[0]->id;
}

it('čeká poznámka o penězích: připomínka ani karta nevznikne a Bára ví proč', function (array $flag, bool $granted) {
    GrantedAreas::install(granted: $granted);
    moneyNoteRaised($this->company, $this->room, $flag);
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceReminderOffer::MONEY_NOTE_WAITS)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([])
        ->and(InvoiceReminders::cards($this->company))->toBe([]);
})->with([
    'o penězích' => [['about_money' => true]],
    'bez příznaku' => [[]],
])->with(['zprávy povolené' => true, 'zprávy na kartu' => false]);

it('poznámka, která připomínku nedrží: připomínka se zařadí', function (Closure $note) {
    GrantedAreas::install(granted: true);
    $note($this);
    Outbound::at('2026-11-23 09:00');

    InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(InvoiceReminders::messages($this->company, $this->room))->toHaveCount(1);
})->with([
    'není o penězích' => [fn (object $test) => moneyNoteRaised($test->company, $test->room, ['about_money' => false])],
    'jiného zákazníka' => [fn (object $test) => moneyNoteRaised($test->company, Proposals::room($test->company, '+420777999888'))],
    'řemeslník ji zahodil' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, moneyNoteRaised($test->company, $test->room), ['option' => 'discard'])],
    'řemeslník ji nechal zapamatovat' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, moneyNoteRaised($test->company, $test->room), ['option' => 'remember'])],
    'řemeslník odpověděl vlastními slovy' => [fn (object $test) => Proposals::answer($test->company, $test->tradesman, moneyNoteRaised($test->company, $test->room), ['text' => 'Nezaplatil.'])],
]);

it('poznámka mezi zařazením a odesláním připomínku zastaví, důvod je ve složce zákazníka a po vyřízení odejde nová', function () {
    $message = moneyNoteQueuedReminder($this);
    $note = moneyNoteRaised($this->company, $this->room);

    Outbound::dispatch('2026-11-24 09:00');
    $stopped = Outbound::message($this->company, $message);
    $messages = Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['recent_messages'];

    expect($stopped)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('money_note_waiting')
        ->and(array_column($messages, 'why_not_sent'))->toBe(['Neodešla a už neodejde: zahodila se, protože od zákazníka mezitím přišla poznámka o penězích. Faktura tím zůstala bez připomínky; další vznikne, jen když ji připravíš znovu.']);

    Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    Outbound::dispatch('2026-11-24 09:30');

    expect(array_map(fn ($sent) => $sent->status, InvoiceReminders::messages($this->company, $this->room)))->toBe([OutboundStatus::Withdrawn, OutboundStatus::Sent]);
});

it('poznámku, která přišla po zařazení, řemeslník do odeslání vyřídí: zařazená neodejde a jeho odpověď má Bára ve složce', function (array $answer, array $said, ?string $at) {
    $message = moneyNoteQueuedReminder($this);
    // Bez posunu vznikne poznámka v téže sekundě jako zařazená zpráva: i ta ji zahodí (`>=` v `MoneyNotes::raisedSince()`).
    if ($at !== null) {
        Outbound::at($at);
    }
    $note = moneyNoteRaised($this->company, $this->room);
    Proposals::answer($this->company, $this->tradesman, $note, $answer);
    InvoiceReminders::consume();

    Outbound::dispatch('2026-11-24 09:00');
    $answers = fn (string $type, string $id): array => array_map(
        fn (array $row) => array_diff_key($row, ['at' => true]),
        Dossiers::of($this->company, $type, $id, now()->toImmutable())['observations'][AnsweredMoneyNotes::NAME] ?? [],
    );

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('money_note_waiting')
        ->and($answers(CueSubject::ROOM, $this->room))->toBe([['ref' => "proposals/{$note}", ...$said]])
        ->and($answers(CueSubject::JOB, $this->job))->toBe([['ref' => "proposals/{$note}", ...$said]])
        // Holá hodnota volby ve složce není: Bára ji četla jako „nepřipomínej“ (živá zkouška #2218).
        ->and(json_encode($answers(CueSubject::ROOM, $this->room)))->not->toContain('discard')->not->toContain('"remember"')
        // Slova zákazníka z poznámky se s odpovědí do složky nedostanou.
        ->and(Dossiers::text($this->company, CueSubject::ROOM, $this->room, now()->toImmutable()))->not->toContain('Už je to vyřízené.');
})->with([
    'ano, zaplatil' => [['text' => 'Ano, zaplatil.'], ['answer' => 'Ano, zaplatil.']],
    'nezaplatil' => [['text' => 'Nezaplatil, připomeň mu to.'], ['answer' => 'Nezaplatil, připomeň mu to.']],
    'zahodit' => [['option' => 'discard'], ['choice' => 'Řemeslník tím rozhodl jen o paměti: slova zákazníka si nemáš pamatovat. Jestli je pravda, co zákazník píše (třeba že zaplatil), tím neřekl. Nic tím nezastavil: co bylo na řadě před poznámkou (třeba připomínka platby), je na řadě dál a řídí se tím, na čem jste domluvení.']],
    'zapamatovat' => [['option' => 'remember'], ['choice' => 'Řemeslník tím rozhodl jen o paměti: slova zákazníka si máš pamatovat. Jestli je pravda, co zákazník píše (třeba že zaplatil), tím neřekl. Nic tím nezastavil: co bylo na řadě před poznámkou (třeba připomínka platby), je na řadě dál a řídí se tím, na čem jste domluvení.']],
])->with(['o čtvrt hodiny později' => ['2026-11-23 21:45'], 'v téže sekundě' => [null]]);

it('odpověď na poznámku až po stažení zařazené připomínky probudí myšlení nad zákazníkem', function () {
    $message = moneyNoteQueuedReminder($this);
    $note = moneyNoteRaised($this->company, $this->room);
    Outbound::dispatch('2026-11-24 09:00');
    InvoiceReminders::consume();
    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn);

    Outbound::at('2026-11-24 11:00');
    Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil, připomeň mu to.']);
    InvoiceReminders::consume();

    expect(Proposals::settledCue($this->company, $note)?->only(['subject_type', 'subject_id']))->toBe(['subject_type' => CueSubject::ROOM, 'subject_id' => $this->room]);
});

it('odpověď na poznámku, která není o penězích, Bára mezi odpověďmi o penězích nemá', function () {
    Proposals::answer($this->company, $this->tradesman, moneyNoteRaised($this->company, $this->room, ['about_money' => false]), ['text' => 'Nezaplatil.']);
    InvoiceReminders::consume();

    expect(Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['observations'])->not->toHaveKey(AnsweredMoneyNotes::NAME);
});

it('poznámku o penězích, jejíž vyřízení se neprovedlo, Bára mezi odpověďmi o penězích nemá', function () {
    $note = moneyNoteRaised($this->company, $this->room);
    // Zapamatovat bez známého člověka (skryté číslo) skončí „neprovedeno“: řemeslník kartu vyřídil, ale nezodpověděl.
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $this->room)->update(['person_id' => null]);
    Proposals::answer($this->company, $this->tradesman, $note, ['option' => 'remember']);
    InvoiceReminders::consume();

    expect(Proposals::load($this->company, $note)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['observations'])->not->toHaveKey(AnsweredMoneyNotes::NAME);
});

it('poznámka v místnosti sloučené do zákazníkovy drží připomínku stejně a odpověď na ni je ve složce', function () {
    GrantedAreas::install(granted: true);
    $merged = Proposals::room($this->company, '+420777999888');
    $note = moneyNoteRaised($this->company, $merged);
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $merged)->update(['assigned_room_id' => $this->room]);
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceReminderOffer::MONEY_NOTE_WAITS)
        ->and(InvoiceReminders::messages($this->company, $this->room))->toBe([]);

    Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    InvoiceReminders::consume();

    expect(array_column(Dossiers::of($this->company, CueSubject::ROOM, $this->room, now()->toImmutable())['observations'][AnsweredMoneyNotes::NAME], 'answer'))->toBe(['Nezaplatil.']);
});

it('zákazník po zařazení napíše a vznikne poznámka: stáhne ji poznámka, i když ji řemeslník vyřídí', function (bool $settled) {
    $message = moneyNoteQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $phone = CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($this->company, $this->room))->value('value_normalized'));
    expect(Rooms::sms($this->company, (string) $phone, 'Platil jsem hotově.')->roomId)->toBe($this->room);
    $note = moneyNoteRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    }

    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('money_note_waiting');
})->with(['poznámka čeká' => false, 'poznámka vyřízená' => true]);

it('potvrzená připomínka: čekající starší poznámka ji stáhne bez otázky, vyřízená před souhlasem nedrží', function (bool $settled) {
    $message = moneyNoteQueuedReminder($this);
    Outbound::at('2026-11-23 21:45');
    $note = moneyNoteRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['text' => 'Nezaplatil.']);
    }
    Outbound::at('2026-11-23 22:00');
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['confirmed_at' => now()]);

    Outbound::dispatch('2026-11-24 09:00');
    InvoiceReminders::consume();

    expect(Outbound::message($this->company, $message))->status->toBe($settled ? OutboundStatus::Sent : OutboundStatus::Withdrawn)
        ->and(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal) => isset($proposal->payload['withdrawal'])))->toBe([]);
})->with(['poznámka čeká' => false, 'poznámka vyřízená' => true]);

it('u zaplacené faktury Bára neslyší o poznámce, ale že není co připomínat', function () {
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-23 09:00');
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, InvoiceReminders::PAYABLE), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    moneyNoteRaised($this->company, $this->room);
    BlindFake::knows($this->invoice, 'zaplacená faktura ve složce mezi doklady k úhradě není; fake ji posílá schválně');

    $model = InvoiceReminders::thought($this->company, $this->job, $this->invoice);

    expect(ReplyTurns::results($model)[0][0])->toContain(sprintf(InvoiceReminderOffer::NOT_OPEN, $this->invoice));
});

it('karta připomínky s čekající poznámkou nemá ve výpisu příjemce', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    $route = fn (): ?MessageRoute => CompanyContext::run($this->company->id, function (): ?MessageRoute {
        $card = InvoiceReminders::cards($this->company)[0];
        [$command, $call] = ApprovalCall::stored($card->payload, app(DeferredCommands::class)) ?? throw new LogicException('Karta nemá uložený příkaz.');

        return $command instanceof RoutesMessage ? $command->route($call->input, $card) : null;
    });
    expect($route())->not->toBeNull();

    moneyNoteRaised($this->company, $this->room);

    expect($route())->toBeNull();
});

it('karta připomínky čeká a přijde poznámka: schválená nic nepošle a skončí s důvodem; po vyřízení poznámky odejde', function (bool $settled) {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    $note = moneyNoteRaised($this->company, $this->room);
    if ($settled) {
        Proposals::answer($this->company, $this->tradesman, $note, ['option' => 'discard']);
    }
    Outbound::at('2026-11-23 09:05');

    InvoiceReminders::approve($this->company, $this->tradesman);
    $card = Proposals::load($this->company, InvoiceReminders::cards($this->company)[0]->id);
    $reasons = CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('proposal_id', $card->id)->where('kind', 'discarded')->get()->map(fn (AssistantStep $step) => $step->result['reason'] ?? null)->all());

    expect($card->outcome)->toBe($settled ? SettlementOutcome::Approved : SettlementOutcome::Failed)
        ->and($reasons)->toBe($settled ? [] : [InvoiceReminderOffer::MONEY_NOTE_WAITS])
        ->and(InvoiceReminders::messages($this->company, $this->room))->toHaveCount($settled ? 1 : 0);
})->with(['poznámka čeká' => false, 'poznámka vyřízená' => true]);

it('karta s platným zbytkem čeká dál, i když ji drží poznámka a log teprve zpracuje platbu', function () {
    GrantedAreas::install();
    Outbound::at('2026-11-23 09:00');
    InvoiceReminders::consume();
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    InvoiceReminders::thought($this->company, $this->job, $this->invoice);
    moneyNoteRaised($this->company, $this->room);

    InvoiceReminders::consume();

    expect(Proposals::load($this->company, InvoiceReminders::cards($this->company)[0]->id)->status)->toBe(ProposalStatus::Pending);
});

it('poznámka zapsaná, zatímco odesílání čeká na zámek místnosti, připomínku zastaví', function () {
    $message = moneyNoteQueuedReminder($this);
    $person = (string) Outbound::roomPerson($this->company, $this->room);
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('room', "{$this->company->id}:person:{$person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start(<<<'PHP'
            Tests\Support\Outbound::at('2026-11-24 09:00');
            Illuminate\Support\Facades\DB::statement("set application_name = 'money_note_race'");
            app(App\Domain\Rooms\Outbound\Dispatch\Dispatcher::class)->dispatchQueued($argv[1], $argv[2]);
            PHP, [$this->company->id, $message]);
        AppProcess::waitUntilBlocked('money_note_race', 1, [$process]);
        moneyNoteRaised($this->company, $this->room);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(Outbound::message($this->company, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('money_note_waiting');
});

it('jinou zahajovanou zprávu poznámka o penězích nedrží', function () {
    moneyNoteRaised($this->company, $this->room);
    Outbound::at('2026-11-23 09:00');
    $other = Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-23 09:05');

    expect(Outbound::message($this->company, $other->id)->status)->toBe(OutboundStatus::Sent);
});
