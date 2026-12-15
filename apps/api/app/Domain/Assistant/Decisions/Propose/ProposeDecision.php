<?php

namespace App\Domain\Assistant\Decisions\Propose;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Navrhni: nástroj se neprovede, z volání vznikne schválení s odloženým příkazem, které čeká na
 * řemeslníka (návrh §2.4). Návrh nese klíč volání, takže obnovený tah druhý návrh nezaloží ani ho
 * znovu neskládá; podpis zařízení určí příkaz sám. Model dostane, že nic neprovedl a návrh čeká,
 * nebo od nástroje, proč návrh nevznikl ({@see TurnTool::defer()}). Nástroj s {@see ShowsCardInResult} dostane
 * k tomu text karty, kterou volání založilo, i v obnoveném tahu (#1685). Karta, jejíž druh to dovolí, nahradí starší
 * čekající kartu pro totéž ({@see SupersedingApproval}, #1990); model to nedostane jinak než čekající kartu.
 */
final readonly class ProposeDecision implements GateDecision
{
    public const string NAME = 'propose';

    public const string PENDING = 'Návrh čeká na řemeslníka, bez jeho souhlasu se nic neprovedlo. Řekni to a pokračuj.';

    private const string FAILED = 'Návrh nešel založit';

    /**
     * Výsledek založení karty, která čeká na řemeslníka: `$pending` s id karty (tu připojí jádro tahu, #1714), nebo chyba
     * „`$failed`: důvod“. Jediné místo, kde z volání nástroje vzniká čekající karta.
     */
    public static function raised(Result $result, string $failed, string $pending = self::PENDING): ToolOutcome
    {
        return ToolOutcome::ofProposal($result, $pending, $failed)->waitingCard();
    }

    public function __construct(
        private TurnTools $tools,
        private SupersedingApproval $cards,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $tool = $this->tools->get($call->name);
        $raised = $this->cards->raised($run->actor(), $run->idempotencyKey);
        if ($raised !== null) {
            return self::said($tool, self::raised($raised, self::FAILED), $run);
        }
        $deferral = $tool->defer($call, $run);

        if ($deferral === null) {
            return ToolOutcome::error("Nástroj {$call->name} jde jen provést, navrhnout řemeslníkovi ho neumíš. Pokračuj bez něj.");
        }
        if ($deferral instanceof ToolOutcome) {
            return $deferral;
        }
        $result = $this->cards->raise($run->actor(), $run->approval($call, $deferral));
        if ($result->rejectionCode('') === 'already_decided') {
            return ToolOutcome::error(CommandCards::DECIDED_MEANWHILE);
        }

        return self::said($tool, self::raised($result, self::FAILED), $run);
    }

    /** Výsledek s textem karty u nástroje, který ho chce; ostatní beze změny. */
    private static function said(TurnTool $tool, ToolOutcome $outcome, ToolRun $run): ToolOutcome
    {
        return $tool instanceof ShowsCardInResult ? CardInResult::raised($outcome, $run->turn->companyId) : $outcome;
    }

    /**
     * Návrh skládá nástroj ({@see TurnTool::defer()}), u odpovědi zákazníkovi i s kontrolou tvrzení
     * (#630): neúspěšný návrh spotřebuje pokus nástroje jako provedení a karta s odpovědí se do rady k počtu
     * volání (`TurnMode::toolCallAdvice()`) nepočítá, stejně jako odeslaná odpověď. U ostatních nástrojů nic
     * nemění: rada počítá každé jejich volání a pokusy hlídá jen nástroj na odpověď.
     */
    public function runsTool(): bool
    {
        return true;
    }
}
