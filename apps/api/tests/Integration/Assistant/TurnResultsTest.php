<?php

use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnResults;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Sdílené čtení výsledků příkazů nástroje v tahu (část #1210): ze záznamu příkazů volání, která skončila bez chyby,
 * ne ze slov modelu. Přes šev: tah zákazníka s fake modelem. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

it('vrátí výsledky příkazů úspěšných volání nástroje v tahu; chybné volání ani jiný nástroj nic nepřidají', function () {
    $scene = Appointments::scene();
    FakeModel::swap([
        HoldTurns::call(['kind' => 'survey', 'parts' => [['starts_at' => 'středa', 'ends_at' => 'v devět']], 'job_id' => $scene->jobId, 'title' => null], 'call_invalid'),
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)),
        Reply::withText('Hotovo.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($scene->company, HoldTurns::room($scene));
    $turn = Turns::first($scene->company);
    [$appointment] = HoldTurns::appointments($scene);
    $results = app(TurnResults::class);

    expect(RecordingDecision::output('call_invalid')->isError)->toBeTrue()
        ->and(RecordingDecision::output('call_hold')->isError)->toBeFalse()
        ->and(array_map(fn (Result $result) => $result->data['appointment_id'] ?? null, $results->of($turn, CreateAppointmentTool::NAME)))->toBe([$appointment->id])
        ->and($results->of($turn, CreateAppointmentTool::NAME, app(TurnJournal::class)->steps($turn)))->toEqual($results->of($turn, CreateAppointmentTool::NAME))
        ->and($results->of($turn, OpenEnquiryTool::NAME))->toBe([]);
});

it('krok volání, jehož záznam příkazu už není (vlastní retence, výmaz), přeskočí: výsledek bez příkazu nevrátí', function () {
    $scene = Appointments::scene();
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    $turn = Turns::first($scene->company);
    $invocation = RecordingDecision::output('call_hold')->actionInvocationId;
    expect(app(TurnResults::class)->of($turn, CreateAppointmentTool::NAME))->toHaveCount(1);

    // Odkaz kroku na záznam příkazu je bez cizího klíče (záznam má vlastní retenci a výmaz, kostra kroku zůstane):
    // krok teď ukazuje na záznam, který už není.
    DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('action_invocation_id', $invocation)->update(['action_invocation_id' => (string) Str::uuid()]);

    expect(app(TurnJournal::class)->steps($turn)->invocations(CreateAppointmentTool::NAME))->toHaveCount(1)
        ->and(app(TurnResults::class)->of($turn, CreateAppointmentTool::NAME))->toBe([]);
});
