<?php

namespace App\Domain\Assistant\Tools\ListCalendarEntries;

use App\Domain\Assistant\Tools\CancelsCalendarEntries;
use App\Domain\Assistant\Tools\ReadsCalendarEntries;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Closure;

/**
 * Obsazení a nepřítomnosti řemeslníka ve výsledku rozvrhu dne, týdne a měsíce (#1692): z téhož zdroje jako výpis
 * ({@see ListCalendarEntriesTool::entriesIn()}), aby Bára odpověděla na „co mám ve čtvrtek?“ jedním voláním. Jen pro
 * model, bloky rozvrhu pro aplikaci je nenesou. Čtečku si bere jen nástroj se značkou {@see ReadsCalendarEntries} (typem,
 * odebrání značky neprojde phpstanem); že ho nemá zákaznický ani telefonní režim, hlídá `CalendarEntriesToolsTest`.
 * Za běhu se rozhoduje jen to, co tah se záznamy smí: `cancellable` jen tah s nástrojem {@see CancelsCalendarEntries}
 * ({@see TurnTools::forTurn()}, i s podmíněnou nabídkou; Hlídač záznamy nezruší, a tak pokyn ke zrušení nemá, #1701).
 */
final class ScheduleEntries
{
    /** Věta do popisů nástrojů rozvrhu. */
    public const string DESCRIPTION = 'Obsazení a nepřítomnosti řemeslníka jsou ve výsledku v `entries` (s id), pokud je tvůj tah smí číst; zvlášť je číst nemusíš. '
        .'Když se řemeslník ptá, co v kalendáři je, zavolej rozvrh vždy znovu, i když ho už z dřívějška máš: záznam mohl mezitím přibýt. Id z dřívějšího rozvrhu nebo výpisu stačí jen ke zrušení.';

    /** Kam pro zbytek po ořezu, když tah výpis záznamů nemá (Hlídač má rozvrh dne). */
    private const string REST_BY_DAYS = 'Zbytek přečti v rozvrhu jednotlivých dnů.';

    /**
     * Čtečka pro {@see TradesmanCalendar::schedule()} nástroje `$by`: z člena a dnů složí část výsledku
     * pro model (`entries`, `entries_total`, případně `note`), nebo nic, když firma člena nemá.
     *
     * @return Closure(string, TimeRange, Timezone): array<string, mixed>
     */
    public static function reader(ReadsCalendarEntries $by, ToolRun $run): Closure
    {
        return function (string $member, TimeRange $days, Timezone $timezone) use ($by, $run): array {
            $tools = CompanyContext::run($run->turn->companyId, fn () => app(TurnTools::class)->forTurn($run->turn));
            $entries = ListCalendarEntriesTool::entriesIn($by, $run, $member, $days, $timezone);
            if ($entries === null) {
                return [];
            }
            $listed = self::has($tools, CancelsCalendarEntries::class) ? $entries : array_map(fn (array $entry) => array_diff_key($entry, ['cancellable' => true]), $entries);
            // Věta o ořezu jmenuje výpis, jen když ho tah má; jinak pošle do rozvrhu po dnech.
            $rest = self::has($tools, ListCalendarEntriesTool::class) ? 'Zbytek přečti přes '.ListCalendarEntriesTool::NAME.' s užšími dny od–do.' : self::REST_BY_DAYS;

            return ['entries_total' => count($entries), ...ListCalendarEntriesTool::capped(ScheduleSlots::withWeekday($listed, 'starts_at'), $rest)];
        };
    }

    /**
     * Má tah mezi nástroji nějaký typu `$type`?
     *
     * @param  list<TurnTool>  $tools
     * @param  class-string  $type
     */
    private static function has(array $tools, string $type): bool
    {
        return array_any($tools, fn (TurnTool $tool) => $tool instanceof $type);
    }
}
