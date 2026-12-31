<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\TypeAuthorization;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Proveď a oznam: řemeslník parťákovi oblast povolil, nástroj se provede a řemeslník dostane
 * zprávu (oznámení), co parťák udělal: text z výsledku nástroje ({@see ToolOutcome::$notice}), jinak shrnutí odloženého
 * volání. Jak hlasitě, rozhodnou dohody o úkonech, které pustila brána ({@see self::about()}).
 * Subjekt zprávy je subjekt odloženého volání, u zprávy z výsledku nástroje a bez odloženého volání subjekt tahu.
 * Pevné hranice, podpis a idempotence dál hlídá `Actions::run` uvnitř nástroje; zprávu zakládá
 * {@see TurnNotice} s klíčem odvozeným z klíče volání. Výsledek, který chce oznámení až po předání režimem
 * (`ToolOutcome::$notice->afterHandOver`), dostane zprávu přiloženou ({@see PendingNotice}) a založí ji
 * jádro tahu, jen když předání neskončilo chybou (#227). Zprávu z výsledku nástroje, která nese zakázku
 * (`ToolOutcome::$notice->jobId`), založí jako kartu poptávky té zakázky (#1794).
 */
final readonly class ExecuteAndNotifyDecision implements GateDecision
{
    public const string NAME = 'execute_and_notify';

    public function __construct(
        private TurnTools $tools,
        private TurnNotice $notice,
        private TypeAuthorization $types,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $tool = $this->tools->get($call->name);
        $outcome = $tool->run($call, $run);

        // Výsledek je karta, která čeká na řemeslníka (odpověď zastavená kontrolou, #2380): karta je jeho zpráva, oznámení by
        // ji ve výsledku přepsalo. Podmínka nepozná nástroj, který něco provedl a navíc založil kartu; takový dnes touhle
        // cestou nejde, jeho oznámení by tu chybělo.
        if ($outcome->isError || ($outcome->proposalId !== null && $outcome->proposalId === $outcome->cards->waitingId)) {
            return $outcome;
        }
        // Oznámení řídí dohodou nástroj sám, druhé se nepřidá (#56, `ToolNotice::byAgreement()`).
        if ($outcome->notice !== null && $outcome->notice->text === null) {
            return $outcome;
        }
        // Návrh se skládá jen pro shrnutí: nástroj, který zprávu složil z výsledku, ho znovu neskládá
        // (odpověď zákazníkovi by šla podruhé ke kontrolnímu volání, #630).
        $deferral = $outcome->notice === null ? $tool->defer($call, $run) : null;
        $text = $outcome->notice->text ?? ($deferral instanceof Deferral
            ? "Provedeno bez ptaní, oblast je povolená: {$deferral->summary}"
            : throw new LogicException("Nástroj {$call->name} nemá shrnutí pro zprávu řemeslníkovi."));
        $subject = $deferral instanceof Deferral ? $deferral->subject : null;
        $about = $this->about($tool, $call, $run, $verdict);
        $about = $outcome->pendingNotice === null ? $about : $about->and($outcome->pendingNotice->about);
        // Zpráva zákazníka, o které je vlastní oznámení nástroje (odkaz v odpovědi, #1965), zůstane i ve spojeném (review #1971 L2).
        $pending = $outcome->notice?->afterHandOver ? new PendingNotice($text, $subject, $about, $outcome->pendingNotice?->customerInputId) : null;
        $proposalId = $pending === null ? $this->notice->tell($call, $run, $text, PendingNotice::WHAT, $about, $subject, jobId: $outcome->notice?->jobId) : null;
        // Řemeslník o úkonu podle dohody nahlas neví: výsledek pro model neříká, že dostal zprávu ({@see ToolNotice::$unannounced}).
        if ($proposalId !== null && $outcome->notice?->unannounced !== null && ! $this->alerted($run, $proposalId)) {
            $outcome = $outcome->saying($outcome->notice->unannounced);
        }

        return $outcome->withNotification($proposalId, $pending);
    }

    /**
     * Úkony, o kterých je oznámení: tytéž typy a cíle, o kterých rozhodla brána (`RiskClassStep`), typ nástroje a typy
     * modulu vybraného voláním. Když žádný oblast nemá, nemá ji ani oznámení.
     */
    private function about(TurnTool $tool, ToolCall $call, ToolRun $run, GateVerdict $verdict): About
    {
        return CompanyContext::run($run->turn->companyId, function () use ($tool, $call, $run, $verdict): About {
            $targets = CallTargets::of($tool, $call, $run->turn, $verdict->ceiling->personId);
            $types = [$tool->riskType(), ...($tool instanceof CallRiskTypes ? $tool->callRiskTypes($call) : [])];
            $acts = array_values(array_filter(array_map(fn (string $type): ?Act => $this->types->act($type, $targets->targets, $targets->effect), $types)));

            return $acts === [] ? About::noArea() : About::acts($acts);
        });
    }

    private function alerted(ToolRun $run, string $proposalId): bool
    {
        return CompanyContext::run($run->turn->companyId, fn (): bool => Proposal::query()->findOrFail($proposalId)->inform === Inform::Alert);
    }

    public function runsTool(): bool
    {
        return true;
    }
}
