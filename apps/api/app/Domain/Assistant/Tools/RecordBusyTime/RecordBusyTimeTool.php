<?php

namespace App\Domain\Assistant\Tools\RecordBusyTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\Actions\RecordBusyTime;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Obsazeno z věty řemeslníka (#313, „V pátek mám doktora“): čas se zapíše jako obsazeno jeho členství
 * a Bára ho zákazníkům nenabízí. Datum a čas určil model, nástroj ověří jen tvar a pořadí a převede je
 * v pásmu firmy. Důvod nástroj nezná a nikam se nezapisuje: zákazník vidí jen obsazený čas. Zapisuje se
 * rovnou bez karty (rozhodnutí orchestrátora, ne zakladatele): je to čas řemeslníka a nic se neposílá
 * ven. Zrušení a oprava obsazení větou tu zatím nejsou, patří do #1478. Domluvené termíny v tom čase se nepřesouvají, nástroj je vrátí modelu.
 */
final readonly class RecordBusyTimeTool implements TurnTool
{
    public const string NAME = 'record_busy_time';

    private const string DESCRIPTION = 'Zapíše čas, který řemeslník řekl jako obsazený (např. „v pátek mám doktora“), aby ho Bára zákazníkům nenabízela. '
        .'Jeden den na jedno volání: den, a buď celý den, nebo čas od–do (HH:MM v pásmu firmy). Víc dní zapiš více voláními. '
        .'Důvod (doktor, rodina) nikam nepatří a nikdo ho neuvidí, ptát se na něj nemusíš. Když věta neřekne den nebo čas od–do a ne celý den, nejdřív se zeptej jen na to. '
        .'Dlouhá nepřítomnost (dovolená, nemoc) není obsazeno. Nic se nepřesouvá ani neruší: když výsledek ukáže domluvené termíny v tom čase, řekni to řemeslníkovi. '
        .'Po zápisu řekni, co jsi zapsala.';

    public const string INVALID_TIMES = 'Čas obsazení se nezapsal. Pošli buď all_day true a časy null, nebo all_day false a from_time před to_time (HH:MM, konec dne je 24:00). Čas přes půlnoc zapiš dvěma voláními.';

    public function __construct(private Actions $actions, private WorkerSchedule $schedule) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'date' => ['type' => 'string', 'description' => 'Den ve tvaru RRRR-MM-DD.'],
            'all_day' => ['type' => 'boolean', 'description' => 'True, když je řemeslník obsazený celý den. Pak jsou from_time a to_time null.'],
            'from_time' => ['type' => ['string', 'null'], 'description' => 'Začátek HH:MM v pásmu firmy, jen když all_day je false.'],
            'to_time' => ['type' => ['string', 'null'], 'description' => 'Konec HH:MM v pásmu firmy po začátku (24:00 je konec dne), jen když all_day je false.'],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return RecordBusyTime::class;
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
        $date = InputDays::date($call, 'date');
        if ($date === null) {
            return ToolOutcome::error(InputDays::INVALID_DATE);
        }
        $timezone = TradesmanCalendar::timezone($run);
        $during = self::during($call->input, $date, $timezone);
        if ($during === null) {
            return ToolOutcome::error(self::INVALID_TIMES);
        }
        $worker = TradesmanCalendar::worker($run);
        $key = InvocationKeys::fromMessage('busy_time', $run->turn->lastInput(), (string) $date, (string) $during->start->timestamp, (string) $during->end->timestamp);
        try {
            $result = $this->actions->run($run->actor(), new RecordBusyTime($worker, $during), $key);
        } catch (Rejection $rejection) {
            return ToolOutcome::error('Obsazený čas se nezapsal. '.$rejection->getMessage());
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, 'Obsazený čas se nezapsal. '.(string) $result->reason);
        }

        return ToolOutcome::fromAction($result, $this->text($run, $worker, $during, $timezone, $result->replayed));
    }

    /**
     * Čas z vstupu: celý den, nebo od–do v pásmu firmy. `null`, když tvar nebo pořadí nesedí.
     *
     * @param  array<string, mixed>  $input
     */
    private static function during(array $input, LocalDate $date, Timezone $timezone): ?TimeRange
    {
        if (($input['all_day'] ?? null) === true) {
            return ($input['from_time'] ?? null) === null && ($input['to_time'] ?? null) === null ? $timezone->days($date, $date) : null;
        }
        try {
            $from = LocalTime::fromString(is_string($input['from_time'] ?? null) ? $input['from_time'] : '');
            $to = LocalTime::fromString(is_string($input['to_time'] ?? null) ? $input['to_time'] : '');
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($from->secondsSinceMidnight() >= $to->secondsSinceMidnight() || $from->secondsSinceMidnight() >= 24 * 3600) {
            return null;
        }
        $day = $timezone->day($date);

        // Při nejednoznačném místním čase (podzimní dvojí hodina) se blokuje delší úsek, ať Bára nenabídne čas, kdy
        // řemeslník nemůže: začátek je první výskyt, konec druhý (rozhodnutí orchestrátora, ne zakladatele).
        try {
            return new TimeRange($day->occurrences($from)[0], $day->endOccurrences($to)[1]);
        } catch (InvalidArgumentException) {
            // Oba časy v neexistující hodině jarní změny splynou do jednoho okamžiku: úsek nemá délku.
            return null;
        }
    }

    private function text(ToolRun $run, string $worker, TimeRange $during, Timezone $timezone, bool $replayed): string
    {
        $text = ($replayed ? 'Obsazený čas už je zapsaný, nic nového se nezapsalo. ' : 'Obsazený čas je zapsaný. ')
            .'Zákazníkům se nenabízí a nikdo neuvidí důvod. Řekni řemeslníkovi, co přesně jsi zapsala.';
        $colliding = CompanyContext::run($run->turn->companyId, fn () => $this->schedule->between($worker, $during, $timezone));
        if ($colliding === []) {
            return $text;
        }

        return $text.' Pozor, v tom čase už jsou tyto termíny (nic jsem nepřesunula ani nezrušila), řekni to řemeslníkovi, ať se rozhodne: '
            .json_encode(ScheduleSlots::forModel($colliding), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
