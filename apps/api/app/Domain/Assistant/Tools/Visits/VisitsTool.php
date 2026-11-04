<?php

namespace App\Domain\Assistant\Tools\Visits;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\Visits\VisitsBlock;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Čtecí nástroj `visits(name, person_id)` (#219, „Kdy jsem byl u Malého?“): domluvené termíny
 * řemeslníka u zákazníka, které už proběhly, od nejnovějšího, jako blok návštěv. Zákazníka najde
 * podle jména ({@see PersonSearch}); když se jménem shoduje víc lidí, vrátí je modelu a ten se
 * zeptá, kterého řemeslník myslí, a pošle jeho `person_id`. Kalendář je vždy uživatele, za kterého
 * parťák jedná. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class VisitsTool implements Free, TurnTool
{
    public const string NAME = 'visits';

    /** Kolik lidí se stejným jménem model dostane na výběr a kolik návštěv nejvýš (moje volba, implementace). */
    public const int LIMIT = 5;

    public const int VISITS = 20;

    private const string DESCRIPTION = 'Kdy byl řemeslník u zákazníka: jeho domluvené termíny u něj, které už proběhly, od nejnovějšího. '
        .'Řemeslník je uvidí jako blok návštěv. Pošli jméno zákazníka v 1. pádě (Malý, ne Malého). '
        .'Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí, a pak pošli jeho person_id.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"name":{"type":"string","maxLength":120,"description":"Jméno zákazníka v 1. pádě."},'
            .'"person_id":{"type":"string","description":"ID zákazníka z předchozího výsledku, když se jménem shodovalo víc lidí."}},"required":["name"]}');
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
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            $people = $this->people($call);

            if ($people === []) {
                return new ToolOutcome('Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, jak se zákazník jmenuje.');
            }
            if (count($people) > 1) {
                return SourcedResult::of(self::NAME, ['candidates' => array_map(fn (Person $person) => ['person_id' => $person->id, 'name' => $person->display_name], $people)]);
            }
            $timezone = TradesmanCalendar::timezone($run);
            $slots = [
                'customer' => (string) $people[0]->display_name,
                'visits' => app(WorkerSchedule::class)->visits(TradesmanCalendar::worker($run), $people[0]->id, CarbonImmutable::now(), $timezone, self::VISITS),
            ];

            return SourcedResult::of(self::NAME, $slots, new Block(VisitsBlock::NAME, $slots));
        });
    }

    /** @return list<Person> zákazník podle `person_id`, jinak lidé podle jména */
    private function people(ToolCall $call): array
    {
        $id = $call->input['person_id'] ?? null;

        if (is_string($id) && $id !== '') {
            $person = Str::isUuid($id) ? Person::query()->find($id) : null;

            return $person === null ? [] : [$person];
        }

        return app(PersonSearch::class)->byName(is_string($call->input['name'] ?? null) ? $call->input['name'] : '', self::LIMIT);
    }
}
