<?php

use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CollisionTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Srážka podržení z tahu zákazníka s jiným čekajícím termínem (rozhodnutí k PR #401: srážka termínu
 * v tahu zákazníka; #352, část 4a). Kód otázku srážky nezakládá: událost srážky probudí myšlení a to
 * řemeslníkovi navrhne řešení jedinou kartou `collision_resolution`, která nahrazuje předání tahu
 * (`appointment_request` tah nepoloží). Druhé volání myšlení k téže srážce druhou kartu nezaloží (D2).
 * S povolením zůstává i zpráva řemeslníkovi. „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení
 * úterý 10. 11. 12:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

it('srážka bez povolení: žádná otázka z kódu ani předání, myšlení navrhne jednu kartu řešení a druhou nezaloží', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $earlier = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();
    $later = HoldTurns::appointments($scene)[1];

    expect($later->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.')
        ->and(HoldTurns::questions($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([])
        // Jen oznámení o podržení druhého zákazníka, z tahu nic.
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Zákazník si vybral termín, čeká na tvoje potvrzení.']])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');

    $input = ['appointment_id' => $earlier, 'other_appointment_id' => $later->id, 'reason' => 'Dvořák byl první.'];
    $first = CollisionTurns::resolve($scene->company, HoldTurns::room($scene), $input);
    $second = CollisionTurns::resolve($scene->company, HoldTurns::room($other), $input);
    [$card] = CollisionTurns::cards($scene->company);

    expect($first)->toContain(ProposeCollisionResolutionTool::ASKED)
        ->and($second)->toStartWith(sprintf(ProposeCollisionResolutionTool::ALREADY_PROPOSED, $card->id, $card->payload['text']))
        ->and(HoldTurns::questions($scene))->toBe([CollisionResolutionContent::NAME]);
});

it('srážka s povolením: zpráva řemeslníkovi, žádná otázka z kódu ani předání; „domluvil“ zpráva neřekne', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::appointments($scene)[1]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::otherProposals($scene))->toBe([
            ['notice', 'Podržela jsem termín středa 11. 11. v 9:00, čeká na tvoje potvrzení. Kryje se s jiným čekajícím termínem, řešení srážky ti navrhnu zvlášť.'],
            ['notice', 'Zákazník si vybral termín, čeká na tvoje potvrzení.'],
        ])
        ->and(HoldTurns::questions($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($result->text)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});
