<?php

namespace App\Domain\Assistant\Tools\CancelCalendarEntry;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CancelsCalendarEntries;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Calendar\Actions\CancelCalendarEntry;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Zrušení obsazení nebo nepřítomnosti zapsané větou (#1478, „doktor odpadl“). Který záznam, určuje model podle id z
 * {@see ListCalendarEntriesTool} nebo z výsledku zápisu (paměť nástrojů, #1666), nástroj nic nehádá a id vždy ověří
 * v databázi. Oprava času je zrušení a nový zápis přes `record_busy_time` nebo `record_absence`, žádná třetí cesta. Zapisuje se rovnou bez karty (rozhodnutí orchestrátora, ne zakladatele).
 */
final readonly class CancelCalendarEntryTool implements CancelsCalendarEntries
{
    public const string NAME = 'cancel_calendar_entry';

    private const string DESCRIPTION = 'Zruší obsazení nebo nepřítomnost, které řemeslník řekl větou (odpadl doktor, spletl se v dni). '
        .'entry_id je id záznamu z list_calendar_entries, z `entries` ve výsledku rozvrhu nebo z výsledku record_busy_time či record_absence; když není jasné, který záznam řemeslník myslí, nezapisuj a zeptej se. '
        .'Když řemeslník řekne, že je už zpátky nebo že nepřítomnost končí dřív, najdi ji přes list_calendar_entries a zruš ji tímhle nástrojem; nepřítomnost se ukončuje zrušením. '
        .'Změna času je zrušení starého záznamu a nový zápis přes record_busy_time nebo record_absence. '
        .'Záznam z vnějšího kalendáře se tu neruší. Po zrušení řekni, co jsi zrušila.';

    public const string UNKNOWN = 'Takový záznam v kalendáři řemeslníka není (možná už je zrušený). Id z dřívějška mohlo přestat platit: přečti záznamy znovu přes list_calendar_entries.';

    public const string EXTERNAL = 'Tohle obsazení je z vnějšího kalendáře a tady se neruší. Řekni řemeslníkovi, ať ho změní nebo smaže v kalendáři, odkud pochází.';

    public function __construct(private Actions $actions, private CollidingMoves $moves) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'entry_id' => ['type' => 'string', 'description' => 'ID záznamu z list_calendar_entries, z rozvrhu nebo z výsledku zápisu.'],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return CancelCalendarEntry::class;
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
        $id = is_string($call->input['entry_id'] ?? null) ? strtolower(trim($call->input['entry_id'])) : '';
        if (! Str::isUuid($id)) {
            return ToolOutcome::error(self::UNKNOWN);
        }
        $key = InvocationKeys::fromMessage('cancel_entry', $run->turn->lastInput(), $id);
        try {
            $result = $this->actions->run($run->actor(), new CancelCalendarEntry(TradesmanCalendar::worker($run), $id), $key);
        } catch (Rejection $rejection) {
            return ToolOutcome::error('Nic se nezrušilo. '.$rejection->getMessage());
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, 'Nic se nezrušilo. '.(string) $result->reason);
        }

        $outcome = ToolOutcome::fromAction($result, match ($result->data['outcome'] ?? null) {
            CalendarEntryKind::CANCELLED => 'Záznam je zrušený a ten čas už neblokuje. Řekni řemeslníkovi, co jsi zrušila, ale neslibuj, že se čas zákazníkům nabízí: '
                .'blokovat ho mohou ještě jiné záznamy, pracovní doba nebo termíny. '
                .'Pokud měl čas změnit, zapiš nový přes '.RecordBusyTimeTool::NAME.' nebo '.RecordAbsenceTool::NAME.'.'
                .$this->stillBlocking($run, $id, $result->data),
            CalendarEntryKind::ALREADY_CANCELLED => 'Záznam už byl zrušený, nic se nezměnilo. Zbytek kalendáře si případně přečti znovu přes '.ListCalendarEntriesTool::NAME.'.',
            CalendarEntryKind::EXTERNAL => self::EXTERNAL,
            default => self::UNKNOWN,
        });

        return ($result->data['outcome'] ?? null) === CalendarEntryKind::CANCELLED ? $this->moves->cancelled($call, $run, $outcome, $id, TradesmanCalendar::timezone($run)) : $outcome;
    }

    /**
     * Další záznamy, které v rozsahu zrušeného záznamu zůstávají (#313 dovoluje překrývající se záznamy): model je dostane, ať
     * řemeslníkovi řekne pravdu. Prázdné, když žádný není.
     *
     * @param  array<string, mixed>  $data
     */
    private function stillBlocking(ToolRun $run, string $cancelledId, array $data): string
    {
        $unix = fn (string $key): int => is_int($data[$key] ?? null) ? $data[$key] : 0;
        $timezone = TradesmanCalendar::timezone($run);
        $others = ListCalendarEntriesTool::entriesIn(
            $this, $run, TradesmanCalendar::worker($run), new TimeRange(CarbonImmutable::createFromTimestampUTC($unix('starts_unix')), CarbonImmutable::createFromTimestampUTC($unix('ends_unix'))), $timezone,
        );
        $others = array_values(array_filter($others ?? [], fn (array $entry) => $entry['id'] !== $cancelledId));
        if ($others === []) {
            return '';
        }

        return ' V tom rozsahu zůstávají tyto další záznamy, každý zabírá jen svůj vlastní čas (od–do), ne celý zrušený rozsah; řekni to řemeslníkovi přesně takhle: '
            .json_encode(array_slice($others, 0, ListCalendarEntriesTool::MAX_LISTED), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
