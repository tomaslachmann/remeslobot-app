<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Tradesman\Answer\AnswerCheck;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Pojistka přesunů z nepřítomnosti stojí na faktech tahu, ne jen na příznaku od modelu (#1611). Tvary selhání z živé
 * zkoušky PR #2326 24. 12. 2026 jako sled volání nástrojů, bez modelu; firma má výchozí dohodu o termínech „udělej a dej
 * vědět“, takže bez pojistky by zákazníkům odešla zpráva. Scéna jako v `CollidingMovesByAgreementTest`: „teď“ je pondělí
 * 9. 11. 2026 10:00, Novák má termín ve středu 11. 11. v 9:00 a druhý zákazník ve čtvrtek 12. 11. v 10:00.
 *
 * | sled volání v tahu (vše s `appointments_decided: false`) | výsledek |
 * |---|---|
 * | jen zápis, `customer_named: false` | po odpovědi odejde oběma (druhá strana všech řádků níž) |
 * | jen zápis, `customer_named: true` (A2, A12: „s Novákem už jsem domluvený na pátek“) | karta čeká na řemeslníka |
 * | zápis a po něm další, který se návrhu netýká, s `customer_named: true` | karta čeká na řemeslníka |
 * | nástroj termínů, který selhal, pak zápis, pak nástroj termínů znovu v další odpovědi (A17) | karta čeká na řemeslníka |
 * | zápis a nástroj termínů až v další odpovědi | karta čeká na řemeslníka, i když výsledek zápisu čekal odeslání |
 * | nástroj termínů v dřívějším tahu, zápis v dalším | dohodu nezastaví |
 * | vlastní zpráva zákazníkovi (`write_customer`) a zápis v témž tahu („napiš jim, že se ozvu“) | karta čeká na řemeslníka |
 * | jeho ano na čekající kartu zákazníka (`answer_card`) a zápis v témž tahu (B1: „Ano, pošli jim to a nepřítomnost zapiš.“) | karta čeká na řemeslníka |
 * | jeho ano na kartu, která není žádného zákazníka, a zápis v témž tahu | dohodu nezastaví |
 * | dohoda kartu po odpovědi vyřídí | druhý tah kvůli výsledku nevznikne, Bára to řekla už v odpovědi |
 * | tah bez textu odpovědi nebo s odpovědí nahrazenou kontrolou částek | karta čeká na řemeslníka |
 * | zápis v noci | výsledek řekne, kdy zprávy odejdou |
 * | žádný zápis („Ve čtvrtek nemůžu, zatím jim nepiš.“, A3, A13) | nic se nezapíše a nic neodejde; kód tu fakt nemá |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->other = $this->scene->otherCustomer();
    $company = $this->scene->company;
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Appointments::ok(CompanyActions::run($company, $agreement, actor: $this->scene->tradesman()));
    }
    Outbound::at('2026-11-09 10:01');
    $this->appointments = [$this->scene->agreed(Appointments::slot('2026-11-11 09:00')), $this->other->agreed(Appointments::slot('2026-11-12 10:00'))];
    HoldTurns::consumers();
    Turns::drainEvents();
    $before = TradesmanTurns::outbound($company);

    $this->absence = fn (array $flags = [CollidingMoves::NAMED => false]): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-11', 'return_date' => '2026-11-14', CollidingMoves::DECIDED => false, ...$flags], id: 'call_away');
    /** Termín, který model zapisuje k zakázce se spleteným id (A17): nástroj nic nezapíše, ale tah ho zavolal. */
    $this->agreedElsewhere = function (string $id): Reply {
        $job = (string) Str::uuid7();
        BlindFake::knows($job, 'id zakázky, které model opsal špatně');

        return Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['kind' => 'work', 'said' => 'S Malou už jsem domluvený na pátek', 'job_id' => "jobs/{$job}", 'parts' => [['date' => '2026-11-20', 'from_time' => null, 'to_time' => null]]], id: $id);
    };
    /** Tah řemeslníka, ve kterém model odpoví `$replies` a nakonec textem; vrátí výsledky nástrojů v pořadí. @return list<string> */
    $this->turn = function (string $said, Reply ...$replies): array {
        $model = TradesmanTurns::ask($this->scene, $said, [...$replies, Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_column(ReplyTurns::results($model), 0);
    };
    /** @return list<array{ProposalStatus, bool}> stav každé karty přesunů a jestli o ní rozhoduje jen řemeslník */
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Proposal $card): array => [$card->status, ($card->payload['command'][CommandCall::ASKED_DESPITE_AGREEMENT] ?? false) === true])->all());
    /** Kolik zpráv zákazníkům odešlo a kolik termínů má nabídnutý nový čas. @return array{int, int} */
    $this->left = fn (): array => [
        TradesmanTurns::outbound($company) - $before,
        CompanyContext::run($company->id, fn () => Appointment::query()->whereIn('replaces_appointment_id', $this->appointments)->where('state', AppointmentState::AwaitingCustomer)->count()),
    ];
});

it('„Příští týden jsem pryč.“: jen zápis bez jmenovaného zákazníka, po odpovědi odejde oběma', function () {
    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)())->toBe([2, 2])
        // Výsledek karty, kterou vyřídila dohoda, další tah nespustí: v rozhovoru po ní nezůstane vstup od systému.
        ->and(TradesmanTurns::lastOutcome($this->scene))->toBe('')
        ->and($result)->toContain('podle dohody o termínech píšu sama, na ano řemeslníka se nečeká')->toContain('Zprávy odejdou hned po téhle odpovědi.')
        // S dohodou výsledek nemluví o návrhu ani o čekání: Bára se pak ptala, jestli má napsat (živá zkouška 24. 12. 2026, D).
        ->not->toContain('Navrhla jsem přesun')->not->toContain('nic neodešlo')->not->toContain('ať se rozhodne')->not->toContain('Id pro nástroje');
});

it('„s Novákem už jsem domluvený na pátek“ se zápisem `false` a ničím dalším: jmenovaný zákazník nechá kartu čekat', function () {
    [$result] = ($this->turn)('Od středy do pátku mám dovolenou, s Novákem už jsem domluvený na pátek.', ($this->absence)([CollidingMoves::NAMED => true]));

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->count()))->toBe(1)
        ->and($result)->toContain('Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo')->toContain('ať se rozhodne')
        ->not->toContain('podle dohody o termínech píšu sama');
});

it('jmenovaný zákazník u dalšího zápisu téhož tahu, který se návrhu netýká, nechá na řemeslníkovi i dřívější návrh', function () {
    $later = Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-20', 'all_day' => true, 'from_time' => null, 'to_time' => null, CollidingMoves::DECIDED => false, CollidingMoves::NAMED => true], id: 'call_later');

    ($this->turn)('Od středy do pátku jsem pryč. A dvacátého taky, s Novákem už jsem domluvený jinak.', ($this->absence)(), $later);

    expect(($this->cards)())->toBe([[ProposalStatus::Withdrawn, false], [ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0]);
});

it('„S Malou už jsem domluvený na pátek, příští týden jsem pryč.“: termín zapisovaný před zápisem i po něm nechá kartu čekat', function () {
    $results = ($this->turn)('S Malou už jsem domluvený na pátek, od středy do pátku jsem pryč.', ($this->agreedElsewhere)('call_first'), ($this->absence)(), ($this->agreedElsewhere)('call_again'));

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and($results[0])->toContain('Termín se nezapsal.')
        ->and($results[1])->toContain('Nepřítomnost je zapsaná.')->toContain('ať se rozhodne')->not->toContain('podle dohody o termínech píšu sama');
});

it('nástroj termínů až v odpovědi po zápisu: výsledek zápisu čekal odeslání, po odpovědi přesto nic neodejde', function () {
    $results = ($this->turn)('Od středy do pátku jsem pryč, s Malou už jsem domluvený na pátek.', ($this->absence)(), ($this->agreedElsewhere)('call_after'));

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, false]])
        ->and(($this->left)())->toBe([0, 0])
        // Co se stane, když tah na termín ještě sáhne, řekl Báře už výsledek zápisu.
        ->and($results[0])->toContain('podle dohody o termínech píšu sama')->toContain('neodejde nic a počká to na jeho ano');
});

it('nástroj termínů v dřívějším tahu dohodu nezastaví', function () {
    ($this->turn)('S Malou jsem domluvený na pátek dvacátého.', ($this->agreedElsewhere)('call_earlier'));

    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)())->toBe([2, 2]);
});

it('„Příští týden jsem nemocný, napiš jim, že se ozvu.“: vlastní zpráva zákazníkovi v tahu nechá kartu čekat, i když neodešla', function () {
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['name' => 'Zákazník, kterého evidence nezná', 'text' => 'Jsem nemocný, ozvu se vám.', 'topic' => 'messages'], id: 'call_write');

    $results = ($this->turn)('Od středy do pátku jsem nemocný, napiš jim, že se ozvu.', $write, ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and($results[1])->toContain('ať se rozhodne')->not->toContain('podle dohody o termínech píšu sama');
});

it('„Ano, pošli jim to a nepřítomnost zapiš.“: jeho ano na čekající kartu zákazníka nechá kartu přesunů čekat', function (bool $ofCustomer, array $cards, array $left) {
    Proposals::registerTestModules();
    // Karta čeká z dřívějška: zpráva zákazníkovi nad jeho místností, nebo věc, která žádného zákazníka nemá.
    $card = $ofCustomer
        ? Proposals::approval($this->scene->company, Proposals::room($this->scene->company, '+420603444555'), text: 'Zákazníkům bych napsala, že se ozveš.')
        : Proposals::id(Proposals::raise($this->scene->company, 'approval', ['text' => 'Mám to zapsat?', 'command' => ['type' => 'test_command', 'input' => []]], $this->scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Outbound::at('2026-11-09 10:05');
    $said = 'Ano, pošli jim to a nepřítomnost zapiš.';
    $answer = Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, pošli jim to', 'answer' => ['decision' => 'approve']], id: 'call_answer');

    $results = ($this->turn)($said, $answer, ($this->absence)());

    expect(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(($this->cards)())->toBe($cards)
        ->and(($this->left)())->toBe($left)
        ->and(str_contains($results[1], 'ať se rozhodne'))->toBe($ofCustomer)
        ->and(str_contains($results[1], 'podle dohody o termínech píšu sama'))->toBe(! $ofCustomer);
})->with([
    'karta zákazníka' => [true, [[ProposalStatus::Pending, true]], [0, 0]],
    'karta bez zákazníka' => [false, [[ProposalStatus::Answered, false]], [2, 2]],
]);

it('tah, který řemeslníkovi neodpověděl textem, kartu nevyřídí: čeká na něj a nic neodejde', function () {
    TradesmanTurns::ask($this->scene, 'Od středy do pátku jsem pryč.', [($this->absence)(), ...array_fill(0, 6, Reply::withText(''))]);
    Turns::drainEvents();

    expect(array_column(($this->cards)(), 0))->toBe([ProposalStatus::Pending])
        ->and(($this->left)())->toBe([0, 0]);
});

it('odpověď, kterou kontrola nahradila svou větou, řemeslníkovi neřekla komu a kdy: karta čeká na něj a nic neodejde', function () {
    // Kontrola odpovědi je tu nahrazená přímo: test hlídá jen, co konec tahu udělá s jejím verdiktem „odejde jiný text“.
    app()->bind(AnswerCheck::class, fn () => new class
    {
        public function sent(): string
        {
            return 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.';
        }
    });

    ($this->turn)('Od středy do pátku jsem pryč. Kolik mi dluží Novák?', ($this->absence)());

    expect(array_column(($this->cards)(), 0))->toBe([ProposalStatus::Pending])
        ->and(($this->left)())->toBe([0, 0]);
});

it('v noci výsledek zápisu řekne, kdy zprávy odejdou, ne že je Bára píše teď', function () {
    Outbound::at('2026-11-09 22:30');

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(array_column(($this->cards)(), 0))->toBe([ProposalStatus::Answered])
        ->and($result)->toContain('podle dohody o termínech píšu sama')->toContain('Zprávy odejdou ')->toContain(', teď je mimo dobu, kdy zákazníkům píšu.')
        ->not->toContain('hned po téhle odpovědi');
});

it('„Ve čtvrtek nemůžu, zatím jim nepiš.“ bez zápisu: nic se nezapsalo, karta nevznikla a nic neodešlo', function () {
    ($this->turn)('Ve čtvrtek nemůžu, zatím jim nepiš.');

    expect(($this->cards)())->toBe([])
        ->and(($this->left)())->toBe([0, 0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->count() + DB::table('busy_times')->count()))->toBe(0);
});

it('nástroj termínů je každý nástroj řemeslníka se značkou z katalogu, ne ruční seznam', function () {
    $marked = array_map(fn (TurnTool $tool): string => $tool->name(), array_filter(app(TurnTools::class)->forMode(AssistantMode::Tradesman), fn (TurnTool $tool): bool => $tool instanceof ChangesAppointments));

    expect(array_values($marked))->toEqualCanonicalizing([
        RecordAgreedAppointmentTool::NAME, RecordAgreedRescheduleTool::NAME, RescheduleAppointmentTool::NAME,
        CancelAppointmentTool::NAME, CancelMistakenAppointmentTool::NAME, OfferAppointmentTool::NAME,
    ]);
});
