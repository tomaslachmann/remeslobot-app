<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): oznámení po úkonu z brány („proveď a oznam“), když si zákazník
 * v rozhovoru vybere termín. Brána dnes `alone` a `do_and_tell` nerozlišuje: řemeslník dostane oznámení vždy, ať je
 * „sama“ dohoda firmy, člověka, nebo obojí. Bez dohody a s „zeptej se“ drží `AutonomyAgreementsTest` (podržení čeká).
 *
 * | Firma | Zákazník | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|---|
 * | `alone` | – | domluveno, oznámení ano | po převodu na `act` + `notify: log` by oznámení zmizelo; jestli je to vědomá změna, určí #2537 | 2 (#2537) |
 * | `alone` | `do_and_tell` | domluveno, oznámení ano | oznámení ano | 2 (#2537) |
 * | `do_and_tell` | `alone` | domluveno, oznámení ano | totéž: po převodu by oznámení zmizelo | 2 (#2537) |
 * | `do_and_tell` | – | domluveno, oznámení ano | stejně | – |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

afterEach(fn () => HoldTurns::repair());

// DNES, změní etapa 2 (#2537): po úkonu z brány oznámení přijde i při „sama“; `notify` to má řídit dohodou.
it('zákazník si vybere termín a termíny smí Bára sama: termín je domluvený a řemeslník dostane oznámení při každé úrovni', function (?string $company, ?string $person) {
    foreach (['company' => $company, 'person' => $person] as $scope => $level) {
        if ($level !== null) {
            Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, $scope, $scope === 'person' ? $this->scene->customerId : null, Rules::COMPOSED, ['level' => $level, 'area' => 'appointments']));
        }
    }
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Queue::fake();

    HoldTurns::turn($this->scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId));

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::otherProposals($this->scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.']])
        ->and(HoldTurns::questions($this->scene))->not->toContain('appointment_request');
})->with([
    'firma „dej vědět“' => ['do_and_tell', null],
    'firma „sama“' => ['alone', null],
    'firma „sama“, zákazník „dej vědět“' => ['alone', 'do_and_tell'],
    'firma „dej vědět“, zákazník „sama“' => ['do_and_tell', 'alone'],
    'jen zákazník „sama“' => [null, 'alone'],
])->group('agreements-today');
