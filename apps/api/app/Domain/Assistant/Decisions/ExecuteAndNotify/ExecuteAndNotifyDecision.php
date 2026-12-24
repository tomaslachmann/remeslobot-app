<?php

namespace App\Domain\Assistant\Decisions\ExecuteAndNotify;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTools;
use LogicException;

/**
 * Proveď a oznam: řemeslník parťákovi oblast povolil, nástroj se provede a řemeslník dostane
 * zprávu (oznámení), co parťák udělal: text z výsledku nástroje ({@see ToolOutcome::$notice}),
 * jinak shrnutí odloženého volání. Subjekt zprávy je subjekt odloženého volání, u zprávy z výsledku
 * nástroje a bez odloženého volání subjekt tahu.
 * Pevné hranice, podpis a idempotence dál hlídá `Actions::run` uvnitř nástroje; zprávu zakládá
 * {@see TurnNotice} s klíčem odvozeným z klíče volání. Výsledek, který chce oznámení až po předání režimem
 * ({@see ToolOutcome::$noticeAfterHandOver}), dostane zprávu přiloženou ({@see PendingNotice}) a založí ji
 * jádro tahu, jen když předání neskončilo chybou (#227). Zprávu z výsledku nástroje, která nese zakázku
 * ({@see ToolOutcome::$noticeJobId}), založí jako kartu poptávky té zakázky (#1794).
 */
final readonly class ExecuteAndNotifyDecision implements GateDecision
{
    public const string NAME = 'execute_and_notify';

    public function __construct(
        private TurnTools $tools,
        private TurnNotice $notice,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $tool = $this->tools->get($call->name);
        $outcome = $tool->run($call, $run);

        if ($outcome->isError) {
            return $outcome;
        }
        // Nástroj, který oznámení po předání řídí dohodou sám, ho nese v `pendingNotice`, nebo žádné, když dohoda říká „sama“ (#56).
        if ($outcome->noticeAfterHandOver && $outcome->notice === null) {
            return $outcome;
        }
        // Návrh se skládá jen pro shrnutí: nástroj, který zprávu složil z výsledku, ho znovu neskládá
        // (odpověď zákazníkovi by šla podruhé ke kontrolnímu volání, #630).
        $deferral = $outcome->notice === null ? $tool->defer($call, $run) : null;
        $text = $outcome->notice ?? ($deferral instanceof Deferral
            ? "Provedeno bez ptaní, oblast je povolená: {$deferral->summary}"
            : throw new LogicException("Nástroj {$call->name} nemá shrnutí pro zprávu řemeslníkovi."));
        $subject = $deferral instanceof Deferral ? $deferral->subject : null;
        // Zpráva zákazníka, o které je vlastní oznámení nástroje (odkaz v odpovědi, #1965), zůstane i ve spojeném (review #1971 L2).
        $pending = $outcome->noticeAfterHandOver ? new PendingNotice($text, $subject, $outcome->pendingNotice?->customerInputId) : null;
        $proposalId = $pending === null ? $this->notice->tell($call, $run, $text, PendingNotice::WHAT, $subject, jobId: $outcome->notice === null ? null : $outcome->noticeJobId) : null;

        // Co volání podává (blok, odpověď po kontrole, šablona), předá dál režim: zpráva řemeslníkovi to nenahrazuje.
        // Pojmenované argumenty: věta do rozhovoru (#1171) ani záznamy, kterých se výsledek týká, se nesmí ztratit (review #1270 L1).
        return new ToolOutcome(
            text: $outcome->text,
            actionInvocationId: $outcome->actionInvocationId,
            proposalId: $proposalId,
            pendingQuestion: $outcome->pendingQuestion,
            block: $outcome->block,
            reply: $outcome->reply,
            endsTurn: $outcome->endsTurn,
            reachedTradesman: $outcome->reachedTradesman,
            touched: $outcome->touched,
            watched: $outcome->watched,
            template: $outcome->template,
            templateClaims: $outcome->templateClaims,
            templateKey: $outcome->templateKey,
            templateLink: $outcome->templateLink,
            pendingNotice: $pending,
            conversationNote: $outcome->conversationNote,
            replaysInputOnly: $outcome->replaysInputOnly,
            partOfAnswer: $outcome->partOfAnswer,
        );
    }

    public function runsTool(): bool
    {
        return true;
    }
}
