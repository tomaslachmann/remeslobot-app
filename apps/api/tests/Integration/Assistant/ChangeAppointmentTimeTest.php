<?php

use App\Domain\Actions\LockedAggregate;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\VisitOfTurn;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ChosenTime\ChosenTime;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TravelScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Zákazník mění čas, který ještě čeká na řemeslníka (#137, zakladatel 30. 12. 2026): tentýž termín dostane nový čas, a když
 * neprojde, zůstane dosavadní. Kartu k dřívějšímu času nahradí nová a souhlas na té staré nový čas nepotvrdí (ADR 0006).
 * Změna domluveného termínu je v `AgreedTimeChangeTest`, skutečný souběh dvou spojení v `ChangeHeldTimeRaceTest`.
 * Přes šev: tah zákazníka s fake modelem, odpověď řemeslníka na kartě, konzumenti událostí.
 * „Teď“ je pondělí 9. 11. 2026 10:00, čekající čas středa 11. 11. 9:00.
 */
uses(CleanDatabase::class);

const CHANGE_PHONE = '777123456';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene(phone: CHANGE_PHONE);
    $this->room = HoldTurns::room($this->scene);
    GrantedAreas::install(false);
});

afterEach(fn () => HoldTurns::repair());

/** Čekající termín ve středu 9:00 z tahu, s kartou u řemeslníka; vrátí jeho ID. */
function changeHeld(mixed $test): string
{
    HoldTurns::turn($test->scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId));
    HoldTurns::consumers();
    [$appointment] = HoldTurns::appointments($test->scene);
    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman);

    return $appointment->id;
}

/** Vstup nástroje: termín se začátkem `$from` má nově začít v `$to` (místní časy). */
function changeInput(string $to, string $from = '2026-11-11 09:00', ?string $jobId = null): array
{
    return ['starts_at' => Appointments::at($from)->toIso8601String(), 'job_id' => $jobId, 'parts' => HoldTurns::input(Appointments::slot($to), null)['parts']];
}

/** Další tah: Bára změní čas podle `$input` (před voláním proběhne `$before`). Konzumenti událostí běží jen s `$consumers`. */
function changeTurn(mixed $test, array $input, ?Closure $before = null, bool $consumers = true, AssistantMode $mode = AssistantMode::Customer): ToolOutcome
{
    Rooms::sms($test->scene->company, CHANGE_PHONE, 'Radši jiný čas, jde to?');
    RecordingDecision::forget();
    $call = function () use ($input, $before): Reply {
        $before === null ?: $before();

        return Reply::withToolCall(ChangeAppointmentTimeTool::NAME, $input, id: 'call_change');
    };
    // Hovor nemá reply_customer, mozek odpoví textem.
    $answer = $mode === AssistantMode::Phone ? [Reply::withText('Ověřím to.'), ReplyTurns::forcedFails()] : [ReplyTurns::call('Ověřím to.', id: 'call_reply_change'), ReplyTurns::checkPasses()];
    FakeModel::swap([$call, ...$answer]);
    Turns::run($test->scene->company, $test->room, $mode);
    if ($consumers) {
        HoldTurns::consumers();
    }

    return RecordingDecision::output('call_change');
}

/** @return list<Proposal> karty řemeslníka k termínu `$id`, od nejstarší */
function changeCards(mixed $test, string $id): array
{
    return CompanyContext::run($test->scene->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->appointment_id', $id)->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** Místní začátek termínu `$id`. */
function changeStart(mixed $test, string $id): string
{
    return CompanyContext::run($test->scene->company->id, fn () => $test->scene->load($id)->startsAt()->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'));
}

it('čekající návštěva dostane nový čas na místě, i přes vlastní dosavadní: stará karta zmizí, přijde nová a žádná věta', function (string $to, bool $granted) {
    $id = changeHeld($this);
    $others = HoldTurns::otherProposals($this->scene);
    // I s povolením oblasti nový čas potvrdí řemeslník na kartě.
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);

    $result = changeTurn($this, changeInput($to));

    $notices = array_slice(HoldTurns::otherProposals($this->scene), count($others));
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::CHANGED.ChangeAppointmentTimeTool::PREVIOUS)
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $id, 'state' => 'awaiting_tradesman',
            'previous_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']],
        ])
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(changeStart($this, $id))->toBe($to)
        ->and(array_map(fn (Proposal $card) => [$card->status, $card->payload['version']], changeCards($this, $id)))->toBe([[ProposalStatus::Withdrawn, 1], [ProposalStatus::Pending, 2]])
        ->and($notices)->toBe([])
        ->and(Turns::handoffs($this->scene->company))->toBe([]);
})->with(['jiná hodina' => '2026-11-11 10:00', 'o půl hodiny' => '2026-11-11 09:30'])->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('kontrola odpovědi dostane nový čas a že nic domluveného nenahrazuje', function () {
    changeHeld($this);
    changeTurn($this, changeInput('2026-11-11 10:00'));

    $reached = array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls(app(FakeModel::class))[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN));
    expect($reached[0]['content'])->toMatchArray(['parts' => [['starts_at' => '2026-11-11T10:00:00+01:00', 'ends_at' => '2026-11-11T11:00:00+01:00']], 'replaces_agreed_appointment' => null]);
});

it('nový čas je obsazený, předem i těsně před zápisem: zákazník o dosavadní čas nepřijde a řemeslník má dál jeho kartu', function (bool $meanwhile) {
    $id = changeHeld($this);
    $others = HoldTurns::otherProposals($this->scene);
    if ($meanwhile) {
        // Kalendář obsazení ještě nevidí, čas odmítne až databáze při zápisu.
        $result = changeTurn($this, changeInput('2026-11-11 10:00'), HoldTurns::timeTakenMeanwhile(...));
    } else {
        $this->scene->otherCustomer()->agreed(Appointments::slot('2026-11-11 10:00'));
        $result = changeTurn($this, changeInput('2026-11-11 10:00'));
    }

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Čas se nezměnil:')->toContain('Dosavadní čas zůstává.'.ChangeAppointmentTimeTool::OTHER_TIMES)
        ->and(HoldTurns::freeSlots($result))->not->toBe([])->not->toContain('2026-11-11 10:00')
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->version])->toBe([AppointmentState::AwaitingTradesman, 1])
        ->and(changeStart($this, $id))->toBe('2026-11-11 09:00')
        ->and(array_map(fn (Proposal $card) => $card->status, changeCards($this, $id)))->toBe([ProposalStatus::Pending])
        ->and(HoldTurns::otherProposals($this->scene))->toBe($others);
})->with(['předem' => false, 'souběžně' => true]);

it('domluvená návštěva s čekajícím přesunem: změní se čas přesunu a původní platí', function (string $from) {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();
    $move = HoldTurns::facts(changeTurn($this, changeInput('2026-11-12 09:00')))['appointment_id'];
    $others = HoldTurns::otherProposals($this->scene);

    $result = changeTurn($this, changeInput('2026-11-13 09:00', $from));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::MOVED.ChangeAppointmentTimeTool::PREVIOUS)
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $move, 'state' => 'awaiting_tradesman',
            'original_appointment' => ['id' => $original, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]],
            'previous_parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']],
        ])
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(2)
        ->and([changeStart($this, $original), $this->scene->load($original)->state])->toBe(['2026-11-11 09:00', AppointmentState::Agreed])
        ->and([changeStart($this, $move), $this->scene->load($move)->replaces_appointment_id])->toBe(['2026-11-13 09:00', $original])
        ->and(array_map(fn (Proposal $card) => $card->status, changeCards($this, $move)))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(HoldTurns::otherProposals($this->scene))->toBe($others);
})->with(['Bára pošle původní čas' => '2026-11-11 09:00', 'Bára pošle čas přesunu' => '2026-11-12 09:00']);

it('přesun, který nabídl řemeslník a čeká na zákazníka, nástroj nezmění', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $offer = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $original, Appointments::slot('2026-11-12 09:00'))));

    $result = changeTurn($this, changeInput('2026-11-13 09:00'));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(ChangeAppointmentTimeTool::PENDING, $offer))
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(2)
        ->and([changeStart($this, $offer), $this->scene->load($offer)->state])->toBe(['2026-11-12 09:00', AppointmentState::AwaitingCustomer]);
});

it('souhlas na staré kartě nový čas nepotvrdí, ať ji konzument už stáhl, nebo ještě ne (ADR 0006)', function (bool $withdrawn) {
    $id = changeHeld($this);
    [$old] = changeCards($this, $id);
    changeTurn($this, changeInput('2026-11-11 10:00'), consumers: $withdrawn);
    expect(changeCards($this, $id)[0]->status)->toBe($withdrawn ? ProposalStatus::Withdrawn : ProposalStatus::Pending);

    $answered = Proposals::answer($this->scene->company, $this->scene->workerId, $old->id, ['option' => 'confirm']);
    Turns::drainEvents();

    [, $new] = changeCards($this, $id);
    expect($answered->ok())->toBe(! $withdrawn)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(changeStart($this, $id))->toBe('2026-11-11 10:00')
        ->and($new->status)->toBe(ProposalStatus::Pending);

    CardAnswers::answer($this->scene, $new->id, ['option' => 'confirm']);
    expect($this->scene->load($id)->state)->toBe(AppointmentState::Agreed);
})->with(['karta už stažená' => true, 'karta ještě čeká' => false]);

it('řemeslník dřívější čas potvrdí těsně před změnou: platí on a Bára se dozví, že se nic nezměnilo', function () {
    $id = changeHeld($this);

    $result = changeTurn($this, changeInput('2026-11-11 10:00', '2026-11-11 09:00'), fn () => Appointments::ok($this->scene->confirm($this->scene->tradesman(), $id)));

    // Nástroj čte stav až ve volání: z čekajícího je domluvený, takže vznikne přesun a potvrzený čas dál platí.
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::MOVED)
        ->and([changeStart($this, $id), $this->scene->load($id)->state])->toBe(['2026-11-11 09:00', AppointmentState::Agreed]);
});

it('opakované volání: obnovený tah změnu nezdvojí a další volání se starým časem dostane ten dnešní', function () {
    $id = changeHeld($this);
    Turns::breakInserts('proposals');
    expect(fn () => changeTurn($this, changeInput('2026-11-11 10:00')))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_change')->text)->toStartWith(ChangeAppointmentTimeTool::CHANGED)
        ->and($this->scene->load($id)->version)->toBe(2)
        ->and(array_map(fn (Proposal $card) => $card->status, changeCards($this, $id)))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending]);

    $again = changeTurn($this, changeInput('2026-11-11 10:00'));
    expect($again->isError)->toBeTrue()
        ->and($again->text)->toBe(VisitOfTurn::NOT_AGREED.' '.sprintf(VisitOfTurn::AGREED_TIMES, '2026-11-11T10:00:00+01:00'))
        ->and($this->scene->load($id)->version)->toBe(2);
});

it('cizí čekající termín ve stejném čase: nic se nestane a výsledek o něm nic neprozradí', function () {
    $other = $this->scene->otherCustomer();
    $id = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = changeTurn($this, changeInput('2026-11-11 10:00'));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(VisitOfTurn::NOT_AGREED)->not->toContain($id)
        ->and($other->load($id)->version)->toBe(1);
});

it('dvě čekající návštěvy u dvou zakázek ve stejném čase: rozhodne až job_id', function () {
    $first = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $kitchen = new Appointments($this->scene->company, $this->scene->workerId, $this->scene->customerId, Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň'));
    $second = $kitchen->held($kitchen->customer(), Appointments::slot('2026-11-11 09:00'));

    expect(changeTurn($this, changeInput('2026-11-12 09:00'))->text)->toBe(VisitOfTurn::AMBIGUOUS);

    BlindFake::knows($kitchen->jobId, 'zakázka z open_jobs v kontextu');
    expect(changeTurn($this, changeInput('2026-11-12 09:00', jobId: $kitchen->jobId))->isError)->toBeFalse()
        ->and(changeStart($this, $second))->toBe('2026-11-12 09:00')
        ->and(changeStart($this, $first))->toBe('2026-11-11 09:00');
});

it('v hovoru (režim phone) jde změna čekajícího času stejnou cestou', function () {
    PhoneTestMode::register();
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = changeTurn($this, changeInput('2026-11-11 10:00'), mode: AssistantMode::Phone);

    expect($result->text)->toStartWith(ChangeAppointmentTimeTool::CHANGED)
        ->and(HoldTurns::facts($result)['parts'][0]['spoken'])->toBe('ve středu jedenáctého listopadu v deset hodin')
        ->and(HoldTurns::facts($result)['previous_parts'][0]['spoken'])->toBe('ve středu jedenáctého listopadu v devět hodin')
        ->and(changeStart($this, $id))->toBe('2026-11-11 10:00');
});

it('vícedenní práce s přesunem jen druhého dne je jedna návštěva: další změna i bez job_id změní čas přesunu', function () {
    [$wednesday, $thursday, $friday] = array_map(fn (string $day) => Appointments::slot("2026-11-{$day} 09:00", 120), ['11', '12', '13']);
    $original = Appointments::id($this->scene->hold($this->scene->tradesman(), [$wednesday, $thursday], AppointmentKind::Work));
    Appointments::ok($this->scene->confirm($this->scene->customer(), $original));
    $input = fn (array $parts) => [...changeInput('2026-11-11 09:00'), 'parts' => HoldTurns::input($parts, null)['parts']];
    $move = HoldTurns::facts(changeTurn($this, $input([$wednesday, $friday])))['appointment_id'];

    $result = changeTurn($this, $input([$wednesday, Appointments::slot('2026-11-13 11:00', 120)]));

    $starts = fn (string $id) => CompanyContext::run($this->scene->company->id, fn () => array_map(fn ($part) => $part->start->setTimezone(Appointments::TIMEZONE)->format('j. H:i'), $this->scene->load($id)->parts()));
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::MOVED)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(2)
        ->and($starts($move))->toBe(['11. 09:00', '13. 11:00'])
        ->and($starts($original))->toBe(['11. 09:00', '12. 09:00']);
});

it('stejný čas znovu: žádný zápis, táž karta i lhůta a výsledek řekne, že čas už takhle podržený je', function (bool $reschedule, bool $granted) {
    if ($reschedule) {
        $original = $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
        $id = HoldTurns::facts(changeTurn($this, changeInput('2026-11-11 09:00', '2026-11-12 09:00')))['appointment_id'];
    } else {
        $id = changeHeld($this);
    }
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);
    $before = [$this->scene->load($id)->getAttributes(), changeCards($this, $id)[0]->getAttributes(), HoldTurns::otherProposals($this->scene)];
    $this->travelTo(Appointments::at('2026-11-09 11:00'));

    $result = changeTurn($this, changeInput('2026-11-11 09:00'));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::ALREADY_HELD)
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $id, 'state' => 'awaiting_tradesman',
            'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']],
            ...($reschedule ? ['original_appointment' => ['id' => $original, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']]]] : []),
        ])
        ->and(changeCards($this, $id))->toHaveCount(1)
        ->and([$this->scene->load($id)->getAttributes(), changeCards($this, $id)[0]->getAttributes(), HoldTurns::otherProposals($this->scene)])->toEqual($before);
})->with(['nová návštěva' => false, 'přesun' => true])->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('stejný čas po lhůtě na potvrzení: podržený už není, akce ho podrží znovu s novou lhůtou a kartou', function () {
    $id = changeHeld($this);
    $expired = CompanyContext::run($this->scene->company->id, fn () => $this->scene->load($id)->hold_expires_at);
    // Časovač uvolnění ještě neproběhl.
    $this->travelTo($expired);

    $result = changeTurn($this, changeInput('2026-11-11 09:00'));

    $appointment = $this->scene->load($id);
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::CHANGED)->not->toContain('previous_parts')
        ->and([$appointment->state, $appointment->version])->toBe([AppointmentState::AwaitingTradesman, 2])
        ->and($appointment->hold_expires_at > $expired)->toBeTrue()
        ->and(changeStart($this, $id))->toBe('2026-11-11 09:00')
        ->and(array_map(fn (Proposal $card) => [$card->status, $card->payload['version']], changeCards($this, $id)))->toBe([[ProposalStatus::Withdrawn, 1], [ProposalStatus::Pending, 2]]);
});

it('návrat k původnímu času, když přesun čeká na řemeslníka: přesun na tentýž čas nevznikne a Bára ví, jak ho odvolat', function (string $from) {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $move = HoldTurns::facts(changeTurn($this, changeInput('2026-11-13 09:00')))['appointment_id'];
    $version = $this->scene->load($move)->version;

    $result = changeTurn($this, changeInput('2026-11-11 09:00', $from));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::ORIGINAL_STANDS)
        ->and($result->reachedTradesman)->toBeNull()
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $move, 'state' => 'awaiting_tradesman',
            'parts' => [['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:00:00+01:00']],
            'original_appointment' => ['id' => $original, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]],
        ])
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(2)
        ->and([changeStart($this, $move), $this->scene->load($move)->version])->toBe(['2026-11-13 09:00', $version])
        ->and(array_map(fn (Proposal $card) => $card->status, changeCards($this, $move)))->toBe([ProposalStatus::Pending]);
})->with(['Bára pošle původní čas' => '2026-11-11 09:00', 'Bára pošle čas přesunu' => '2026-11-13 09:00']);

it('stejný začátek s jinou délkou je jiný čas', function () {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00', 120), AppointmentKind::Work);

    $result = changeTurn($this, [...changeInput('2026-11-11 09:00'), 'parts' => HoldTurns::input(Appointments::slot('2026-11-11 09:00', 180), null)['parts']]);

    [$part] = CompanyContext::run($this->scene->company->id, fn () => $this->scene->load($id)->parts());
    expect($result->text)->toStartWith(ChangeAppointmentTimeTool::CHANGED.ChangeAppointmentTimeTool::PREVIOUS)
        ->and($part->end->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue();
});

it('domluvený čas znovu: přesun nevznikne a Bára ví, že čas platí', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = changeTurn($this, changeInput('2026-11-11 09:00'));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::ALREADY_AGREED)
        ->and($result->reachedTradesman)->toBeNull()
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and(changeCards($this, $id))->toBe([]);
});

it('čas, na který by řemeslník nestihl cestu: nic se nezmění a Bára dostane časy, které stihne', function (bool $agreed) {
    $scene = $this->scene;
    TravelScene::site($scene, 'place-prague', TravelScene::PRAGUE);
    TravelScene::workshop($scene);
    TravelScene::pilsen($scene, '2026-11-12 11:00');
    $id = $agreed ? $scene->agreed(Appointments::slot('2026-11-11 09:00')) : $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    // Do Plzně na 11:00 by to z 9:01 nestihl.
    $result = changeTurn($this, changeInput('2026-11-12 09:01'));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith(sprintf(ChangeAppointmentTimeTool::REFUSED, ChosenTime::NO_TRAVEL).ChangeAppointmentTimeTool::OTHER_TIMES)
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:30', '2026-11-11 10:00'])
        ->and([changeStart($this, $id), $scene->load($id)->version])->toBe(['2026-11-11 09:00', $agreed ? 2 : 1])
        ->and(changeCards($this, $id))->toBe([])
        ->and(changeTurn($this, changeInput('2026-11-12 09:00'))->isError)->toBeFalse();
})->with(['domluvená návštěva' => true, 'čekající návštěva' => false]);

it('posun přes vlastní čas počítá s cestou taky: kdy by z dílny dojel pozdě, nejde', function (bool $agreed) {
    TravelScene::site($this->scene, 'place-prague', TravelScene::PRAGUE);
    TravelScene::workshop($this->scene);
    $agreed ? $this->scene->agreed(Appointments::slot('2026-11-11 09:00')) : $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    // Z dílny dojede v 8:21; 8:20–9:20 se kryje s jeho dosavadním časem, který změně nebrání.
    expect(changeTurn($this, changeInput('2026-11-11 08:20'))->text)->toStartWith(sprintf(ChangeAppointmentTimeTool::REFUSED, ChosenTime::NO_TRAVEL))
        ->and(changeTurn($this, changeInput('2026-11-11 08:21'))->isError)->toBeFalse();
})->with(['domluvená návštěva' => true, 'čekající návštěva' => false]);

it('návštěva změněná mezi čtením a zápisem: nic se nezmění a Bára má zavolat znovu, bez interních názvů', function () {
    $id = changeHeld($this);
    // Jiné spojení termín změní hned po každém čtení nástroje; zamčené čtení akce ne.
    $changes = 0;
    Appointment::retrieved(function (Appointment $appointment) use (&$changes) {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $byTool = array_filter($frames, fn (array $frame) => ($frame['class'] ?? null) === ChangeAppointmentTimeTool::class && $frame['function'] === 'run');
        $locked = array_filter($frames, fn (array $frame) => ($frame['class'] ?? null) === LockedAggregate::class);
        if ($byTool !== [] && $locked === []) {
            $changes++;
            DB::connection(Connections::OWNER)->table('appointments')->where('id', $appointment->id)->increment('version');
        }
    });

    $result = changeTurn($this, changeInput('2026-11-11 10:00'));

    expect($changes)->toBeGreaterThan(0)
        ->and([$result->text, $result->isError])->toBe([ChangeAppointmentTimeTool::CONFLICT, true])
        ->and(changeStart($this, $id))->toBe('2026-11-11 09:00')
        ->and(array_map(fn (Proposal $card) => $card->status, changeCards($this, $id)))->toBe([ProposalStatus::Pending]);
});

it('otázka na termín z téhož tahu se po změně času stáhne: čeká jen karta termínu', function () {
    $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Rooms::sms($this->scene->company, CHANGE_PHONE, 'Radši v deset, jde to?');
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Šlo by to v 10:00?', 'topic_kind' => DecisionTopic::WORK_DATE], id: 'call_ask'),
        Reply::withToolCall(ChangeAppointmentTimeTool::NAME, changeInput('2026-11-11 10:00'), id: 'call_change'),
        Reply::withText('Hotovo.'), ReplyTurns::forcedFails(),
    ]);
    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    $cards = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'question')->get()->map(fn (Proposal $card) => [$card->payload['kind'], $card->status->value])->all());
    expect($cards)->toEqualCanonicalizing([['text', 'withdrawn'], ['appointment_request', 'pending']]);
});
