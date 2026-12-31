<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Appointments\AppointmentTool;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Risk\RiskTool;
use Tests\Support\Rooms;

/*
 * Nástroj nikdy neběží bez stropu verdiktu (review #348 S1): brána, obal brány nebo krok tahu
 * uložený bez stropu dají nejpřísnější strop, jen volné akce. Závazek se neprovede ani s povolením
 * oblasti pro všechny zákazníky.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    RiskTool::register(['commit' => CommitToCustomer::class]);
    AppointmentTool::register();
});

it('brána, která pustí nástroj bez stropu: nástroj jedná pod nejpřísnějším stropem a závazek se neprovede', function () {
    GrantedAreas::install(true);
    app()->instance(ToolGate::class, new class implements ToolGate
    {
        public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
        {
            return new GateVerdict(ExecuteDecision::NAME);
        }

        public function refuse(ToolCall $call, string $reason): GateVerdict
        {
            return new GateVerdict('reject', $reason);
        }
    });
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Potvrďte mi to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('commit', [], id: 'call_commit'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(RiskActions::$executed)->toBe([])
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', CommitToCustomer::class)->pluck('outcome')->all()))->toBe(['rejected'])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('přísnější, než brána pustila')
        ->and(CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->get(['ceiling', 'ceiling_person_id', 'ceiling_granted'])->map(fn (object $step) => (array) $step)->all()))
        ->toBe([['ceiling' => 'execute', 'ceiling_person_id' => null, 'ceiling_granted' => false]]);
});

it('krok tahu uložený bez stropu: obnovený tah jedná pod nejpřísnějším stropem, jiný čas se nenavrhne', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    BlindFake::knows($appointment, 'termín z přípravy testu; v rozhovoru ho Bára má z výsledku get_job_details nebo create_appointment, test ten krok vynechává');
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    FakeModel::swap([Reply::withToolCall(AppointmentTool::PROPOSE, ['appointment_id' => $appointment, ...AppointmentTool::during(Appointments::slot('2026-11-11 13:00'))], id: 'call_propose'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    AppointmentTool::$crashes = 1;
    expect(fn () => Turns::run($scene->company, $room))->toThrow(RuntimeException::class, 'po rozhodnutí brány');

    // Krok jako před #344: rozhodnutí brány bez stropu.
    DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'gate_decision')
        ->update(['ceiling' => null, 'ceiling_person_id' => null, 'ceiling_granted' => false]);
    Turns::run($scene->company, $room);

    expect($scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', 'like', '%ProposeAppointmentTime')->pluck('outcome')->all()))->toBe(['rejected'])
        ->and($scene->load($appointment)->version)->toBe(1);
});
