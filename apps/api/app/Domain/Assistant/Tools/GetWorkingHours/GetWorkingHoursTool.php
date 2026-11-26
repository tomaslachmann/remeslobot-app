<?php

namespace App\Domain\Assistant\Tools\GetWorkingHours;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\WorkingHoursNow;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Pracovní doba, jak platí teď (#1644): firemní týden a vlastní doba řemeslníka, který mluví. Bára ji čte, než navrhne
 * změnu („v pátek jen do dvanácti“), a když se řemeslník zeptá, kdy vlastně pracuje. Nic nemění. Jen v režimu řemeslník.
 */
final readonly class GetWorkingHoursTool implements Free, TurnTool
{
    public const string NAME = 'get_working_hours';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Přečte pracovní dobu, podle které nabízíš zákazníkům volné časy: firemní týden a případně vlastní dobu řemeslníka, který mluví. '
        .'Zavolej ji před propose_working_hours a když se zeptá, kdy pracuje.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{},"additionalProperties":false}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        try {
            $now = CompanyContext::run($run->turn->companyId, fn () => WorkingHoursNow::read(TradesmanCalendar::worker($run)));
        } catch (InvalidCalendarSettings $invalid) {
            return ToolOutcome::error('Pracovní doba se nepřečetla. '.$invalid->getMessage());
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }
        if ($now->company === null) {
            return new ToolOutcome('Firma pracovní dobu zatím nemá nastavenou, takže zákazníkům nejde nabídnout žádný termín. Zeptej se řemeslníka, kdy pracuje, a navrhni ji (propose_working_hours).');
        }

        return new ToolOutcome('Firemní pracovní doba: '.$now->company->text().'. '
            .($now->own === null ? 'Vlastní dobu řemeslník nemá, platí firemní.' : 'Vlastní doba řemeslníka, která firemní nahrazuje: '.$now->own->text().'.'));
    }
}
