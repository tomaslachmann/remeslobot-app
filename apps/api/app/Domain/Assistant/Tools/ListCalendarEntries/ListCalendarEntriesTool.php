<?php

namespace App\Domain\Assistant\Tools\ListCalendarEntries;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CancelsCalendarEntries;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\ReadsCalendarEntries;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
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
final readonly class ListCalendarEntriesTool implements Free, ReadsCalendarEntries
{
    public const string NAME = 'list_calendar_entries';

    /** Kolik záznamů nejvýš model dostane; vnější kalendář (#311, #312) jich může přidat stovky (moje volba, implementace). */
    public const int MAX_LISTED = 50;

    private const string DESCRIPTION = 'Obsazení a nepřítomnosti, které má řemeslník v kalendáři (zapsané větou i z vnějšího kalendáře), s id, ve dnech od–do (nejvýš 31 dní). '
        .'Id z dřívějšího výpisu, rozvrhu nebo zápisu stačí ke zrušení, kvůli tomu výpis nevolej znovu; na otázku, co v kalendáři je, ho zavolej vždy znovu. Když z věty není jasné, který záznam řemeslník myslí, zeptej se. Termíny se zákazníky tu nejsou, ty ukazují nástroje kalendáře.';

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
        $entries = self::entriesIn($this, $run, TradesmanCalendar::worker($run), $timezone->days($input->from, $input->to), $timezone);
        if ($entries === null) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }

        // Model dostane nejvýš strop nejbližších záznamů a vždy celkový počet (stejný vzor jako u kolizí, #314).
        return SourcedResult::of(self::NAME, ['from' => (string) $input->from, 'to' => (string) $input->to, 'total' => count($entries), ...self::capped($entries)]);
    }

    /**
     * Záznamy, které model dostane: nejvýš {@see self::MAX_LISTED} nejbližších a věta `note`, když se nevešly. Sdílí
     * výpis a rozvrh ({@see ScheduleEntries}).
     *
     * @param  list<array<string, mixed>>  $entries  podle času
     * @param  string  $howToSeeRest  co má model udělat, aby viděl zbytek (výpis zúží dny, rozvrh je nemá a pošle ho do výpisu, nebo bez výpisu do rozvrhu po dnech)
     * @return array{entries: list<array<string, mixed>>, note?: string}
     */
    public static function capped(array $entries, string $howToSeeRest = 'Zúž dny od–do, ať uvidíš zbytek.'): array
    {
        return [
            'entries' => array_slice($entries, 0, self::MAX_LISTED),
            ...(count($entries) > self::MAX_LISTED ? ['note' => 'Záznamů je víc, než se vejde, vidíš prvních '.self::MAX_LISTED.' nejbližších. '.$howToSeeRest] : []),
        ];
    }

    /**
     * Záznamy člena `$worker` zasahující do `$during` ze všech druhů, nebo `null`, když firma člena nemá. Sdílí čtení
     * a kontrola po zrušení ({@see CancelCalendarEntryTool}); volající nástroj `$by` musí nést značku čtení nebo zrušení.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function entriesIn(ReadsCalendarEntries|CancelsCalendarEntries $by, ToolRun $run, string $worker, TimeRange $during, Timezone $timezone): ?array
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
