<?php

namespace App\Domain\Assistant\Decisions\Propose;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Navrhni: nástroj se neprovede, z volání vznikne schválení s odloženým příkazem, které čeká na
 * řemeslníka (návrh §2.4). Návrh nese klíč volání, takže obnovený tah druhý návrh nezaloží ani ho
 * znovu neskládá; podpis zařízení určí příkaz sám. Model dostane, že nic neprovedl a návrh čeká,
 * nebo od nástroje, proč návrh nevznikl ({@see TurnTool::defer()}).
 */
final readonly class ProposeDecision implements GateDecision
{
    public const string NAME = 'propose';

    public const string PENDING = 'Návrh čeká na řemeslníka, bez jeho souhlasu se nic neprovedlo. Řekni to a pokračuj.';

    private const string FAILED = 'Návrh nešel založit';

    public function __construct(
        private TurnTools $tools,
        private Proposals $proposals,
        private Actions $actions,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, self::PENDING, self::FAILED);
        }
        $deferral = $this->tools->get($call->name)->defer($call, $run);

        if ($deferral === null) {
            return ToolOutcome::error("Nástroj {$call->name} jde jen provést, navrhnout řemeslníkovi ho neumíš. Pokračuj bez něj.");
        }
        if ($deferral instanceof ToolOutcome) {
            return $deferral;
        }
        $payload = ['text' => $deferral->summary, 'command' => ['type' => $deferral->command->name, 'input' => $deferral->command->input]];
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, ApprovalType::NAME, $deferral->subject, $payload));

        return ToolOutcome::ofProposal($result, self::PENDING, self::FAILED);
    }

    /**
     * Návrh skládá nástroj ({@see TurnTool::defer()}), u odpovědi zákazníkovi i s kontrolou tvrzení
     * (#630): neúspěšný návrh spotřebuje pokus nástroje jako provedení a karta s odpovědí se do stropu
     * volání nepočítá, stejně jako odeslaná odpověď. U ostatních nástrojů nic nemění: strop počítá
     * každé jejich volání a pokusy hlídá jen nástroj na odpověď.
     */
    public function runsTool(): bool
    {
        return true;
    }
}
