<?php

namespace App\Domain\Assistant\Tools\OpenJobs;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj subjektu `list_open_jobs()` (#345 G5, část 4c): aktuální otevřené
 * zakázky zákazníka tahu ({@see CustomerJobs}). Od #1197 je kontext tahu nese taky, se zápisem
 * poptávky, ale jen ve stavu ze začátku tahu (ADR 0041, upřesnění #1197; dřív „Zakázky jen
 * nástrojem“, 4. 11. 2026). Podle nich model posoudí, ke které zakázce žádost patří (G5), a jejich
 * `id` pošle `get_job_details` a `hold_appointment`.
 *
 * Zákazník je vždy zákazník místnosti tahu, nikdy argument modelu; nástroj žádný argument nemá.
 * Čte pod RLS firmy tahu, místnost bez člověka dá prázdný seznam. Třída rizika je čtení (značka
 * `Free` na nástroji, ne akce). Režimy jen zákazník a telefon (zakladatel: „Jen customer a phone“).
 */
final readonly class OpenJobsTool implements Free, TurnTool
{
    public const string NAME = 'list_open_jobs';

    private const string DESCRIPTION = 'Aktuální otevřené zakázky zákazníka z místnosti (id, title, status, has_address). Kontext tahu je '
        .'nese taky (open_jobs), ale ve stavu ze začátku tahu; zavolej tenhle nástroj, když potřebuješ stav po změně v tomto tahu.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $jobs = CompanyContext::run($run->turn->companyId, fn () => app(CustomerJobs::class)->open(RoomCustomer::of($run->turn->subjectId)));

        return SourcedResult::of(self::NAME, $jobs);
    }
}
