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
 * Čtecí nástroj subjektu `open_jobs()` (#345 G5, část 4c; zakladatel 4. 11. 2026: „Nástroje
 * open_jobs + job_status“): aktuální otevřené zakázky zákazníka tahu ({@see CustomerJobs}). Kontext
 * tahu je nenese, model je zná jen odsud (zakladatel 4. 11. 2026: „Zakázky jen nástrojem“). Podle
 * nich posoudí, ke které zakázce žádost patří (G5), a jejich `id` pošle `job_status`
 * a `hold_appointment`.
 *
 * Zákazník je vždy zákazník místnosti tahu, nikdy argument modelu; nástroj žádný argument nemá.
 * Čte pod RLS firmy tahu, místnost bez člověka dá prázdný seznam. Třída rizika je čtení (značka
 * `Free` na nástroji, ne akce). Režimy jen zákazník a telefon (zakladatel: „Jen customer a phone“).
 */
final readonly class OpenJobsTool implements Free, TurnTool
{
    public const string NAME = 'open_jobs';

    private const string DESCRIPTION = 'Otevřené zakázky zákazníka z místnosti (id, title, status). Zakázky zákazníka znáš jen odsud: '
        .'přečti je, než posoudíš, ke které zakázce žádost patří, a než pošleš job_id jinému nástroji.';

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
