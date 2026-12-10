<?php

namespace App\Domain\Assistant\Tools\CalculateDate;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperations;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\DatabaseHolidayCalendar;
use App\Support\Time\HolidaysNotCovered;
use App\Support\Time\LocalDate;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Kalendářní nástroj `calculate_date` (#1896, zakladatel 10. 12. 2026: „Nebylo by dobre mit i nejake kalendarni
 * tool na popis ze to vrati den atd?“): den k datu, posun o dny nebo týdny, rozdíl dvou dat a pracovní dny.
 * Počítá kód v pásmu firmy, model nikdy; druhy počítání jsou moduly v {@see CalendarOperations}. Kontext tahu dává
 * jen {@see TurnClock::CALENDAR_DAYS} dní, tohle je všechno ostatní. Kalendář firmy (termíny, volno) nečte,
 * ty mají vlastní nástroje. Pracovní den je pondělí až pátek mimo státní svátek. Rozhovor s řemeslníkem i se zákazníkem (výjimka z #715, viz `ToolModeSidesTest`).
 */
final readonly class CalculateDateTool implements Free, TurnTool
{
    public const string NAME = 'calculate_date';

    private const string USE = 'Vypočetl to kód v kalendáři firmy, ty nic nepřepočítávej. Datum, den v týdnu a svátek říkej přesně tak, jak jsou ve výsledku.';

    private const string HOLIDAYS_NOTE = 'Svátky pro rok některého z dnů nemám, proto u něj chybí working_day a holiday. Datum a den v týdnu platí, pracovní den ani svátek o něm neříkej.';

    private Tool $definition;

    public function __construct(private CalendarOperations $operations)
    {
        $date = json_decode(InputDays::DATE_SCHEMA, true, 4, JSON_THROW_ON_ERROR);
        $this->definition = new Tool(
            self::NAME,
            'Počítá s daty: den v týdnu a týden k datu, datum o počet dní, týdnů nebo pracovních dní dál či zpět, rozdíl dvou dat. '
                .'Použij ho vždy, když potřebuješ den v týdnu nebo datum, které není v seznamu dnů v kontextu, a u každého posunu, rozdílu '
                .'a počítání pracovních dní; data ani dny nepočítej z hlavy. Zítřek, příští středu a podobné si převeď na data podle kontextu sama, '
                .'nástroj bere a vrací data YYYY-MM-DD. Nečte kalendář firmy: co v něm je (termíny, volno) najdeš v get_day_schedule, get_week_schedule a list_calendar_entries, částky počítá calculate; tyhle nástroje používej, jen když je máš k dispozici. '
                .'Pracovní den je pondělí až pátek mimo státní svátek. Druhy: '
                .implode('; ', array_map(fn ($operation) => $operation->description(), $operations->all())).'.',
            json_encode(['type' => 'object', 'properties' => [
                'operation' => ['type' => 'string', 'enum' => $operations->names(), 'description' => 'Druh počítání.'],
                'date' => [...$date, 'description' => 'Den, od kterého se počítá, YYYY-MM-DD.'],
                'to' => [...$date, 'description' => 'Jen u difference: druhý den YYYY-MM-DD.'],
                'count' => ['type' => 'integer', 'description' => 'U shift a working_days: o kolik dál, záporné je zpět.'],
                'unit' => ['type' => 'string', 'enum' => ['days', 'weeks'], 'description' => 'Jen u shift: jednotka count, výchozí days.'],
            ], 'required' => ['operation', 'date']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return $this->definition;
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
        return [AssistantMode::Tradesman, AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $operation = is_string($call->input['operation'] ?? null) ? $this->operations->find($call->input['operation']) : null;
        if ($operation === null) {
            return ToolOutcome::error('Neznámý druh počítání. Použij: '.implode(', ', $this->operations->names()).'.');
        }

        // Svátky jsou scoped služba, podržet je v konstruktoru nástroje by je podrželo přes joby (TurnToolsGraphTest).
        $holidays = app(DatabaseHolidayCalendar::class);
        [$timezone, $now] = CompanyContext::run($run->turn->companyId, fn () => [TurnClock::timezone(), TurnClock::now()]);
        $hours = WorkingHours::default($timezone);

        $unknown = false;
        try {
            $body = ['operation' => $operation->name()];
            foreach ($operation->calculate($call, $hours, $holidays) as $key => $value) {
                $body[$key] = $value instanceof LocalDate ? self::day($value, $hours, $holidays, $now) : $value;
                $unknown = $unknown || (is_array($body[$key]) && ! array_key_exists('working_day', $body[$key]));
            }
        } catch (Rejection $rejection) {
            return ToolOutcome::error($rejection->getMessage());
        } catch (HolidaysNotCovered) {
            return ToolOutcome::error('Svátky pro některý rok z toho počítání nemám, takže nevím, které dny jsou pracovní. Neodhaduj, řekni, že to teď nespočítáš.');
        }

        return SourcedResult::of(self::NAME, $body + ($unknown ? ['holidays_note' => self::HOLIDAYS_NOTE] : []) + ['use' => self::USE]);
    }

    /**
     * Den pro model ve tvaru kontextu tahu ({@see TurnClock::day()}: datum, den v týdnu česky, týden) a k tomu, jestli je
     * pracovní den, víkend nebo svátek (a který).
     *
     * @return array{date: string, weekday: string, week: string, weekend: bool, working_day?: bool, holiday?: string|null}
     */
    private static function day(LocalDate $date, WorkingHours $hours, DatabaseHolidayCalendar $holidays, CarbonImmutable $now): array
    {
        $at = CarbonImmutable::parse((string) $date, $now->getTimezone());

        $day = [
            'date' => (string) $date,
            'weekday' => TurnClock::weekday($at),
            'week' => TurnClock::weekLabel($now, $at) ?? 'týden č. '.$at->isoWeek,
            'weekend' => $date->dayOfWeek() >= 6,
        ];

        try {
            return $day + ['working_day' => WorkingDays::is($hours, $date, $holidays), 'holiday' => $holidays->name($date)];
        } catch (HolidaysNotCovered) {
            // Datum a den v týdnu platí v každém roce, svátky jen tam, kam tabulka sahá (S2 review #1900).
            return $day;
        }
    }
}
