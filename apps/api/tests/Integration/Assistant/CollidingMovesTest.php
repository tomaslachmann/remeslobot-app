<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;

/*
 * Termíny, do kterých padne zapsaná nepřítomnost nebo obsazený čas (#1611, UC-3): zápis platí hned a jedna karta navrhne
 * každému termínu první volný čas po návratu. Firma scény dohodu o termínech nemá, takže se nic nepřesune ani neodejde bez
 * schválení (s dohodou viz `CollidingMovesByAgreementTest`); po něm dostane každý zákazník
 * jednu zprávu bez důvodu a termín, který se mezitím změnil, se přeskočí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je
 * pondělí 9. 11. 2026 10:00, Novák má termín ve středu 11. 11. v 9:00 a druhý zákazník ve čtvrtek 12. 11. v 10:00.
 * Nepřítomnost 11.–13. 11.: volno je od pondělí 16. 11., úterý 17. 11. je svátek.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich zpráva v noci čeká na ráno a test by jinak závisel na skutečné hodině.
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->other = $this->scene->otherCustomer();
    $company = $this->scene->company->id;

    /** Řemeslník napíše, že je pryč; vrátí výsledek nástroje. */
    $this->away = function (string $first = '2026-11-11', string $return = '2026-11-14', string $said = 'Od středy do pátku jsem pryč.'): string {
        $model = TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'first_day' => $first, 'return_date' => $return]),
            Reply::withText('Zapsala jsem to.'),
        ]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0][0];
    };
    /** Obsazený čas, jedno volání na den: [den, od, do], bez hodin celý den. */
    $this->busy = function (array ...$days): void {
        $calls = array_map(fn (array $day, int $index): Reply => Reply::withToolCall(RecordBusyTimeTool::NAME, count($day) === 1
            ? ['appointments_decided' => false, 'date' => $day[0], 'all_day' => true, 'from_time' => null, 'to_time' => null]
            : ['appointments_decided' => false, 'date' => $day[0], 'all_day' => false, 'from_time' => $day[1], 'to_time' => $day[2]], id: "call_busy_{$index}"), $days, array_keys($days));
        TradesmanTurns::ask($this->scene, 'Mám obsazeno: '.implode(', ', array_merge(...$days)).'.', [
            new Reply(array_merge(...array_map(fn (Reply $call): array => $call->content, $calls)), StopReason::ToolCall, $calls[0]->usage),
            Reply::withText('Zapsala jsem to.'),
        ]);
        Turns::drainEvents();
    };
    /** Řemeslník záznam zruší; vrátí výsledek nástroje. */
    $this->cancelEntry = function (string $entry): string {
        BlindFake::knows($entry, 'záznam z přípravy testu');
        $model = TradesmanTurns::ask($this->scene, 'Nakonec nikam nejedu.', [
            Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry]),
            Reply::withText('Zrušila jsem to.'),
        ]);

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
        $card = array_last(($this->cards)());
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
        ->and($cards[0]->payload['text'])->toContain('teď středa 11. 11. v 9:00, navrhnu pondělí 16. 11. v 8:00')->toContain('navrhnu středa 18. 11. v 8:00')
        // Znění zprávy i připojenou větu o lhůtě karta říká předem.
        ->toContain('Napíšu: „Domluvený termín 11. listopadu potřebujeme přesunout. Nově by to šlo v pondělí 16. listopadu v 8:00. Hodí se vám to?“')->toContain(OfferedTimeText::DEADLINE_NOTE)
        ->and(app(MoveAppointmentsCommand::class)->messageText($cards[0]->payload['command']['input']))->toContain('v pondělí 16. listopadu v 8:00')->toContain('ve středu 18. listopadu v 8:00')
        ->and($result)->toContain('Navrhla jsem přesun, zatím se nic nezměnilo')->toContain('ať se rozhodne')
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
        ->toContain('Termín prosím potvrďte nejpozději ')
        ->and($bodies[HoldTurns::room($this->other)])->toStartWith('Domluvený termín 12. listopadu potřebujeme přesunout. Nově by to šlo ve středu 18. listopadu v 8:00. Hodí se vám to?')
        ->toContain('Termín prosím potvrďte nejpozději ')
        ->and(implode(' ', $bodies))->not->toContain('dovolen')->not->toContain('moře')->not->toContain('pryč')
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        // Karta má dvě zprávy: stav jedné z nich Bára nedostane jako stav celé karty.
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ApprovedMessages::class)->ofProposals([$card->id])))->toBe([])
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

it('navržený den mezitím zabrala jiná nepřítomnost: termín se přeskočí, druhý projde', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    CompanyActions::run($this->scene->company, new RecordAbsence($this->scene->workerId, LocalDate::fromString('2026-11-16'), LocalDate::fromString('2026-11-17')), actor: $this->scene->tradesman());

    ($this->decide)('approve');

    expect([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, '2026-11-18 08:00']);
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
    $call = fn (string $id): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'first_day' => '2026-11-11', 'return_date' => '2026-11-14'], id: $id);
    $model = TradesmanTurns::ask($this->scene, 'Od středy do pátku jsem pryč.', [
        new Reply([...$call('call_first')->content, ...$call('call_again')->content], StopReason::ToolCall, $call('call_usage')->usage),
        Reply::withText('Zapsala jsem to.'),
    ]);

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Pending])
        ->and(ReplyTurns::results($model)[1][0])->toContain('Přesun už je navržený: ')->toContain('navrhnu pondělí 16. 11. v 8:00');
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

    $result = ($this->cancelEntry)((string) CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->value('id')));

    expect(($this->cards)()[0]->status)->toBe(ProposalStatus::Withdrawn)
        ->and($result)->toContain('Návrh přesunout termíny zrušeného záznamu už neplatí')->not->toContain('běží nabídka');
});

it('obsazený čas v jednom dni navrhne napřed týž den po konci a po schválení se termín přesune tam', function () {
    [$first] = ($this->both)();

    ($this->busy)(['2026-11-11', '09:00', '12:00']);
    expect(($this->offered)(($this->cards)()[0]))->toBe(['2026-11-11T12:00']);

    ($this->decide)('approve');
    expect(($this->movedTo)($first))->toBe('2026-11-11 12:00')
        ->and(array_last(($this->outbound)())->body)->toStartWith('Domluvený termín potřebujeme přesunout. Nově by to šlo ve středu 11. listopadu ve 12:00.');
});

it('když v den obsazeného času po jeho konci volno není, navrhne další den', function () {
    ($this->both)();
    $this->scene->otherCustomer('603444555')->agreed(Appointments::slot('2026-11-11 15:00'));

    ($this->busy)(['2026-11-11', '09:00', '14:30']);

    expect(($this->offered)(($this->cards)()[0]))->toBe(['2026-11-12T08:00']);
});

it('„ve středu a ve čtvrtek mám obsazeno“: dva zápisy v jednom tahu dají jednu kartu s časy spočítanými znovu', function () {
    [$first, $second] = ($this->both)();

    ($this->busy)(['2026-11-11'], ['2026-11-12']);
    $waiting = array_values(array_filter(($this->cards)(), fn (Proposal $card): bool => $card->status === ProposalStatus::Pending));

    expect($waiting)->toHaveCount(1)
        ->and(MoveAppointmentsCommand::appointmentIds($waiting[0]->payload['command']['input']))->toBe([$first, $second])
        ->and(($this->offered)($waiting[0]))->toBe(['2026-11-13T08:00', '2026-11-16T08:00']);
});

it('další zápis bez termínů, který zabere navržený čas, kartu spočítá znovu; zápis jinam ji nechá být', function () {
    ($this->both)();
    ($this->busy)(['2026-11-11', '09:00', '12:00']);
    ($this->busy)(['2026-11-18', '09:00', '10:00']);
    expect(($this->cards)())->toHaveCount(1);

    ($this->busy)(['2026-11-11', '12:00', '14:00']);

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(($this->offered)(($this->cards)()[1]))->toBe(['2026-11-11T14:00']);
});

it('zrušení jednoho ze dvou zápisů nechá na kartě termín toho druhého', function () {
    [, $second] = ($this->both)();
    ($this->busy)(['2026-11-11'], ['2026-11-12']);
    $entry = data_get(array_last(($this->cards)())->payload, 'command.input.items.0.entry_id');

    ($this->cancelEntry)($entry);

    expect(MoveAppointmentsCommand::appointmentIds(array_last(($this->cards)())->payload['command']['input']))->toBe([$second])
        ->and(array_last(($this->cards)())->status)->toBe(ProposalStatus::Pending);
});

it('kartu schválí i věta v rozhovoru', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    CardOutcomeWaits::install();
    $card = ($this->cards)()[0]->id;

    SentenceAnswers::turn($this, $this->scene, 'Jo, pošli jim to.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Jo, pošli jim to.', 'answer' => SendAt::now($this->scene->company, $card)]));
    HoldTurns::consumers();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-16 08:00', '2026-11-18 08:00']);
});

it('zákaz kontaktu po vzniku karty: přesun bez zprávy nezůstane, druhý termín projde', function () {
    [$first, $second] = ($this->both)();
    ($this->away)();
    CompanyActions::run($this->scene->company, new SetContactRefusal($this->scene->customerId, true));
    $before = count(($this->outbound)());

    ($this->decide)('approve');

    expect([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, '2026-11-18 08:00'])
        ->and(array_slice(($this->outbound)(), $before))->toHaveCount(1);
});

it('termín, který Bára přesunout nemá nebo neumí, na kartu nejde a řekne proč', function (Closure $make, string $why) {
    $make($this->scene);
    HoldTurns::consumers();

    expect(($this->away)())->toContain('Přesun jsem nenavrhla žádný.')->toContain($why)
        ->and(($this->cards)())->toBe([]);
})->with([
    'zaměření delší než v nastavení' => [fn (Appointments $scene) => $scene->agreed(Appointments::slot('2026-11-11 09:00', 120)), 'jinou délku'],
    'na víc dní' => [fn (Appointments $scene) => Appointments::ok($scene->hold($scene->tradesman(), [Appointments::slot('2026-11-11 08:00', 240), Appointments::slot('2026-11-12 08:00', 240)], AppointmentKind::Work)), 'na víc dní'],
    '„mluvím jen já“' => [function (Appointments $scene): void {
        $scene->agreed(Appointments::slot('2026-11-11 09:00'));
        Outbound::silent($scene->company, $scene->customerId);
    }, 'Bez návrhu zůstávají'],
    'přesun, který už čeká' => [fn (Appointments $scene) => Appointments::ok($scene->propose($scene->tradesman(), $scene->agreed(Appointments::slot('2026-11-11 09:00')), Appointments::slot('2026-11-19 09:00'))), 'Bez návrhu zůstávají'],
]);

it('odklad v noci: termín se přesune hned a Bára ví, kdy zprávy odejdou', function () {
    [$first] = ($this->both)();
    ($this->away)();
    Outbound::at('2026-11-09 22:30');

    $card = array_last(($this->cards)());
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, SendAt::later($this->scene->company, $card->id));
    HoldTurns::consumers();

    expect(($this->movedTo)($first))->toBe('2026-11-16 08:00')
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('Zpráva s novým časem odejde ');
});

it('výmaz jednoho ze zákazníků kartu stáhne', function () {
    ($this->both)();
    ($this->away)();

    expect(CompanyActions::run($this->scene->company, new ErasePerson($this->other->customerId))->ok())->toBeTrue()
        ->and(($this->cards)()[0]->status)->toBe(ProposalStatus::Withdrawn);
});

it('tentýž termín dvakrát karta nepřijme', function () {
    ($this->both)();
    ($this->away)();
    $payload = ($this->cards)()[0]->payload;
    $payload['command']['input']['items'][1] = $payload['command']['input']['items'][0];

    expect(Proposals::raise($this->scene->company, 'approval', $payload, $this->scene->workerId, subjectType: 'conversation')->ok())->toBeFalse()
        ->and(($this->cards)())->toHaveCount(1);
});
