<?php

namespace App\Domain\Assistant\Tools\RefuseContact;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `refuse_contact(refused)` (#1038, zakladatel 12. 11. 2026: „Už v pilotu“). Zákazník řekl, že od Báry
 * nechce zprávy (`true`), nebo výslovně, že mu zase psát smí (`false`); žádost pozná model, kód text nečte (ADR 0041).
 * Zákaz zapíše akce {@see SetContactRefusal} k člověku místnosti tahu, nikdy k člověku z argumentu modelu, a změnu
 * stavu ukáže řemeslníkovi krok „udělal“ v deníku s místností a původem ({@see RefusalStep}). Odeslání pak hlídá hranice odchozích zpráv (`CustomerStop`):
 * Bára zákazníkovi sama nepíše žádným kanálem, odpoví mu, když napíše nebo zavolá sám (zakladatel: „Bára odpoví,
 * zákaz trvá“), a řemeslník mu psát smí. Jen v režimech strany zákazníka: zákaz je přání zákazníka o něm samém.
 */
final readonly class RefuseContactTool implements TurnTool
{
    public const string NAME = 'refuse_contact';

    public const string NO_CUSTOMER = 'V místnosti není žádný zákazník, ke kterému by šlo zákaz zapsat. Nic se nezapsalo.';

    public const string REFUSED = 'Zapsáno: zákazníkovi už sama nenapíšeš v žádném kanálu, dokud ti to výslovně nedovolí. Když napíše nebo zavolá sám, odpovíš mu. '
        .'Řekni mu krátce, že rozumíš, a neslibuj, že se mu ozveš ty; ozvat se mu může řemeslník.';

    public const string RESUMED = 'Zapsáno: zákazníkovi zase smíš psát.';

    private const string DESCRIPTION = 'Zapíše, že zákazník nechce, abys mu psala nebo psal (refused true), nebo že ti to výslovně zase dovolil (refused false). '
        .'Zákaz platí pro všechny kanály, dokud ho zákazník sám nezruší; odpovídat mu na to, co napíše sám, můžeš dál. Volej jen na jeho vlastní žádost o něm samém.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"refused":{"type":"boolean","description":"true = zákazník nechce, abys mu psal(a); false = výslovně řekl, že mu zase psát můžeš."}'
        .'},"required":["refused"]}';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return SetContactRefusal::class;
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
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $customerId = CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($run->turn->subjectId));
        if ($customerId === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $refused = ($call->input['refused'] ?? null) === true;
        $result = app(Actions::class)->run($run->actor(), new SetContactRefusal($customerId, $refused), $run->idempotencyKey);
        app(RefusalStep::class)->record($run, $refused, $result);

        return ToolOutcome::fromAction($result, $result->ok() ? ($refused ? self::REFUSED : self::RESUMED) : "Nic se nezapsalo: {$result->reason}");
    }
}
