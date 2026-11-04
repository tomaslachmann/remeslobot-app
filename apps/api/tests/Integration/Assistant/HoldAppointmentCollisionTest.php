<?php

use App\Domain\Appointments\Consumers\TradesmanQuestions;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Srážka podržení z tahu zákazníka s jiným čekajícím termínem (rozhodnutí k PR #401: srážka termínu
 * v tahu zákazníka). Řemeslník dostane jedinou otázku, otázku srážky s návrhem řešení; ta nahrazuje
 * předání tahu a nástroj `appointment_request` nepoloží. S povolením zůstává i zpráva řemeslníkovi.
 * Otázku srážky zakládá konzument logu mimo tah; tah se o ní dozví z výsledku nástroje.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

it('srážka bez povolení: řemeslník dostane jen otázku srážky, žádné předání ani otázku k podržení', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();

    expect(HoldTurns::appointments($scene)[1]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($result->isError)->toBeFalse()
        ->and($result->content)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.')
        ->and(HoldTurns::questions($scene))->toBe(['appointment_collision'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        // Jen oznámení o podržení druhého zákazníka, z tahu nic.
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Zákazník si vybral termín, čeká na tvoje potvrzení.']])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('srážka s povolením: zpráva řemeslníkovi a otázka srážky, žádné předání; „domluvil“ zpráva neřekne', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::appointments($scene)[1]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::otherProposals($scene))->toBe([
            ['notice', 'Podržela jsem termín středa 11. 11. v 9:00, čeká na tvoje potvrzení. Kryje se s jiným čekajícím termínem, srážku rozhodneš v otázce ke srážce.'],
            ['notice', 'Zákazník si vybral termín, čeká na tvoje potvrzení.'],
        ])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_collision'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($result->content)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});

// Fail-closed: když otázku srážky složit nejde (dřívější termín chybí), čekající podržení bez otázky nezůstane.
it('srážka bez dřívějšího termínu: konzument položí aspoň otázku k podržení', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $row = CompanyContext::run($scene->company->id, fn () => DB::table('domain_events')->where('type', 'appointment.requested')->where('aggregate_id', $id)->sole());
    $row->payload = json_encode([...json_decode($row->payload, true), 'collides_with_appointment_id' => (string) Str::uuid7()]);

    CompanyContext::run($scene->company->id, fn () => app(TradesmanQuestions::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class))));

    expect(array_map(fn ($question) => $question->payload, $scene->proposals('question')))
        ->toEqual([['kind' => 'appointment_request', 'appointment_id' => $id, 'version' => 1]]);
});
