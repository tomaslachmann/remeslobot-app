<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalWords;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;

/*
 * Co se Bára dozví o přesunech, které při zápisu nepřítomnosti vyřídila dohoda (#1611, review #2326 kolo 8 S1): přesuny
 * provádí vykonavatel mimo tah, zápis na ně krátce počká jako přesun jednoho termínu a řekne jen to, co se skutečně stalo.
 * Kdo o kartě rozhodne, testuje `CollidingMovesByAgreementTest`. Scéna stejná: „teď“ je pondělí 9. 11. 2026 10:01, Novák má
 * termín ve středu 11. 11. v 9:00 (návrh pondělí 16. 11. v 8:00), druhý zákazník ve čtvrtek 12. 11. v 10:00 (návrh středa
 * 18. 11. v 8:00). Navržený čas během čekání zabere třetí zákazník.
 *
 * | situace | výsledek zápisu |
 * |---|---|
 * | jeden z navržených časů mezitím někdo zabral | komu Bára napsala, komu ne a proč; „vyřízené“ netvrdí |
 * | zabrané jsou oba | nepovedlo se to a proč, nic neodešlo; stejně to řekne i obnovený tah |
 * | vykonavatel do stropu čekání nedoběhne | „ještě posílám“, nic hotového; výsledek i s přeskočeným termínem spustí další tah |
 * | totéž u zápisu, který nahradil návrh z dřívějšího zápisu téže odpovědi | i to, že časy z dřívějšího zápisu neplatí |
 * | druhý den zapsaný až v další odpovědi, první zprávy už odešly | zákazník, jehož nabídnutý čas zabral, dostane druhou zprávu (známý okraj) |
 * | totéž, ale první přesun se ještě neprovedl | zabraný čas zákazníkovi neodejde a řemeslník se to dozví |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $other = $this->scene->otherCustomer();
    $third = $this->scene->otherCustomer('603444555');
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Appointments::ok(CompanyActions::run($company, $agreement, actor: $this->scene->tradesman()));
    }
    Outbound::at('2026-11-09 10:01');
    $this->appointments = [$this->scene->agreed(Appointments::slot('2026-11-11 09:00')), $other->agreed(Appointments::slot('2026-11-12 10:00'))];
    HoldTurns::consumers();
    Turns::drainEvents();
    $this->before = TradesmanTurns::outbound($company);

    /** Třetí zákazník zabere časy `$starts`; počet zpráv se počítá až od té chvíle. */
    $this->take = function (string ...$starts) use ($third, $company): void {
        foreach ($starts as $start) {
            $third->agreed(Appointments::slot($start));
        }
        $this->before = TradesmanTurns::outbound($company);
    };
    $this->absence = fn (): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-11', 'return_date' => '2026-11-14', CollidingMoves::DECIDED => false], id: 'call_away');
    $this->busy = fn (string $day, string $id): Reply => Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => $day, 'all_day' => true, 'from_time' => null, 'to_time' => null, CollidingMoves::DECIDED => false], id: $id);
    /** Tah řemeslníka, každé volání v další odpovědi modelu; vrátí výsledky nástrojů. @return list<string> */
    $this->turn = fn (string $said, Reply ...$calls): array => array_column(ReplyTurns::results(TradesmanTurns::ask($this->scene, $said, [...$calls, Reply::withText('Hotovo.')])), 0);
    /** Kolik zpráv zákazníkům odešlo. */
    $this->sent = fn (): int => TradesmanTurns::outbound($company) - $this->before;
    /** @return list<SettlementOutcome|null> výsledky karet přesunů od nejstarší */
    $this->outcomes = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderBy('created_at')->orderBy('id')->get()->map(fn (Proposal $card) => $card->outcome)->all());
    /** Nabídnutý začátek čekajícího přesunu každého z termínů scény, nebo `null`. @return list<string|null> */
    $this->offered = fn (): array => array_map(fn (string $id): ?string => CompanyContext::run($company->id, fn () => Appointment::query()->where('replaces_appointment_id', $id)
        ->where('state', AppointmentState::AwaitingCustomer)->first()?->startsAt()->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i')), $this->appointments);
    /** Kolikrát zavolá model další tah nad jeho rozhovorem. */
    $this->next = function (): int {
        $model = FakeModel::swap([Reply::withText('Dobře.')]);
        TradesmanTurns::run($this->scene);

        return count($model->prompts());
    };
});

it('navržený čas mezitím zabral jiný termín: ten se přeskočí i se zprávou, druhý odejde a výsledek řekne obojí', function () {
    CardOutcomeWaits::worker(fn () => ($this->take)('2026-11-16 08:00'));

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->offered)())->toBe([null, '2026-11-18 08:00'])
        ->and(($this->sent)())->toBe(1)
        ->and($result)->toContain('Některým z těchto zákazníků jsem podle dohody o termínech už napsala návrh nového času')->toContain('navrhla jsem středa 18. 11. v 8:00')
        ->not->toContain('navrhla jsem pondělí 16. 11.')
        ->toMatch('/Těmhle zákazníkům návrh neodešel: .+, středa 11\. 11\. v 9:00: \S/u')
        ->toContain('O termínech bez návrhu rozhodne on')->not->toContain('Je to vyřízené')
        // Výsledek dostal tenhle tah, další kvůli němu nevznikne.
        ->and(($this->next)())->toBe(0);
});

it('neprošel žádný přesun: výsledek řekne, že se to nepovedlo a proč, i když se tah obnoví', function (bool $resumed) {
    CardOutcomeWaits::worker(fn () => ($this->take)('2026-11-16 08:00', '2026-11-18 08:00'));
    if ($resumed) {
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Od středy do pátku jsem pryč.']);
        $model = FakeModel::swap([($this->absence)(), Reply::withText('Hotovo.')]);
        Turns::breakInserts('assistant_turn_steps', 'tool_result');
        expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
        Turns::repairInserts();
        TradesmanTurns::run($this->scene);
        $result = ReplyTurns::results($model)[0][0];
    } else {
        [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    }

    expect(($this->outcomes)())->toBe([SettlementOutcome::Failed])
        ->and(($this->offered)())->toBe([null, null])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('nepovedlo se to: Žádný termín se nepřesunul a zákazníkům nic neodešlo.')->toContain('zeptej se ho, co s nimi')
        ->not->toContain('už napsala')->not->toContain('Je to vyřízené')->not->toContain('navrhla jsem');
})->with(['první běh' => [false], 'obnovený tah' => [true]]);

it('vykonavatel do stropu čekání nedoběhne: výsledek nic hotového netvrdí a přeskočený termín řekne další tah', function () {
    CardOutcomeWaits::stalled();

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    $sentInTurn = ($this->sent)();
    ($this->take)('2026-11-16 08:00');
    Turns::drainEvents();

    expect($result)->toContain('Návrh nového času zákazníkům těchto termínů podle dohody o termínech ještě posílám a nemusí se to povést')->toContain('netvrď, že zprávy odešly')
        ->not->toContain('už napsala')->not->toContain('Je to vyřízené')->not->toContain('navrhla jsem')->not->toContain('ať se rozhodne')
        ->and($sentInTurn)->toBe(0)
        ->and(($this->sent)())->toBe(1)
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toStartWith(ApprovalWords::BY_AGREEMENT.' Je to hotové. ')->toContain('Beze změny zůstaly: ')
        ->and(($this->next)())->toBe(1);
});

it('vykonavatel nedoběhne a zápis nahradil návrh z dřívějšího zápisu téže odpovědi: výsledek řekne, které časy platí', function () {
    CardOutcomeWaits::stalled();

    $together = new Reply([...($this->busy)('2026-11-11', 'call_wed')->content, ...($this->busy)('2026-11-12', 'call_thu')->content], StopReason::ToolCall);
    [, $last] = array_column(ReplyTurns::results(TradesmanTurns::ask($this->scene, 'Ve středu a ve čtvrtek mám obsazeno.', [$together, Reply::withText('Hotovo.')])), 0);

    expect($last)->toContain('ještě posílám a nemusí se to povést')->toContain('Místo časů z dřívějšího zápisu platí tyhle.')->not->toContain('už napsala');
});

it('druhý den zapsaný až v další odpovědi: zákazník s už nabídnutým časem dostane druhou zprávu (známý okraj)', function () {
    [$wednesday, $thursday] = ($this->turn)('Ve středu a ve čtvrtek mám obsazeno.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)('2026-11-12', 'call_thu'));

    expect(($this->outcomes)())->toBe([SettlementOutcome::Approved, SettlementOutcome::Approved])
        ->and($wednesday)->toContain('už napsala návrh nového času')->toContain('navrhla jsem čtvrtek 12. 11. v 8:00')
        ->and($thursday)->toContain('už napsala návrh nového času')->toContain('Nabídnutý termín 12. listopadu potřebujeme změnit.')
        ->and(($this->sent)())->toBe(3);
});

it('druhý den zapsaný v další odpovědi dřív, než se první přesun provedl: zabraný čas zákazníkovi neodejde a řemeslník se to dozví', function () {
    CardOutcomeWaits::stalled();

    [$wednesday] = ($this->turn)('Ve středu a ve čtvrtek mám obsazeno.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)('2026-11-12', 'call_thu'));
    Turns::drainEvents();

    expect($wednesday)->toContain('ještě posílám a nemusí se to povést')->not->toContain('už napsala')
        ->and(($this->outcomes)())->toBe([SettlementOutcome::Failed, SettlementOutcome::Approved])
        ->and(($this->offered)()[0])->toBeNull()
        ->and(($this->sent)())->toBe(1)
        ->and(($this->next)())->toBe(1);
});
