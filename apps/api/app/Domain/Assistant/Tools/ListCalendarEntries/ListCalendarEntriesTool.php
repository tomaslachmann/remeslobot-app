<?php

namespace App\Domain\Assistant\Tools\ListCalendarEntries;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Čtení obsazení a nepřítomností řemeslníka s id (#1478), aby Bára věděla, který záznam řemeslník myslí, když ho
 * chce zrušit nebo změnit. Ukazuje jen záznamy člena, který mluví; záznam z vnějšího kalendáře je vidět, ale
 * `cancellable` je false. Důvod záznamy nemají. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class ListCalendarEntriesTool implements Free, TurnTool
{
    public const string NAME = 'list_calendar_entries';

    /** Kolik záznamů nejvýš model dostane; vnější kalendář (#311, #312) jich může přidat stovky (moje volba, implementace). */
    public const int MAX_LISTED = 50;

    private const string DESCRIPTION = 'Obsazení a nepřítomnosti, které má řemeslník v kalendáři (zapsané větou i z vnějšího kalendáře), s id, ve dnech od–do (nejvýš 31 dní). '
        .'Id z dřívějšího výpisu nebo zápisu stačí ke zrušení, kvůli tomu výpis nevolej znovu; na otázku, co v kalendáři je, ho zavolej vždy znovu. Když z věty není jasné, který záznam řemeslník myslí, zeptej se. Termíny se zákazníky tu nejsou, ty ukazují nástroje kalendáře.';

    /**
     * Krátce do popisu nástrojů rozvrhu: co rozvrh nenese (společné pro den, týden i měsíc).
     *
     * TODO(#1692): dočasná věta, zmizí, až rozvrh ponese obsazení a nepřítomnosti sám.
     */
    public const string NOT_IN_SCHEDULE = 'Obsazení a nepřítomnosti řemeslníka v rozvrhu nejsou.';

    /**
     * Věta pro výsledek rozvrhu: obsazení a nepřítomnosti v něm nejsou a kde se čtou (#1666). Čtecí nástroj jmenuje jen
     * tehdy, když ho režim tahu má k dispozici (Hlídač ho nemá), takže model nedostane odkaz na nástroj, který nezná.
     * `forMode()` nezná podmíněnou nabídku nástrojů; dnes to nemá dopad.
     *
     * TODO(#1692): dočasná věta, zmizí, až rozvrh ponese obsazení a nepřítomnosti sám.
     */
    public static function notInScheduleNote(ToolRun $run): string
    {
        $reads = array_filter(app(TurnTools::class)->forMode($run->turn->mode), fn (TurnTool $tool) => $tool->name() === self::NAME) !== [];

        return self::NOT_IN_SCHEDULE.($reads ? ' Čtou se přes '.self::NAME.' pro tytéž dny; co v kalendáři je, neříkej jen z rozvrhu ani ze staršího výpisu.' : '');
    }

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
        $entries = self::entriesIn($run, TradesmanCalendar::worker($run), $timezone->days($input->from, $input->to), $timezone);
        if ($entries === null) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }
        // Model dostane nejvýš strop nejbližších záznamů a vždy celkový počet (stejný vzor jako u kolizí, #314).
        $body = ['from' => (string) $input->from, 'to' => (string) $input->to, 'total' => count($entries), 'entries' => array_slice($entries, 0, self::MAX_LISTED)];

        return SourcedResult::of(self::NAME, count($entries) > self::MAX_LISTED
            ? [...$body, 'note' => 'Záznamů je víc, než se vejde, vidíš prvních '.self::MAX_LISTED.' nejbližších. Zúž dny od–do, ať uvidíš zbytek.']
            : $body);
    }

    /**
     * Záznamy člena `$worker` zasahující do `$during` ze všech druhů, nebo `null`, když firma člena nemá. Sdílí čtení
     * a kontrola po zrušení ({@see CancelCalendarEntryTool}).
     *
     * @return list<array<string, mixed>>|null
     */
    public static function entriesIn(ToolRun $run, string $worker, TimeRange $during, Timezone $timezone): ?array
    {
        return CompanyContext::run($run->turn->companyId, function () use ($worker, $during, $timezone): ?array {
            $member = Membership::activeFor($worker);
            if ($member === null) {
                return null;
            }
            $found = [];
            /** @var iterable<CalendarEntryKind> $kinds */
            $kinds = app()->tagged(CalendarEntryKind::TAG);
            foreach ($kinds as $kind) {
                array_push($found, ...$kind->entries($member->id, $during, $timezone));
            }

            // Spojený seznam jde podle času (stejná jednotka: okamžik začátku), ať ořez stropem nebere jeden druh před druhým.
            usort($found, fn (array $a, array $b) => $a['sort_unix'] <=> $b['sort_unix']);

            return array_map(fn (array $entry) => array_diff_key($entry, ['sort_unix' => true]), $found);
        });
    }
}
