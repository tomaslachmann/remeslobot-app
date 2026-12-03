<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Nástroj podržení `hold_appointment` po pádu a při souběhu (#345, review #401, B1 a L6). Obnovené
 * volání (stejný klíč) kontroly před akcemi neopakuje: podržení, které už proběhlo, by narazilo
 * samo na sebe (vlastní domluvený čas) nebo na lhůtu, která se mezitím posunula. Vrátí původní
 * výsledek a doplní, co řemeslníkovi chybí (otázku nebo zprávu). Poptávka, ke které podržení
 * nevzniklo kvůli souběhu, zůstane a další pokus v tahu ji použije.
 * „Teď“ je pondělí 9. 11. 2026 10:00; středu 9:00 jde podržet do úterý 18:00 (večer před termínem), lhůta úterý 12:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

/**
 * Tah s voláním `$input`, který spadne na rozbitém zápisu (`$table`, u kroků jen `$kind`), a jeho
 * obnova po opravě (a po `$meanwhile`); vrátí výstup volání z obnovy, se kterým výsledek pro model
 * začíná.
 */
function holdCrashed(Appointments $scene, array $input, string $table, ?string $kind = null, ?Closure $meanwhile = null): ToolOutcome
{
    $room = HoldTurns::room($scene);
    $model = FakeModel::swap([HoldTurns::call($input), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::breakInserts($table, $kind);

    expect(fn () => Turns::run($scene->company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    if ($meanwhile !== null) {
        $meanwhile();
    }
    RecordingDecision::forget();
    Turns::run($scene->company, $room);
    $output = RecordingDecision::output('call_hold');

    expect(array_last($model->prompts()[1]->messages)->content[0]->content)->toStartWith($output->text);

    return $output;
}

it('obnovený tah po pádu před výsledkem nástroje nepodrží podruhé ani nezaloží druhou poptávku či otázku', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), 'assistant_turn_steps', 'tool_result');

    expect(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and($result->isError)->toBeFalse()
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('s povolením: obnova po pádu před výsledkem vrátí domluvený termín, ne „čas není volný“', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), 'assistant_turn_steps', 'tool_result');
    [$enquiry] = HoldTurns::enquiries($scene);

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.')
        ->and(HoldTurns::facts($result))->toMatchArray(['state' => 'agreed', 'new_enquiry_job_id' => $enquiry->id])
        ->and(HoldTurns::facts($result))->not->toHaveKey('free_slots')
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho. K termínu jsem založila novou poptávku.']])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

// Review #1206, S1: obnovené podržení, ke kterému zakázku vybral kód, ji ve výsledku nese také.
it('obnova po pádu podržení s job_id null u jediné otevřené zakázky: výsledek nese job_id a název zakázky', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Výměna baterie'), 'assistant_turn_steps', 'tool_result');

    expect($result->isError)->toBeFalse()
        ->and(HoldTurns::facts($result))->toMatchArray(['job_id' => $scene->jobId, 'job_title' => 'Koupelna Nováková', 'new_enquiry_job_id' => null])
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::enquiries($scene))->toBe([]);
});

it('s povolením: obnova po pádu při zápisu zprávy řemeslníkovi zprávu doplní, přesně jednu', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), 'proposals');

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.')
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(array_column(HoldTurns::otherProposals($scene), 0))->toBe(['notice'])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('bez povolení: obnova po večeru před termínem (lhůta se posunula) vrátí podržený termín a jedinou otázku', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    // V úterý po 18:00 už se středa 9:00 nestihne ověřit, takže kontrola předem by ji odmítla.
    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), 'assistant_turn_steps', 'tool_result', fn () => test()->travelTo(Appointments::at('2026-11-10 18:30')));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at.')
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::appointments($scene)[0]->hold_expires_at?->eq(Appointments::at('2026-11-10 12:00')))->toBeTrue()
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

// Review #401, kolo 2, S1: obnova vezme hotové podržení dřív, než znovu čte scénu (člen, zakázka).
it('s povolením a otevřenou zakázkou: obnova po pádu zprávy vrátí termín, i když se mezitím změnila scéna', function (Closure $meanwhile) {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'proposals', meanwhile: fn () => $meanwhile($scene));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.')
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho.']])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
})->with([
    'firma mezitím má druhého člena' => [fn (Appointments $scene) => Companies::addMember($scene->company, Companies::user())],
    'zakázka se mezitím zavřela' => [fn (Appointments $scene) => Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Lost, 1, CloseReason::CustomerRejected)))],
]);

// Review #401, kolo 2, L1: pád mezi poptávkou a podržením; obnova poptávku použije a kontrolu předem neopakuje.
it('obnova po pádu mezi poptávkou a podržením: rozhodne akce a model dostane ID založené poptávky', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    // V úterý po 18:00 se středa 9:00 už nestihne ověřit, takže ji odmítne akce (`before_hold_deadline`).
    $result = holdCrashed($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), 'appointments', meanwhile: fn () => test()->travelTo(Appointments::at('2026-11-10 18:30')));
    [$enquiry] = HoldTurns::enquiries($scene);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Ten čas se už do večera před termínem nestihne ověřit.')
        ->and($result->text)->toContain('Poptávka zákazníka už vznikla (new_enquiry_job_id)')
        ->and(HoldTurns::facts($result)['new_enquiry_job_id'])->toBe($enquiry->id)
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

it('souběh po založení poptávky: model dostane její ID a další pokus v tahu ji použije, druhá nevznikne', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);
    HoldTurns::timeTakenMeanwhile();
    FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny')),
        HoldTurns::retry(fn (array $facts) => HoldTurns::input(Appointments::slot('2026-11-11 13:00'), $facts['new_enquiry_job_id'] ?? null, 'Zaměření koupelny'), fn () => HoldTurns::repair()),
        Reply::withText('Hotovo.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($scene->company, HoldTurns::room($scene));
    $refused = RecordingDecision::output('call_hold');
    [$enquiry] = HoldTurns::enquiries($scene);

    expect($refused->isError)->toBeTrue()
        ->and($refused->text)->toStartWith('Termín se nepodržel: Ten čas už je domluvený jinému termínu. Poptávka zákazníka už vznikla (new_enquiry_job_id)')
        ->and(HoldTurns::facts($refused)['new_enquiry_job_id'])->toBe($enquiry->id)
        ->and(RecordingDecision::output('call_hold_retry')->isError)->toBeFalse()
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(array_map(fn ($appointment) => $appointment->job_id, HoldTurns::appointments($scene)))->toBe([$enquiry->id])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request']);
});

it('souběh po založení poptávky bez dalšího pokusu: poptávka zůstane a řemeslník dostane předání', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);
    HoldTurns::timeTakenMeanwhile();

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));
    [$enquiry] = HoldTurns::enquiries($scene);

    expect($result->isError)->toBeTrue()
        ->and(HoldTurns::facts($result)['new_enquiry_job_id'])->toBe($enquiry->id)
        ->and($enquiry->status->value)->toBe('enquiry')
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['handoff']);
});
