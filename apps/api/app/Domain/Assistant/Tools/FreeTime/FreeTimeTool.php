<?php

namespace App\Domain\Assistant\Tools\FreeTime;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\FreeTime\FreeTimeBlock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `free_time(from, to)` (#219, „Kdy mám volno?“): celá volná okna řemeslníka ve dnech
 * od–do z kalendáře ({@see Availability}, #26) jako blok volna. Kalendář je vždy uživatele, za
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
    public const string NAME = 'free_time';

    /** Na kolik dní nejvýš nástroj volno hledá (moje volba, implementace). */
    public const int MAX_DAYS = 31;

    private const string DESCRIPTION = 'Kdy má řemeslník volno: celá volná okna v jeho pracovní době mezi termíny, ve dnech od–do (nejvýš 31 dní). '
        .'Když rozsah neřekne, vezmi dnešek a šest dalších dní. Řemeslník okna uvidí jako blok volna.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"from":'.TradesmanCalendar::DATE_SCHEMA.',"to":'.TradesmanCalendar::DATE_SCHEMA.'},"required":["from","to"]}');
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
        $from = TradesmanCalendar::date($call, 'from');
        $to = TradesmanCalendar::date($call, 'to');

        if ($from === null || $to === null) {
            return ToolOutcome::error(TradesmanCalendar::INVALID_DATE);
        }
        if ($to->compare($from) < 0 || ($to->utcMidnight() - $from->utcMidnight()) / 86400 >= self::MAX_DAYS) {
            return ToolOutcome::error('Volno hledám ve dnech od–do, nejvýš '.self::MAX_DAYS.' dní. Zkus kratší rozsah.');
        }
        $timezone = TradesmanCalendar::timezone($run);
        $days = $timezone->days($from, $to);
        $now = CarbonImmutable::now();

        if ($days->end <= $now) {
            return ToolOutcome::error('Ty dny už jsou pryč, volno v nich není.');
        }
        $range = new TimeRange(max($days->start, $now), $days->end);
        $known = CompanyContext::run($run->turn->companyId, fn () => app(CompanyCalendar::class)->known(TradesmanCalendar::worker($run), $range));

        if ($known instanceof CalendarNotConfigured) {
            return ToolOutcome::error('Firma ještě nemá nastavenou pracovní dobu, volno z kalendáře spočítat nejde. Řekni to řemeslníkovi.');
        }
        // Blok volna má okno jako `{start, end}` (kontrakt bloku, mobil); převod času je v IsoTimeRange.
        $window = function (TimeRange $free) use ($now, $timezone): array {
            $fields = IsoTimeRange::toFieldsIn(new TimeRange(max($free->start, $now), $free->end), $timezone);

            return ['start' => $fields['starts_at'], 'end' => $fields['ends_at']];
        };
        $slots = ['from' => (string) $from, 'to' => (string) $to, 'windows' => array_map(
            $window, app(Availability::class)->slots($known->snapshot, $range),
        ), 'unknown' => $known->unknown];

        return SourcedResult::of(self::NAME, $slots, new Block(FreeTimeBlock::NAME, $slots));
    }
}
