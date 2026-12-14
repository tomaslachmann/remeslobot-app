<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Zákazník adresu dát nechce (#1190, zakladatel 18. 11. 2026 v #818: „termín bez adresy a musí říct řemeslníkovi,
 * že zákazník nedal adresu, ať mu zavolá“; 19. 11. „Důvod, ne podmínka“): kód termín bez adresy neblokuje a
 * „zákazník nedal“ není stav v datech, jen věta Báry v zápisu poptávky (#1197). Přes šev tahu s fake modelem
 * se hlídá, že termín se podrží, zakázka adresu nedostane, věta o adrese zůstane v zápisu a řemeslník dostane
 * jedinou kartu termínu, která zastoupí kartu poptávky a větu mu ukáže pod fakty ze záznamů (#1198). Jestli se Bára na adresu zeptá jednou a zákazníka nehoní, posuzuje model (TODO(#746)).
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

it('termín bez adresy: čas se podrží, zakázka adresu nemá a věta o tom je v zápisu poptávky na kartě termínu', function () {
    ['token' => $token, 'company' => $companyId, 'user' => $owner] = CompanyDetailsApi::owner($this);
    $scene = Appointments::scene(Companies::find($companyId), workerId: $owner->id);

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
    $list = $this->withToken($token)->getJson("/api/companies/{$scene->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
    [$card] = $list->json('proposals');

    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(HoldTurns::otherProposals($scene))->toBe([])
        ->and(Jobs::load($scene->company, $scene->jobId)->site())->toBeNull()
        ->and($brief?->open)->toBe(NO_ADDRESS_SENTENCE)
        // Karta termínu nese poptávku: adresa ze záznamů chybí a věta o ní je v zápisu pod fakty.
        ->and($list->json('proposals'))->toHaveCount(1)
        ->and($card['payload']['kind'])->toBe('appointment_request')
        ->and($card['enquiry'])->toBe([
            'job_id' => $scene->jobId,
            'title' => 'Koupelna Nováková',
            'site' => null,
            'brief' => ['about' => 'Oprava kohoutku.', 'open' => NO_ADDRESS_SENTENCE],
            'company_brief' => null,
        ]);
});
