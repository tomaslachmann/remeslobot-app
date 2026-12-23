<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Termíny, do kterých padne zapsaná nepřítomnost nebo obsazený čas (#1611, UC-3): zápis platí hned a jedna karta navrhne
 * každému termínu první volný čas po návratu. Nic se nepřesune ani neodejde bez schválení; po něm dostane každý zákazník
 * jednu zprávu bez důvodu a termín, který se mezitím změnil, se přeskočí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je
 * pondělí 9. 11. 2026 10:00, Novák má termín ve středu 11. 11. v 9:00 a druhý zákazník ve čtvrtek 12. 11. v 10:00.
 * Nepřítomnost 11.–13. 11.: volno je od pondělí 16. 11., úterý 17. 11. je svátek.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->other = $this->scene->otherCustomer();
    $company = $this->scene->company->id;

    /** Řemeslník napíše, že je pryč; vrátí výsledek nástroje. */
    $this->away = function (string $first = '2026-11-11', string $return = '2026-11-14', string $said = 'Od středy do pátku jsem pryč.'): string {
        $model = TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => $first, 'return_date' => $return]),
            Reply::withText('Zapsala jsem to.'),
        ]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0][0];
    };
    /** Oba termíny scény: [Novákův, druhého zákazníka]. */
    $this->both = function (): array {
        $ids = [$this->scene->agreed(Appointments::slot('2026-11-11 09:00')), $this->other->agreed(Appointments::slot('2026-11-12 10:00'))];
        HoldTurns::consumers();
        Turns::drainEvents();

        return $ids;
    };
    /** @return list<Proposal> karty přesunů od nejstarší */
    $this->cards = fn (): array => CompanyContext::run($company, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderBy('created_at')->orderBy('id')->get()->all());
    $this->decide = function (string $decision): Proposal {
        $card = ($this->cards)()[0];
        Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => $decision]);
        HoldTurns::consumers();

        return Proposals::load($this->scene->company, $card->id);
    };
    /** Nabídnutý začátek čekajícího přesunu termínu, nebo `null`. */
    $this->movedTo = fn (string $id): ?string => CompanyContext::run($company, fn () => Appointment::query()->where('replaces_appointment_id', $id)
        ->where('state', AppointmentState::AwaitingCustomer)->first()?->startsAt()->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'));
    /** @return list<RoomMessage> */
    $this->outbound = fn (): array => CompanyContext::run($company, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->orderBy('id')->get()->all());
    /** Začátky navržené kartou podle termínu. @return array<string, string> */
    $this->offered = fn (Proposal $card): array => array_map(
        fn (string $at): string => substr($at, 0, 16),
        array_column(array_column($card->payload['command']['input']['items'], 'message'), 'starts_at'),
    );
});

it('nepřítomnost bez termínů: zapíše se a karta nevznikne', function () {
    expect(($this->away)())->not->toContain('přesun')
        ->and(($this->cards)())->toBe([]);
});

it('dva termíny: jedna karta se dvěma návrhy po návratu, každý jiný den; nic se nepřesunulo ani neodešlo', function () {
    [$first, $second] = ($this->both)();
    $before = count(($this->outbound)());

    $result = ($this->away)();
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->status)->toBe(ProposalStatus::Pending)
        ->and($cards[0]->subject_type)->toBe('conversation')
        ->and($cards[0]->subject_id)->toBe($this->scene->workerId)
        ->and($cards[0]->requires_signature)->toBeFalse()
        ->and(MoveAppointmentsCommand::appointmentIds($cards[0]->payload['command']['input']))->toBe([$first, $second])
        ->and(($this->offered)($cards[0]))->toBe(['2026-11-16T08:00', '2026-11-18T08:00'])
        ->and($cards[0]->payload['text'])->toContain('místo středa 11. 11. v 9:00 navrhnu pondělí 16. 11. v 8:00')->toContain('navrhnu středa 18. 11. v 8:00')
        ->and($result)->toContain('Navrhla jsem jejich přesun, zatím se nic nezměnilo')->toContain($cards[0]->id)
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and(($this->movedTo)($first))->toBeNull()
        ->and(($this->outbound)())->toHaveCount($before);
});

it('po schválení dostane každý zákazník jednu zprávu s novým časem a bez důvodu, původní termíny platí do potvrzení', function () {
    [$first, $second] = ($this->both)();
    ($this->away)(said: 'Od středy do pátku jsem na dovolené u moře.');
    $before = count(($this->outbound)());

    $card = ($this->decide)('approve');
    $sent = array_slice(($this->outbound)(), $before);
    $bodies = array_combine(array_map(fn (RoomMessage $message) => $message->room_id, $sent), array_map(fn (RoomMessage $message) => $message->body, $sent));

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-16 08:00', '2026-11-18 08:00'])
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($sent)->toHaveCount(2)
        ->and($bodies[HoldTurns::room($this->scene)])->toStartWith('Domluvený termín 11. listopadu potřebujeme přesunout. Nově by to šlo v pondělí 16. listopadu v 8:00. Hodí se vám to?')
        ->and($bodies[HoldTurns::room($this->other)])->toStartWith('Domluvený termín 12. listopadu potřebujeme přesunout. Nově by to šlo ve středu 18. listopadu v 8:00. Hodí se vám to?')
        ->and(implode(' ', $bodies))->not->toContain('dovolen')->not->toContain('moře')->not->toContain('pryč')
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('v pondělí 16. listopadu v 8:00')->not->toContain('Beze změny');
});

it('odmítnutí: nic se nezmění a zákazníkům nic neodejde', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    $before = count(($this->outbound)());

    $card = ($this->decide)('decline');

    expect($card->outcome)->toBe(SettlementOutcome::Declined)
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, null])
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and(($this->outbound)())->toHaveCount($before);
});

it('termín mezitím zrušený se přeskočí, druhý se přesune a Bára ví, který zůstal', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    Appointments::ok($this->scene->cancel($this->scene->customer(), $first));
    HoldTurns::consumers();
    $before = count(($this->outbound)());

    $card = ($this->decide)('approve');

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, '2026-11-18 08:00'])
        ->and(array_map(fn (RoomMessage $message) => $message->room_id, array_slice(($this->outbound)(), $before)))->toBe([HoldTurns::room($this->other)])
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('Beze změny zůstaly');
});

it('navržený čas mezitím obsadil jiný termín: ten se přeskočí celý, bez zprávy', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    $this->scene->otherCustomer('603444555')->agreed(Appointments::slot('2026-11-16 08:00'));
    HoldTurns::consumers();
    $before = count(($this->outbound)());

    ($this->decide)('approve');

    expect([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, '2026-11-18 08:00'])
        ->and(array_slice(($this->outbound)(), $before))->toHaveCount(1);
});

it('když mezitím skončily všechny termíny, karta je neprovedená', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    Appointments::ok($this->scene->cancel($this->scene->customer(), $first));
    Appointments::ok($this->other->cancel($this->other->customer(), $second));
    HoldTurns::consumers();
    $before = count(($this->outbound)());

    expect(($this->decide)('approve')->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->outbound)())->toHaveCount($before);
});

it('po návratu není volno: karta nevznikne a Bára dostane důvod', function () {
    ($this->both)();
    CompanyActions::run($this->scene->company, new RecordAbsence($this->scene->workerId, LocalDate::fromString('2026-11-14'), LocalDate::fromString('2026-12-12')), actor: $this->scene->tradesman());

    expect(($this->away)())->toContain('Přesun jsem nenavrhla žádný.')->toContain('není volný čas')
        ->and(($this->cards)())->toBe([]);
});

it('zákazník, kterému není kam napsat, na kartě není a Bára řekne proč', function () {
    [$first] = ($this->both)();
    People::unreachable($this->other->customerId);

    $result = ($this->away)();

    expect(MoveAppointmentsCommand::appointmentIds(($this->cards)()[0]->payload['command']['input']))->toBe([$first])
        ->and($result)->toContain('Bez návrhu zůstávají')->toContain('není kam napsat');
});

it('opakovaný zápis z téže zprávy druhou kartu nezaloží', function () {
    ($this->both)();
    $call = Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-11', 'return_date' => '2026-11-14']);
    TradesmanTurns::ask($this->scene, 'Od středy do pátku jsem pryč.', [
        new Reply([...$call->content, ...$call->content], StopReason::ToolCall, $call->usage),
        Reply::withText('Zapsala jsem to.'),
    ]);

    expect(($this->cards)())->toHaveCount(1);
});

it('delší nepřítomnost přes tytéž termíny starší návrh nahradí', function () {
    ($this->both)();
    ($this->away)();
    ($this->away)('2026-11-11', '2026-11-19', 'Vlastně jsem pryč až do příští středy.');

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(($this->offered)(($this->cards)()[1]))->toBe(['2026-11-19T08:00', '2026-11-20T08:00']);
});

it('zrušená nepřítomnost stáhne čekající návrh přesunů', function () {
    ($this->both)();
    ($this->away)();
    $entry = (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->value('id'));
    BlindFake::knows($entry, 'záznam z přípravy testu');

    $model = TradesmanTurns::ask($this->scene, 'Nakonec nikam nejedu.', [
        Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry]),
        Reply::withText('Zrušila jsem to.'),
    ]);

    expect(($this->cards)()[0]->status)->toBe(ProposalStatus::Withdrawn)
        ->and(ReplyTurns::results($model)[0][0])->toContain('Návrh přesunout termíny z toho času už neplatí');
});

it('obsazený čas v jednom dni navrhne termínu čas až po jeho konci', function () {
    ($this->both)();
    TradesmanTurns::ask($this->scene, 'Ve středu od devíti do dvanácti jsem u doktora.', [
        Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-11', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '12:00']),
        Reply::withText('Zapsala jsem to.'),
    ]);

    expect(($this->offered)(($this->cards)()[0]))->toBe(['2026-11-12T08:00']);
});
