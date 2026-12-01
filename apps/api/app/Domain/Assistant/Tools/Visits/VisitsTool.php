<?php

namespace App\Domain\Assistant\Tools\Visits;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Conversation\Blocks\Visits\VisitsBlock;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `list_visits(name, person_id)` (#219, „Kdy jsem byl u Malého?“): domluvené termíny
 * řemeslníka u zákazníka, které už proběhly, od nejnovějšího, jako blok návštěv. Zákazníka najde
 * podle jména ({@see PersonSearch}); když se jménem shoduje víc lidí, vrátí je modelu a ten se
 * zeptá, kterého řemeslník myslí, a pošle jeho `person_id`. Kalendář je vždy uživatele, za kterého
 * parťák jedná. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class VisitsTool implements Free, TurnTool
{
    public const string NAME = 'list_visits';

    /** Kolik lidí se stejným jménem model dostane na výběr a kolik návštěv nejvýš (moje volba, implementace). */
    public const int LIMIT = 5;

    public const int VISITS = 20;

    /** Na co se řemeslníka zeptat, když jménu nikdo neodpovídá. */
    private const string ASK_NOBODY = 'Zeptej se řemeslníka, jak se zákazník jmenuje.';

    private const string DESCRIPTION = 'Kdy byl řemeslník u zákazníka: jeho domluvené termíny u něj, které už proběhly, od nejnovějšího. '
        .'Řemeslník je uvidí jako blok návštěv. Pošli jméno zákazníka v 1. pádě (Malý, ne Malého). '
        .'Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí, a pak pošli jeho person_id; ID z výsledku dřívějšího tahu použij rovnou, bez nového hledání podle jména.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, PersonTargets::INPUT_SCHEMA);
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
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            $people = PersonTargets::of($call, self::LIMIT);
            $person = PersonTargets::unknownId($call, $people, SearchRecordsTool::NAME) ?? PersonTargets::single(self::NAME, $people, self::ASK_NOBODY);

            if ($person instanceof ToolOutcome) {
                return $person;
            }
            $timezone = TradesmanCalendar::timezone($run);
            $now = CarbonImmutable::now();
            $worker = TradesmanCalendar::worker($run);
            $schedule = app(WorkerSchedule::class);
            $visits = $schedule->visits($worker, $person->id, $now, $timezone, self::VISITS);
            // TODO(#293): částka a zaplaceno u návštěvy (návrh 7f), až budou platby.
            $slots = [
                'customer' => (string) $person->display_name, 'customer_short' => $person->short_name, 'person_id' => $person->id, 'initial' => $person->initial,
                'total' => $schedule->visitCount($worker, $person->id, $now), 'visits' => ScheduleSlots::forBlock($visits),
            ];

            return SourcedResult::of(
                self::NAME,
                ['customer' => (string) $person->display_name, 'visits' => ScheduleSlots::forModel($visits)],
                new Block(VisitsBlock::NAME, ScheduleSlots::withoutMissing($slots, ['customer_short', 'initial'])),
            );
        });
    }
}
