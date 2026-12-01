<?php

namespace App\Domain\Assistant\Tools\ListCalendarEntries;

use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Closure;

/**
 * Obsazení a nepřítomnosti řemeslníka ve výsledku rozvrhu dne, týdne a měsíce (#1692): z téhož zdroje jako výpis
 * ({@see ListCalendarEntriesTool::entriesIn()}), aby Bára odpověděla na „co mám ve čtvrtek?“ jedním voláním. Jen pro
 * model, bloky rozvrhu pro aplikaci je nenesou. Záznamy dostane jen režim, který je smí číst výpisem; kdo výpis
 * nemá (Hlídač), nedostane z kalendáře nic navíc oproti dosavadnímu rozvrhu.
 */
final class ScheduleEntries
{
    /** Věta do popisů nástrojů rozvrhu. */
    public const string DESCRIPTION = 'Obsazení a nepřítomnosti řemeslníka jsou ve výsledku v `entries` (s id), pokud je tvůj tah smí číst; zvlášť je číst nemusíš. '
        .'Když se řemeslník ptá, co v kalendáři je, zavolej rozvrh vždy znovu, i když ho už z dřívějška máš: záznam mohl mezitím přibýt. Id z dřívějšího rozvrhu nebo výpisu stačí jen ke zrušení.';

    /**
     * Čtečka pro {@see TradesmanCalendar::schedule()}: z člena a dnů složí část výsledku
     * pro model (`entries`, `entries_total`, případně `note`), nebo nic.
     *
     * @return Closure(string, TimeRange, Timezone): array<string, mixed>
     */
    public static function reader(ToolRun $run): Closure
    {
        return function (string $member, TimeRange $days, Timezone $timezone) use ($run): array {
            $entries = self::mayRead($run) ? ListCalendarEntriesTool::entriesIn($run, $member, $days, $timezone) : null;

            return $entries === null ? [] : ['entries_total' => count($entries), ...ListCalendarEntriesTool::capped(ScheduleSlots::withWeekday($entries, 'starts_at'), 'Zbytek přečti přes '.ListCalendarEntriesTool::NAME.' s užšími dny od–do.')];
        };
    }

    /**
     * Smí režim tahu záznamy číst: má výpis záznamů. `forMode()` nezná podmíněnou nabídku nástrojů ({@see ConditionalOffer});
     * výpis ji dnes nemá, takže to nemá dopad. Totéž hlídá věta o ořezu, která výpis jmenuje.
     */
    private static function mayRead(ToolRun $run): bool
    {
        return array_filter(app(TurnTools::class)->forMode($run->turn->mode), fn (TurnTool $tool) => $tool->name() === ListCalendarEntriesTool::NAME) !== [];
    }
}
