<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTools;
use LogicException;

/**
 * Proveď a oznam: řemeslník parťákovi oblast povolil, nástroj se provede a řemeslník dostane
 * zprávu (oznámení), co parťák udělal, ledaže dohoda o komunikaci říká, že ji nechce ({@see NoticeAgreement}): text z výsledku nástroje ({@see ToolOutcome::$notice}),
 * jinak shrnutí odloženého volání. Subjekt zprávy je subjekt odloženého volání, u zprávy z výsledku
 * nástroje a bez odloženého volání subjekt tahu.
 * Pevné hranice, podpis a idempotence dál hlídá `Actions::run` uvnitř nástroje; zprávu zakládá
 * {@see TurnNotice} s klíčem odvozeným z klíče volání. Výsledek, který chce oznámení až po předání režimem
 * (`ToolOutcome::$notice->afterHandOver`), dostane zprávu přiloženou ({@see PendingNotice}) a založí ji
 * jádro tahu, jen když předání neskončilo chybou (#227). Zprávu z výsledku nástroje, která nese zakázku
 * (`ToolOutcome::$notice->jobId`), založí jako kartu poptávky té zakázky (#1794).
 */
final readonly class ExecuteAndNotifyDecision implements GateDecision
{
    public const string NAME = 'execute_and_notify';

    /** Rada pro Báru, když oznámení podle dohody nevznikne (#2537); vedle výsledku, dohoda zákazníkovi nic nedokládá. TODO(#746): text pro model bez evalu. */
    public const string UNTOLD = 'Jen pro tebe: řemeslník o tom podle dohody zprávu nedostal, netvrď zákazníkovi, že ano.';

    public function __construct(
        private TurnTools $tools,
        private TurnNotice $notice,
        private NoticeAgreement $agreement,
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
        // Dohoda o komunikaci říká, že o úkonu oznámení nechce (ADR 0051): úkon proběhl, deník ho má. Výsledek pro model
        // pak neříká, že řemeslník dostal zprávu ({@see ToolNotice::$unannounced}).
        if (! $this->agreement->alerts($run->actor(), $tool, $call, CallTargets::of($tool, $call, $run->turn, $verdict->ceiling->personId))) {
            return $outcome->notice?->unannounced === null ? $outcome : $outcome->saying($outcome->notice->unannounced)->advising(self::UNTOLD);
        }
        // Návrh se skládá jen pro shrnutí: nástroj, který zprávu složil z výsledku, ho znovu neskládá
        // (odpověď zákazníkovi by šla podruhé ke kontrolnímu volání, #630).
        $deferral = $outcome->notice === null ? $tool->defer($call, $run) : null;
        $text = $outcome->notice->text ?? ($deferral instanceof Deferral
            ? "Provedeno bez ptaní, oblast je povolená: {$deferral->summary}"
            : throw new LogicException("Nástroj {$call->name} nemá shrnutí pro zprávu řemeslníkovi."));
        $subject = $deferral instanceof Deferral ? $deferral->subject : null;
        // Zpráva zákazníka, o které je vlastní oznámení nástroje (odkaz v odpovědi, #1965), zůstane i ve spojeném (review #1971 L2).
        $pending = $outcome->notice?->afterHandOver ? new PendingNotice($text, $subject, $outcome->pendingNotice?->customerInputId) : null;
        $proposalId = $pending === null ? $this->notice->tell($call, $run, $text, PendingNotice::WHAT, $subject, jobId: $outcome->notice?->jobId) : null;

        return $outcome->withNotification($proposalId, $pending);
    }

    public function runsTool(): bool
    {
        return true;
    }
}
