<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HasCallTargets;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rules\Authorization\Inform;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Rules;

/*
 * Cíle volání nástroje (`CallTargets`, ADR 0051): brána, tvrzení odpovědi i oznámení po úkonu rozhodují nad týmiž cíli.
 * Dohody na zakázce tu test zapisuje rovnou do databáze, samostatnost ani komunikaci na zakázce řemeslník zatím dát neumí.
 *
 * | Volání | Dohody | Výsledek |
 * |---|---|---|
 * | nástroj říká zakázku A | Novák: termíny sama; A: o termínech nedávej vědět | provede se, oznámení je jen v deníku |
 * | nástroj říká zakázku B | totéž | provede se a řemeslník dostane oznámení |
 * | nástroj říká zakázku A | Novák: termíny sama; A: zeptej se | brána povolení nedá |
 * | nástroj říká zakázku A, zpráva ven | Novák: termíny sama a sama nepiš | brána povolení nedá |
 * | `create_appointment`, `confirm_offered_time` | jen zakázka z volání: termíny sama | brána povolení nedá: ID poslal model |
 */

uses(CleanDatabase::class);

const TARGETS_TOOL = 'targets_tool';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň');
    $this->turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, HoldTurns::room($this->scene), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $this->gate = fn (ToolCall $call) => app(ToolGate::class)->decide($call, $this->turn);
});

/** Zaregistruje nástroj, který o sobě říká cíl `$jobId` a účinek `$effect`; akce je z oblasti termínů. */
function targetsTool(string $jobId, Effect $effect = Effect::Internal): HasCallTargets
{
    $tool = new class($jobId, $effect) implements Free, HasCallTargets
    {
        public function __construct(private string $jobId, private Effect $effect) {}

        public function name(): string
        {
            return TARGETS_TOOL;
        }

        public function definition(): Tool
        {
            return new Tool(TARGETS_TOOL, 'Něco provede.', '{"type":"object","properties":{}}');
        }

        public function riskType(): string
        {
            return HoldAppointment::class;
        }

        public function effect(): Effect
        {
            return $this->effect;
        }

        public function callTargets(ToolCall $call, AssistantTurn $turn): array
        {
            return [new Target(Job::ref($this->jobId), Relation::Subject)];
        }

        public function defer(ToolCall $call, ToolRun $run): ?Deferral
        {
            return null;
        }

        public function person(ToolCall $call, AssistantTurn $turn): ?string
        {
            return null;
        }

        public function modes(): array
        {
            return [AssistantMode::Customer];
        }

        public function run(ToolCall $call, ToolRun $run): ToolOutcome
        {
            return new ToolOutcome('Hotovo.', notice: new ToolNotice('Provedeno bez ptaní.'));
        }
    };
    if (! app()->bound('test.targets_tool')) {
        app()->tag(['test.targets_tool'], AssistantServiceProvider::TOOLS);
    }
    app()->instance('test.targets_tool', $tool);
    app()->forgetInstance(TurnTools::class);

    return $tool;
}

it('brána i oznámení po úkonu čtou cíle, které nástroj říká sám: tichá dohoda na zakázce volání ztiší jen její úkon', function (bool $own, Inform $inform) {
    Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::written($this->scene->company, 'notify', 'job', $this->scene->jobId, ['mode' => 'log', 'topic' => 'appointments']);
    targetsTool($own ? $this->scene->jobId : $this->other);
    $call = new ToolCall('call_1', TARGETS_TOOL, '{}');

    $verdict = ($this->gate)($call);
    $run = new ToolRun($this->turn, TurnKey::call($this->turn->id, 1, 0), $this->scene->assistant()->under($verdict->ceiling));
    $outcome = app(ExecuteAndNotifyDecision::class)->apply($call, $run, $verdict);

    expect($verdict->decision)->toBe(Verdict::ExecuteAndNotify->value)
        ->and(CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->findOrFail($outcome->proposalId)->inform))->toBe($inform);
})->with(['zakázka s dohodou' => [true, Inform::Log], 'jiná zakázka zákazníka' => [false, Inform::Alert]]);

it('brána rozhoduje nad cílem a účinkem, které nástroj říká sám', function (string $kind, array $params, Effect $effect, string $ownDecision, string $otherDecision) {
    Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::written($this->scene->company, $kind, 'job', $this->scene->jobId, $params);
    $decision = function (string $jobId) use ($effect): string {
        targetsTool($jobId, $effect);

        return ($this->gate)(new ToolCall('call_1', TARGETS_TOOL, '{}'))->decision;
    };

    expect([$decision($this->scene->jobId), $decision($this->other)])->toBe([$ownDecision, $otherDecision]);
})->with([
    '„zeptej se“ na zakázce volání' => ['autonomy', ['level' => 'ask', 'topic' => 'appointments'], Effect::Internal, 'execute', 'execute_and_notify'],
    'zákaz psát na zakázce volání, úkon jde ven' => ['never_initiate', ['forbids' => true], Effect::Outward, 'execute', 'execute_and_notify'],
    'zákaz psát na zakázce volání, úkon je jen zápis' => ['never_initiate', ['forbids' => true], Effect::Internal, 'execute_and_notify', 'execute_and_notify'],
]);

it('tvrzení odpovědi rozhoduje nad cíli volání, které dostane: povolení na zakázce platí jen pro jistý cíl', function () {
    Rules::written($this->scene->company, 'autonomy', 'job', $this->scene->jobId, ['level' => 'act', 'topic' => 'invoice_facts']);
    $tool = targetsTool($this->scene->jobId);
    $resolved = [['claim' => [], 'kind' => app(InvoiceClaim::class), 'support' => ['document_id' => (string) Str::uuid7()]]];
    $decide = fn (CallTargets $targets): ?bool => app(ReplyClaims::class)->decision($resolved, Actor::assistant($this->scene->company->id), $targets)?->granted;

    expect($decide(CallTargets::of($tool, new ToolCall('call_1', TARGETS_TOOL, '{}'), $this->turn, $this->scene->customerId)))->toBeTrue()
        ->and($decide(CallTargets::concerning($this->scene->customerId)))->toBeFalse();
});

it('zakázka, kterou do volání napsal model, není jistá: povolení jen na ní bráně nestačí, „zeptej se“ na ní platí', function (string $name, array $input) {
    $input = array_map(fn (mixed $value): mixed => $value === 'job' ? $this->scene->jobId : $value, $input);
    $call = new ToolCall('call_1', $name, json_encode($input, JSON_THROW_ON_ERROR));
    $level = fn (string $level): string => Rules::written($this->scene->company, 'autonomy', 'job', $this->scene->jobId, ['level' => $level, 'topic' => 'appointments']);

    $level('act');
    expect(($this->gate)($call)->decision)->toBe(Verdict::Execute->value);

    Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    expect(($this->gate)($call)->decision)->toBe(Verdict::ExecuteAndNotify->value);

    Rules::written($this->scene->company, 'autonomy', 'job', $this->other, ['level' => 'ask', 'topic' => 'appointments']);
    expect(($this->gate)($call)->decision)->toBe(Verdict::Execute->value);
})->with([
    'podržení' => [CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [], 'job_id' => 'job', 'title' => null]],
    'potvrzení nabídnutého času' => [ConfirmOfferedTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00']],
]);
