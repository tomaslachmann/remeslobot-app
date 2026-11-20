<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Zákazník adresu dát nechce (#1190, zakladatel 18. 11. 2026 v #818: „termín bez adresy a musí říct řemeslníkovi,
 * že zákazník nedal adresu, ať mu zavolá“; 19. 11. „Důvod, ne podmínka“): kód termín bez adresy neblokuje a
 * „zákazník nedal“ není stav v datech, jen věta Báry v zápisu poptávky (#1197). Přes šev tahu s fake modelem
 * se hlídá, že termín se podrží, zakázka adresu nedostane, věta o adrese zůstane v zápisu a řemeslník dostane
 * jedinou kartu termínu. Jestli se Bára na adresu zeptá jednou a zákazníka nehoní, posuzuje model (TODO(#746)).
 */

uses(CleanDatabase::class);

const NO_ADDRESS_SENTENCE = 'Adresu zákazník nechtěl říct, řemeslník mu má zavolat a zeptat se.';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    GrantedAreas::install(false);
});

afterEach(fn () => HoldTurns::repair());

it('termín bez adresy: čas se podrží, zakázka adresu nemá a věta o tom je v zápisu poptávky', function () {
    $scene = Appointments::scene();

    FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)),
        Reply::withToolCall(UpdateEnquiryBriefTool::NAME, ['job_id' => $scene->jobId, 'about' => 'Oprava kohoutku.', 'open' => NO_ADDRESS_SENTENCE], id: 'call_brief'),
        Reply::withText('Vyřídím.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($scene->company, HoldTurns::room($scene));
    HoldTurns::consumers();
    [$appointment] = HoldTurns::appointments($scene);
    $brief = CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($scene->jobId));

    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Jobs::load($scene->company, $scene->jobId)->site())->toBeNull()
        ->and($brief?->open)->toBe(NO_ADDRESS_SENTENCE);
});

it('pokyny zákazníka dávají adrese důvod a ukládají ji nástrojem; nepodmiňují jí termín', function () {
    $instructions = app(CustomerMode::class)->instructions();

    expect($instructions)->toContain(SaveJobAddressTool::NAME, UpdateEnquiryBriefTool::NAME, 'domluv termín bez ní');
});
