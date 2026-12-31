<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Appointments\AppointmentTool;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny v rozhovoru se zákazníkem přes tah (#344, rozhodnutí k PR #348): s povolenou oblastí
 * termínů v rozsahu zákazníka parťák sám podrží (rovnou domluvené), navrhne jiný čas za řemeslníka
 * a uvolní nabídku a řemeslník o tom dostane zprávu (proveď a oznam). Bez povolení a u úkonu bez
 * oblasti se ptá: vznikne návrh ke schválení a termín zůstane, jak byl.
 * Podržení má skutečný nástroj `create_appointment` (#345) a testy v `CreateAppointmentToolTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    AppointmentTool::register();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** Nejnovější termín zakázky scény (nový termín z podržení), nebo `null`. */
function grantedLatest(Appointments $scene): ?Appointment
{
    return CompanyContext::run($scene->company->id, fn () => Appointment::query()->where('job_id', $scene->jobId)->orderByDesc('created_at')->first());
}

/**
 * Návrhy tahu k místnosti kromě otázek (předání na konci tahu): druh a text oznámení řemeslníkovi.
 *
 * @return list<array{string, mixed}>
 */
function grantedProposals(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('subject_type', 'room')->where('type', '<>', 'question')->orderBy('created_at')->get()
        ->map(fn (Proposal $proposal) => [$proposal->type, $proposal->type === 'notice' ? $proposal->payload['text'] : null])->all());
}

it('parťák s povolením oblasti jedná o termínu za řemeslníka a řemeslník dostane zprávu; bez povolení, a u úkonu bez oblasti i s ním, se ptá', function (Closure $setup, ?AppointmentState $granted, ?AppointmentState $asked, bool $grant) {
    $scene = Appointments::scene();
    GrantedAreas::install($grant, onlyFor: $scene->customerId);
    [$tool, $input, $id] = $setup($scene);
    $acts = $grant && $granted !== null;
    BlindFake::knows($input['appointment_id'], 'termín z přípravy testu; v rozhovoru ho Bára má z výsledku get_job_details nebo create_appointment, test ten krok vynechává');
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_appointment'), Reply::withText('Hotovo.'), ...($acts ? [ReplyTurns::forcedFails()] : [])]);

    Turns::run($scene->company, $room);

    $appointment = $id === null ? grantedLatest($scene) : $scene->load($id);
    // Po kartě schválení se vynucená odpověď (#1070) nevolá: věc je u řemeslníka a scénář ji nenabízí; po provedení bez ptaní ano.
    expect($model->prompts())->toHaveCount($acts ? 3 : 2)
        ->and(Turns::steps($scene->company))->toContain('gate_decision:'.($acts ? 'execute_and_notify' : 'propose'))
        ->and($appointment?->state)->toBe($acts ? $granted : $asked)
        ->and(grantedProposals($scene))->toBe($acts
            ? [['notice', "Provedeno bez ptaní, oblast je povolená: Test: {$tool}"]]
            : [['approval', null]]);
})->with([
    // Potvrdit za řemeslníka, odmítnout, zrušit a prodloužit je bez oblasti (`WithoutArea`), povolení je nepustí.
    'potvrdit podržení zákazníka' => [fn (Appointments $s) => ['confirm_appointment', ['appointment_id' => $id = $s->held($s->assistant(), Appointments::slot('2026-11-11 09:00'))], $id], null, AppointmentState::AwaitingTradesman],
    // Zakladatel k PR #348: „proste idealni asistent“; termín pak čeká na zákazníka.
    'navrhnout jiný čas za řemeslníka' => [fn (Appointments $s) => ['propose_appointment_time', ['appointment_id' => $id = $s->held($s->assistant(), Appointments::slot('2026-11-11 09:00')), ...AppointmentTool::during(Appointments::slot('2026-11-11 13:00'))], $id], AppointmentState::AwaitingCustomer, AppointmentState::AwaitingTradesman],
    // Review #348, kolo 2, B1: přesun domluveného čeká na zákazníka (nejnovější termín), bez povolení zůstane jen původní domluvený.
    'navrhnout jiný čas k domluvenému termínu' => [function (Appointments $s) {
        $id = $s->agreed(Appointments::slot('2026-11-11 09:00'));
        // Přesun vznikne později než původní, aby byl nejnovějším termínem zakázky.
        test()->travelTo(Appointments::at('2026-11-09 10:05'));

        return ['propose_appointment_time', ['appointment_id' => $id, ...AppointmentTool::during(Appointments::slot('2026-11-11 13:00'))], null];
    }, AppointmentState::AwaitingCustomer, AppointmentState::Agreed],
    'odmítnout podržení' => [fn (Appointments $s) => ['decline_appointment', ['appointment_id' => $id = $s->held($s->assistant(), Appointments::slot('2026-11-11 09:00'))], $id], null, AppointmentState::AwaitingTradesman],
    'uvolnit nabídnutý termín' => [fn (Appointments $s) => ['release_appointment', ['appointment_id' => $id = $s->held($s->tradesman(), Appointments::slot('2026-11-11 09:00'))], $id], AppointmentState::Released, AppointmentState::AwaitingCustomer],
    'zrušit domluvený termín' => [fn (Appointments $s) => ['test_cancel_appointment', ['appointment_id' => $id = $s->agreed(Appointments::slot('2026-11-11 09:00'))], $id], null, AppointmentState::Agreed],
    'prodloužit lhůtu po otázce' => [function (Appointments $s) {
        $id = $s->held($s->tradesman(), Appointments::slot('2026-11-12 09:00'));
        test()->travelTo(Appointments::at('2026-11-10 12:00'));
        Appointments::timers();
        Appointments::timers();

        return ['extend_appointment_hold', ['appointment_id' => $id], $id];
    }, null, AppointmentState::AwaitingCustomer],
])->with(['s povolením oblasti' => true, 'bez povolení oblasti' => false]);
