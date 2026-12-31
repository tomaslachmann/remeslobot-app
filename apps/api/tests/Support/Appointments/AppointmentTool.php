<?php

namespace Tests\Support\Appointments;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelAppointment;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\DeclineAppointment;
use App\Domain\Appointments\Actions\ExtendAppointmentHold;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\LostConnectionException;

/**
 * Nástroje termínů registrované jen v testu (#344; podržení má skutečný nástroj `create_appointment`, #345, ostatní přinese #345 dál): provedou akci termínu
 * z argumentu modelu přes `Actions::run` za aktéra tahu. Zákazníka volání tvrdí podle cílového
 * agregátu z argumentu modelu (termín, zakázka), jako nástroj, který agregát načte; rozsah ale
 * dává režim tahu a jiného zákazníka brána odmítne. Návrh je odložený testovací příkaz k místnosti.
 */
final class AppointmentTool implements TurnTool
{
    public const string PROPOSE = 'propose_appointment_time';

    /** Kolik dalších spuštění spadne výjimkou dřív, než akci provede (pád workeru po rozhodnutí brány). */
    public static int $crashes = 0;

    /** Tvrdí nástroj zákazníka cílového agregátu (`true`), nebo žádného? */
    public static bool $claimsTarget = true;

    /**
     * @param  class-string<Action>  $type
     * @param  Closure(array<string, mixed>): Action  $action
     */
    public function __construct(
        private readonly string $name,
        private readonly string $type,
        private readonly Closure $action,
    ) {}

    public static function register(): void
    {
        foreach (self::catalog() as $name => [$type, $action]) {
            app()->bind("test.appointment_tool.{$name}", fn () => new self($name, $type, $action));
            app()->tag(["test.appointment_tool.{$name}"], AssistantServiceProvider::TOOLS);
        }
        app()->forgetInstance(TurnTools::class);
        self::$crashes = 0;
        self::$claimsTarget = true;
    }

    /** Vstup nástroje s časem `$during`. @return array{starts_at: string, ends_at: string} */
    public static function during(TimeRange $during): array
    {
        return ['starts_at' => $during->start->toIso8601String(), 'ends_at' => $during->end->toIso8601String()];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): Tool
    {
        return new Tool($this->name, "Test: {$this->name}.", '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return $this->type;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return self::$claimsTarget ? CompanyContext::run($turn->companyId, fn () => self::target($call->input)) : null;
    }

    public function defer(ToolCall $call, ToolRun $run): Deferral
    {
        return new Deferral(new SubjectRef(RoomSubject::NAME, $run->turn->subjectId), "Test: {$this->name}", new CommandCall('test_command', []));
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if (self::$crashes > 0) {
            self::$crashes--;

            throw new LostConnectionException('Worker spadl po rozhodnutí brány.');
        }
        $result = app(Actions::class)->run($run->actor(), ($this->action)($call->input), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? 'Hotovo.' : "Neprovedeno: {$result->reason}");
    }

    /** @return array<string, array{class-string<Action>, Closure(array<string, mixed>): Action}> */
    private static function catalog(): array
    {
        $id = fn (array $in): string => (string) ($in['appointment_id'] ?? '');
        $during = fn (array $in): array => [new TimeRange(CarbonImmutable::parse((string) $in['starts_at']), CarbonImmutable::parse((string) $in['ends_at']))];

        return [
            'confirm_appointment' => [ConfirmAppointment::class, fn (array $in) => new ConfirmAppointment($id($in))],
            'decline_appointment' => [DeclineAppointment::class, fn (array $in) => new DeclineAppointment($id($in))],
            // Jiný název než skutečný `cancel_appointment` (#1602): registr nástrojů jména nezdvojí.
            'test_cancel_appointment' => [CancelAppointment::class, fn (array $in) => new CancelAppointment($id($in))],
            'release_appointment' => [ReleaseAppointment::class, fn (array $in) => new ReleaseAppointment($id($in))],
            'extend_appointment_hold' => [ExtendAppointmentHold::class, fn (array $in) => new ExtendAppointmentHold($id($in))],
            self::PROPOSE => [ProposeAppointmentTime::class, fn (array $in) => new ProposeAppointmentTime($id($in), $during($in))],
        ];
    }

    /** Zákazník cílového agregátu z argumentu modelu (termín, nebo zakázka). @param array<string, mixed> $in */
    private static function target(array $in): ?string
    {
        $jobId = isset($in['appointment_id']) ? Appointment::query()->find($in['appointment_id'])?->job_id : ($in['job_id'] ?? null);

        return is_string($jobId) ? Job::query()->find($jobId)?->customer_person_id : null;
    }
}
