<?php

namespace App\Domain\Assistant\Tools\FreeTime;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TradesmanFreeTime;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\FreeTime\FreeTimeBlock;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `get_free_time(from, to)` (#219, „Kdy mám volno?“): celá volná okna řemeslníka ve dnech
 * od–do z kalendáře ({@see TradesmanFreeTime}, #26) jako blok volna. Kalendář je vždy uživatele, za
 * kterého parťák jedná. Okno, které už začalo, ukáže od teď; co už proběhlo, ne.
 *
 * Obsazení a nepřítomnosti jsou z databáze (#603). Co v nich není, je volno (zakladatel 7. 11. 2026:
 * „Prázdný = volno, eval později (Recommended)“). Jen zdroj, který aplikace napojený nemá, blok vede
 * mezi neznámými (`unknown`): neznámé není volné a parťák to řemeslníkovi řekne (rozhodnutí manažera
 * k PR #460). Kalendář bez pracovní doby je chyba.
 * Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class FreeTimeTool implements Free, TurnTool
{
    public const string NAME = 'get_free_time';

    private const string DESCRIPTION = 'Kdy má řemeslník volno: celá volná okna v jeho pracovní době mezi termíny, ve dnech od–do (nejvýš 31 dní). '
        .'Když rozsah neřekne, vezmi dnešek a šest dalších dní. Řemeslník okna uvidí jako blok volna.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"from":'.InputDays::DATE_SCHEMA.',"to":'.InputDays::DATE_SCHEMA.'},"required":["from","to"]}');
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
        $input = InputDays::range($call);
        if (is_string($input)) {
            return ToolOutcome::error($input);
        }
        $timezone = TradesmanCalendar::timezone($run);
        $days = $timezone->days($input->from, $input->to);
        $now = CarbonImmutable::now();

        if ($days->end <= $now) {
            return ToolOutcome::error('Ty dny už jsou pryč, volno v nich není.');
        }
        $worker = TradesmanCalendar::worker($run);
        $free = TradesmanFreeTime::windows($run, $worker, $days, $now, $timezone);

        if ($free instanceof CalendarNotConfigured) {
            return ToolOutcome::error('Firma ještě nemá nastavenou pracovní dobu, volno z kalendáře spočítat nejde. Řekni to řemeslníkovi.');
        }
        $slots = ['from' => (string) $input->from, 'to' => (string) $input->to, ...$free];
        // Blok navíc nese termíny těch dnů, ať okno, které není celý den, řekne, co den zabírá (#602).
        $parts = CompanyContext::run($run->turn->companyId, fn () => app(WorkerSchedule::class)->between($worker, $days, $timezone));

        // Model dostane okno jen s časem a dnem v týdnu, jako dřív: `extent` a termíny jsou pro blok.
        return SourcedResult::of(
            self::NAME,
            [...$slots, 'windows' => ScheduleSlots::withWeekday(array_map(fn (array $window) => array_diff_key($window, ['extent' => true]), $free['windows']))],
            new Block(FreeTimeBlock::NAME, [...$slots, 'appointments' => ScheduleSlots::forBlock($parts)]),
        );
    }
}
