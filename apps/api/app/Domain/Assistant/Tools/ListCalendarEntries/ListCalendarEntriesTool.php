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
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Internal\CalendarRecords;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Čtení obsazení a nepřítomností řemeslníka s id (#1478), aby Bára věděla, který záznam řemeslník myslí, když ho
 * chce zrušit nebo změnit. Ukazuje jen záznamy člena, který mluví; záznam z vnějšího kalendáře je vidět, ale
 * `cancellable` je false. Důvod záznamy nemají. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class ListCalendarEntriesTool implements Free, TurnTool
{
    public const string NAME = 'list_calendar_entries';

    private const string DESCRIPTION = 'Obsazení a nepřítomnosti, které má řemeslník v kalendáři (zapsané větou i z vnějšího kalendáře), s id, ve dnech od–do (nejvýš 31 dní). '
        .'Zavolej před zrušením nebo změnou záznamu, ať víš, který řemeslník myslí; když to z věty není jasné, zeptej se. Termíny se zákazníky tu nejsou, ty ukazují nástroje kalendáře.';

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
        $worker = TradesmanCalendar::worker($run);
        try {
            $entries = CompanyContext::run($run->turn->companyId, function () use ($worker, $days, $timezone): array {
                $member = CalendarRecords::activeMember($worker);
                $found = [];
                /** @var iterable<CalendarEntryKind> $kinds */
                $kinds = app()->tagged(CalendarEntryKind::TAG);
                foreach ($kinds as $kind) {
                    array_push($found, ...$kind->entries($member->id, $days, $timezone));
                }

                return $found;
            });
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }

        return SourcedResult::of(self::NAME, ['from' => (string) $input->from, 'to' => (string) $input->to, 'entries' => $entries]);
    }
}
