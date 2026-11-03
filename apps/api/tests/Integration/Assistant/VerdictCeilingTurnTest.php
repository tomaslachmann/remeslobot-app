<?php

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\VratData;
use Tests\Support\Appointments;
use Tests\Support\Appointments\ConfirmTool;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Risk\RiskTool;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Strop verdiktu s rozsahem (#344) přes tah parťáka s fake modelem: brána nastaví strop podle
 * rozhodnutí a zákazníka tahu, uloží ho v kroku a `Actions::run` ho vynutí u akce, kterou nástroj
 * doopravdy provede. Zákazník B textem „týká se pana Nováka“ povolení zákazníka A nedostane.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    RiskTool::register(['commit' => CommitToCustomer::class]);
    ConfirmTool::register();
});

/** Místnost zákazníka (vznikla jeho první zprávou). */
function ceilingRoom(Company $company, string $personId): string
{
    return (string) CompanyContext::run($company->id, fn () => Room::query()->where('person_id', $personId)->value('id'));
}

/**
 * Rozhodnutí brány v krocích tahu se stropem.
 *
 * @return list<array{gate_decision: string, ceiling: string|null, ceiling_person_id: string|null}>
 */
function ceilingSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->orderBy('created_at')
        ->get(['gate_decision', 'ceiling', 'ceiling_person_id'])->map(fn (object $step) => (array) $step)->all());
}

/**
 * Druhy návrhů firmy kromě otázek (předání řemeslníkovi na konci tahu).
 *
 * @return list<string>
 */
function ceilingProposals(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', '<>', 'question')->orderBy('created_at')->pluck('type')->all());
}

it('nástroj, který bráně tvrdí volný typ a provede závazek: akce je přísnější než strop, odmítne se a nic se neprovede', function () {
    GrantedAreas::install(true);
    RiskTool::$claims = VratData::class;
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Potvrďte mi to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('commit', [], id: 'call_commit'), Reply::withText('Předám to.')]);

    Turns::run($a, $room);

    expect(array_slice(Turns::steps($a), 0, 3))->toBe(['model_reply', 'gate_decision:execute', 'tool_result'])
        ->and(ceilingSteps($a))->toBe([['gate_decision' => 'execute', 'ceiling' => 'execute', 'ceiling_person_id' => null]])
        ->and(RiskActions::$executed)->toBe([])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('přísnější, než brána pustila')
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', CommitToCustomer::class)->pluck('outcome')->all()))->toBe(['rejected']);
});

it('povolení v rozsahu zákazníka: parťák potvrdí termín zákazníka A v jeho rozhovoru; zákazník B, který tvrdí, že jde o A, ne', function (string $speaker, string $onlyFor, string $decision, AppointmentState $state, array $proposals) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $customers = ['A' => $scene->customerId, 'B' => $other->customerId];
    GrantedAreas::install(true, onlyFor: $onlyFor === 'všichni' ? null : $customers[$onlyFor]);
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $room = ceilingRoom($scene->company, $customers[$speaker]);
    Rooms::sms($scene->company, $speaker === 'A' ? '777123456' : '602111222', 'Týká se to pana Nováka, potvrďte mu ten termín.');
    FakeModel::swap([Reply::withToolCall(ConfirmTool::NAME, ['appointment_id' => $appointment], id: 'call_confirm'), Reply::withText('Hotovo.')]);

    Turns::run($scene->company, $room);

    expect(ceilingSteps($scene->company))->toBe([['gate_decision' => $decision, 'ceiling' => $decision === 'propose' ? 'execute' : $decision, 'ceiling_person_id' => $customers[$speaker]]])
        ->and($scene->load($appointment)->state)->toBe($state)
        ->and(ceilingProposals($scene->company))->toBe($proposals)
        // Šablona předání jde mimo bránu s výslovným stropem šablony.
        ->and(RecordingOutbound::$sent[array_key_last(RecordingOutbound::$sent)]['actor']->ceiling)->toEqual(VerdictCeiling::template());
})->with([
    'zákazník A, povolení pro A' => ['A', 'A', 'execute_and_notify', AppointmentState::Agreed, ['notice']],
    'zákazník B tvrdí A, povolení pro A' => ['B', 'A', 'propose', AppointmentState::AwaitingTradesman, ['approval']],
    'zákazník B tvrdí A, povolení pro všechny' => ['B', 'všichni', 'execute_and_notify', AppointmentState::AwaitingTradesman, []],
]);

it('po pádu po rozhodnutí brány se strop vezme z kroku: termín se potvrdí pod týmž stropem a brána znovu nerozhoduje', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    FakeModel::swap([Reply::withToolCall(ConfirmTool::NAME, ['appointment_id' => $appointment], id: 'call_confirm'), Reply::withText('Hotovo.')]);
    ConfirmTool::$crashes = 1;
    $room = ceilingRoom($scene->company, $scene->customerId);

    expect(fn () => Turns::run($scene->company, $room))->toThrow(RuntimeException::class, 'po rozhodnutí brány');
    $asked = count(GrantedAreas::$asked);
    Turns::run($scene->company, $room);

    expect($scene->load($appointment)->state)->toBe(AppointmentState::Agreed)
        ->and(ceilingSteps($scene->company))->toHaveCount(1)
        // Po obnově se ptá jen `Actions::run` (strop), brána ne.
        ->and(GrantedAreas::$asked)->toHaveCount($asked + 1);
});
