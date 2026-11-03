<?php

namespace Tests\Support\Appointments;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Nástroj registrovaný jen v testu (#344; skutečné nástroje termínů přinese #345): potvrdí termín
 * z argumentu modelu přes `Actions::run` za aktéra tahu. Rozsah povolení bere ze zákazníka
 * místnosti tahu, nikdy z argumentu; návrh je odložený testovací příkaz k místnosti.
 */
final class ConfirmTool implements TurnTool
{
    public const string NAME = 'confirm_appointment';

    /** Kolik dalších spuštění spadne výjimkou dřív, než akci provede (pád workeru po rozhodnutí brány). */
    public static int $crashes = 0;

    public function __construct(private readonly Actions $actions) {}

    public static function register(): void
    {
        app()->tag([self::class], AssistantServiceProvider::TOOLS);
        app()->forgetInstance(TurnTools::class);
        self::$crashes = 0;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Potvrdí termín.', '{"type":"object","properties":{"appointment_id":{"type":"string"}},"required":["appointment_id"]}');
    }

    public function riskType(): string
    {
        return ConfirmAppointment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => Room::query()->find($turn->subjectId)?->person_id);
    }

    public function defer(ToolCall $call, ToolRun $run): Deferral
    {
        return new Deferral(new SubjectRef(RoomSubject::NAME, $run->turn->subjectId), 'Test: potvrdit termín', new CommandCall('test_command', []));
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if (self::$crashes > 0) {
            self::$crashes--;

            throw new RuntimeException('Worker spadl po rozhodnutí brány.');
        }
        $id = $call->input['appointment_id'] ?? '';
        $result = $this->actions->run($run->actor(), new ConfirmAppointment(is_string($id) ? $id : ''), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? 'Potvrzeno.' : "Neprovedeno: {$result->reason}");
    }
}
