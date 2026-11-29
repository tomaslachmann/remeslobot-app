<?php

namespace App\Domain\Assistant\Tools\ForgetMemory;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Memories\HeldMemoryAddress;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `forget_memory(address)` (#905, návrh vybavování v #285): „tohle zapomeň“.
 * Bára ukáže adresou na věc, kterou si pamatuje, a opravdu ji zapomene ({@see ForgetMemory}):
 * příště ji neví. Kterou paměť řemeslník myslí, pozná Bára z rozhovoru; kód text nečte.
 *
 * Jen v rozhovoru s řemeslníkem (zakladatel 9. 11. 2026: „K vybavování v #285“) a jen to, co
 * před ním drží ({@see HeldMemoryAddress}): zvyky kolegy nevidí, takže je ani nezapomene.
 * Zákazník a telefon žádný nástroj paměti nemají.
 *
 * Zapomenutá věc nesmí zůstat ani v paměti nástrojů ({@see ToolMemoryErasure}, #1663): vstup `remember` nebo výsledek
 * hledání ji mohou nést, a text se nečte, proto se po zapomenutí smaže paměť nástrojů celé firmy a Bára si věci
 * dohledá znovu. Maže se při každém volání, které brána pustila, i když zapomínanou paměť Bára nedrží nebo akce
 * odmítne, a před akcí: smazání je opakovatelné, obnovené volání ho zopakuje a „zapomeň“ znovu po natrvalo
 * selhaném mazání ho dohoní. Selhání smazání tah nepolkne, ať kopie nezůstane potichu.
 *
 * Výsledek paměť neopakuje. Obnovené volání vezme původní výsledek dřív, než paměť hledá: po
 * zapomenutí už ji Bára nedrží a adresa by nic nenašla.
 */
final readonly class ForgetMemoryTool implements TurnTool
{
    public const string NAME = 'forget_memory';

    public const string FORGOTTEN = 'Zapomenuto, už to nevíš.';

    public const string NOTHING_FORGOTTEN = HeldMemoryAddress::NOT_HELD.' Nic se nezapomnělo.';

    private const string DESCRIPTION = 'Zapomeneš věc, kterou si pamatuješ, když to řemeslník chce. Ukážeš na ni adresou z jejího řádku.';

    private const string INPUT_SCHEMA = '{"type":"object","properties":{"address":{"type":"string","maxLength":120,"description":"Adresa paměti tak, jak byla u jejího řádku (memories/id)."}},"required":["address"]}';

    public function __construct(private HeldMemoryAddress $held, private ToolMemoryErasure $toolMemory) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::INPUT_SCHEMA);
    }

    public function riskType(): string
    {
        return ForgetMemory::class;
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
        // Při každém volání, které brána pustila (rozhodnutí orchestrátora, review #1677 L3): paměť nástrojů je kopie na pár
        // dní, zbytečné smazání nic nestojí a jen tak se dohoní „mazání minule natrvalo selhalo a řemeslník říká zapomeň znovu“,
        // kdy už zapomínanou paměť Bára nedrží. Je to první krok, takže ho obnovené volání zopakuje taky.
        $this->toolMemory->company($run->turn->companyId);
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), ForgetMemory::class, $run->idempotencyKey);
        if ($earlier !== null) {
            return self::outcome($earlier);
        }
        $address = is_string($call->input['address'] ?? null) ? $call->input['address'] : '';
        $memoryId = CompanyContext::run($run->turn->companyId, fn (): ?string => $this->held->id($address, $run->actor()));
        if ($memoryId === null) {
            return ToolOutcome::error(self::NOTHING_FORGOTTEN);
        }

        return self::outcome($actions->run($run->actor(), new ForgetMemory($memoryId), $run->idempotencyKey));
    }

    private static function outcome(Result $result): ToolOutcome
    {
        return ToolOutcome::fromAction($result, $result->ok() ? self::FORGOTTEN : "Nic se nezapomnělo: {$result->reason}");
    }
}
