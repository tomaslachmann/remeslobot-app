<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Proposals\TurnKey;
use Carbon\CarbonImmutable;

/**
 * Uložené kroky tahu, ze kterých obnovený tah pokračuje (návrh §1.3, H3): poslední odpověď
 * modelu, rozhodnutí brány a které nástroje už mají výsledek.
 *
 * @phpstan-import-type Recall from TouchedMemories
 */
final readonly class TurnSteps
{
    /**
     * @param  list<TurnStepRecord>  $steps  v pořadí `seq`
     */
    public function __construct(private array $steps) {}

    /** Poslední uložená odpověď modelu, nebo `null`, když tah model ještě nevolal. */
    public function lastReply(): ?TurnStepRecord
    {
        $replies = $this->of(TurnStepKind::ModelReply);

        return $replies === [] ? null : $replies[array_key_last($replies)];
    }

    /**
     * Id záznamů volání, která po poslední uložené odpovědi modelu selhala (krok `model_failure`), v pořadí tahu.
     *
     * @return list<string>
     */
    public function failedCallsSinceLastReply(): array
    {
        $last = $this->lastReply();
        $failed = array_filter($this->of(TurnStepKind::ModelFailure), fn (TurnStepRecord $step) => $last === null || $step->seq > $last->seq);

        return array_values(array_map(fn (TurnStepRecord $step) => (string) $step->model_call_id, $failed));
    }

    /** @return list<string> id záznamů volání modelu všech uložených odpovědí, v pořadí tahu */
    public function replyCallIds(): array
    {
        return array_map(fn (TurnStepRecord $step) => (string) $step->model_call_id, $this->of(TurnStepKind::ModelReply));
    }

    /** Čas posledního kroku před poslední odpovědí modelu: tehdy začalo poslední volání; `null` = nebylo před ním nic. */
    public function lastCallStartedAt(): ?CarbonImmutable
    {
        $last = $this->lastReply();
        $before = array_filter($this->steps, fn (TurnStepRecord $step) => $last !== null && $step->seq < $last->seq);

        return $before === [] ? null : $before[array_key_last($before)]->created_at;
    }

    /**
     * Uložené rozhodnutí brány o volání `$index` odpovědi `$replySeq`, i se stropem verdiktu. Krok
     * uložený bez stropu (před #344) dostane nejpřísnější strop ({@see GateVerdict}), ne žádný.
     */
    public function verdict(int $replySeq, int $index): ?GateVerdict
    {
        $step = $this->call(TurnStepKind::GateDecision, $replySeq, $index);

        return $step === null ? null : new GateVerdict(
            (string) $step->gate_decision,
            $step->gate_reason,
            $step->ceiling === null ? null : VerdictCeiling::gate(Verdict::from($step->ceiling), $step->ceiling_person_id, $step->ceiling_granted === true),
        );
    }

    public function hasResult(int $replySeq, int $index): bool
    {
        return $this->call(TurnStepKind::ToolResult, $replySeq, $index) !== null;
    }

    /**
     * Volání odpovědi `$replySeq` (jména nástrojů v pořadí odpovědi) bez výsledku, i bez
     * rozhodnutí brány: co se mělo stát, když tah skončil.
     *
     * @param  list<string>  $toolNames
     * @return list<array{reply_seq: int, tool_index: int, tool_name: string}>
     */
    public function unfinished(int $replySeq, array $toolNames): array
    {
        $pending = [];

        foreach ($toolNames as $index => $name) {
            if (! $this->hasResult($replySeq, $index)) {
                $pending[] = ['reply_seq' => $replySeq, 'tool_index' => $index, 'tool_name' => $name];
            }
        }

        return $pending;
    }

    /**
     * Volání nástrojů s rozhodnutím brány a bez výsledku; náhrada {@see unfinished()}, když
     * odpověď modelu nejde obnovit.
     *
     * @return list<array{reply_seq: int, tool_index: int, tool_name: string}>
     */
    public function pendingTools(): array
    {
        $pending = array_filter(
            $this->of(TurnStepKind::GateDecision),
            fn (TurnStepRecord $step) => ! $this->hasResult((int) $step->reply_seq, (int) $step->tool_index),
        );

        return array_values(array_map(
            fn (TurnStepRecord $step) => ['reply_seq' => (int) $step->reply_seq, 'tool_index' => (int) $step->tool_index, 'tool_name' => (string) $step->tool_name],
            $pending,
        ));
    }

    /**
     * Druhy obsahu otázek řemeslníkovi, které volání tahu zajistila mimo tah
     * (`ToolOutcome::$cards->pendingQuestion`); s `$toolName` jen z volání toho nástroje.
     *
     * @return list<string>
     */
    public function pendingQuestions(?string $toolName = null): array
    {
        $results = array_filter($this->of(TurnStepKind::ToolResult), fn (TurnStepRecord $step) => $toolName === null || $step->tool_name === $toolName);

        return array_values(array_filter(array_map(fn (TurnStepRecord $step) => $step->pending_question, $results)));
    }

    /**
     * Co se v tahu doopravdy stalo u řemeslníka ({@see ToolOutcome::$reachedTradesman}), za každé volání zvlášť:
     * událost, nástroj a záznam jeho příkazu.
     *
     * @return list<array{event: string, tool: string, invocation: string|null}>
     */
    public function reachedTradesman(): array
    {
        $reached = array_filter($this->of(TurnStepKind::ToolResult), fn (TurnStepRecord $step) => $step->reached_tradesman !== null);

        return array_values(array_map(fn (TurnStepRecord $step) => ['event' => (string) $step->reached_tradesman, 'tool' => (string) $step->tool_name, 'invocation' => $step->action_invocation_id], $reached));
    }

    /**
     * Kolik provedených volání nástroje `$toolName` skončilo v tahu chybou, s `$kind` jen chybou toho druhu (#1716; krok
     * bez druhu je nález, {@see AttemptFailure::of()}). Volání, ke kterému se nástroj nedostal (brána ho odmítla), pokus
     * nespotřebuje; počítá se do rady ({@see countedCalls()}) a tah zastaví až pojistka kol (`TurnRounds`).
     */
    public function failedCalls(string $toolName, GateDecisions $decisions, ?AttemptFailure $kind = null): int
    {
        return count(array_filter($this->of(TurnStepKind::ToolResult), fn (TurnStepRecord $step) => $step->tool_name === $toolName && $step->is_error
            && ($kind === null || AttemptFailure::of($step->failure) === $kind)
            && $decisions->get((string) $this->call(TurnStepKind::GateDecision, (int) $step->reply_seq, (int) $step->tool_index)?->gate_decision)->runsTool()));
    }

    /**
     * Co se Báře v tahu vybavilo u výsledků nástrojů ({@see TouchedMemories}), v pořadí tahu.
     *
     * @return list<Recall>
     */
    public function recalled(): array
    {
        return array_values(array_filter(array_map(fn (TurnStepRecord $step) => $step->recalled, $this->of(TurnStepKind::ToolResult))));
    }

    /**
     * Co se Báře vybavilo u uloženého výsledku volání `$index` odpovědi `$replySeq`; `null` = nic.
     *
     * @return Recall|null
     */
    public function recalledAt(int $replySeq, int $index): ?array
    {
        return $this->call(TurnStepKind::ToolResult, $replySeq, $index)?->recalled;
    }

    /**
     * Kolik odpovědí modelu před krokem `$replySeq` režim vrátil k přepsání ({@see TurnFinish::retry()}):
     * jen taková odpověď je v tahu bez volání nástrojů a není poslední. Odpověď s voláním se pozná podle
     * rozhodnutí brány: má ho každé volání a uloží se dřív, než se volání provede.
     */
    public function returnedAnswers(int $replySeq): int
    {
        $calling = array_map(fn (TurnStepRecord $step) => $step->reply_seq, $this->of(TurnStepKind::GateDecision));

        return count(array_filter($this->of(TurnStepKind::ModelReply), fn (TurnStepRecord $step) => $step->seq < $replySeq && ! in_array($step->seq, $calling, true)));
    }

    /** Skončilo v tahu aspoň jedno volání nástroje `$toolName` bez chyby? */
    public function succeeded(string $toolName): bool
    {
        return $this->succeededCalls($toolName) !== [];
    }

    /**
     * Záznamy příkazů (`action_invocation_id`), které v tahu provedla volání nástroje `$toolName` bez chyby.
     *
     * @return list<string>
     */
    public function invocations(string $toolName): array
    {
        return array_values(array_filter(array_map(fn (TurnStepRecord $step) => $step->action_invocation_id, $this->succeededCalls($toolName))));
    }

    /**
     * Klíče idempotence volání nástroje `$toolName` v tahu, s `null` všech nástrojů. Podle rozhodnutí
     * brány, které je uložené před provedením, takže je tu i volání, po kterém tah spadl před zápisem výsledku.
     *
     * @return list<string>
     */
    public function callKeys(?string $toolName): array
    {
        $calls = array_filter($this->of(TurnStepKind::GateDecision), fn (TurnStepRecord $step) => $toolName === null || $step->tool_name === $toolName);

        return array_values(array_map($this->callKey(...), $calls));
    }

    /** @return array{TurnStepRecord, int}|null odpověď modelu, ve které přišlo volání `$toolName` s klíčem `$callKey`, a jeho index (#1175) */
    public function replyUnder(string $callKey, string $toolName): ?array
    {
        $decision = array_values(array_filter($this->of(TurnStepKind::GateDecision), fn (TurnStepRecord $step) => $step->tool_name === $toolName && $this->callKey($step) === $callKey))[0] ?? null;
        $reply = $decision === null ? null : array_values(array_filter($this->of(TurnStepKind::ModelReply), fn (TurnStepRecord $step) => $step->seq === $decision->reply_seq))[0] ?? null;

        return $decision === null || $reply === null ? null : [$reply, (int) $decision->tool_index];
    }

    /** Má volání s klíčem idempotence `$callKey` už krok `tool_result`? */
    public function hasResultUnder(string $callKey): bool
    {
        return array_filter($this->of(TurnStepKind::ToolResult), fn (TurnStepRecord $step) => $this->callKey($step) === $callKey) !== [];
    }

    /**
     * První návrh, kterým v tahu jednalo volání nástroje bez chyby (založilo ho, nebo vzalo zpátky, #1171), nebo `null`:
     * tah návrhem nejednal.
     */
    public function proposalActedOn(): ?string
    {
        foreach ($this->of(TurnStepKind::ToolResult) as $step) {
            if ($step->proposal_id !== null && ! $step->is_error) {
                return $step->proposal_id;
            }
        }

        return null;
    }

    /** Má tah už krok s tímto návrhem? */
    public function hasProposal(string $proposalId): bool
    {
        return array_filter($this->of(TurnStepKind::Proposal), fn (TurnStepRecord $step) => $step->proposal_id === $proposalId) !== [];
    }

    /**
     * Rozhodnutí brány o voláních, která se počítají do rady k počtu volání (`TurnMode::toolCallAdvice()`), v pořadí tahu (každé volání má právě jedno). Provedené
     * volání nástroje `$answerTool` ne, to hlídá nástroj; volání, ke kterému se nedostal, ano, jinak by ho nehlídal
     * nikdo. Provedená volání nástrojů `$uncounted` taky ne (poznámky, {@see NotesTool}).
     *
     * @param  list<string>  $uncounted
     * @return list<TurnStepRecord>
     */
    public function countedCalls(?string $answerTool, GateDecisions $decisions, array $uncounted = []): array
    {
        return array_values(array_filter(
            $this->of(TurnStepKind::GateDecision),
            fn (TurnStepRecord $step) => ! in_array($step->tool_name, [$answerTool, ...$uncounted], true) || ! $decisions->get((string) $step->gate_decision)->runsTool(),
        ));
    }

    /** @return list<TurnStepRecord> kroky `tool_result` v pořadí tahu */
    public function toolResults(): array
    {
        return $this->of(TurnStepKind::ToolResult);
    }

    private function callKey(TurnStepRecord $step): string
    {
        return TurnKey::call($step->turn_id, (int) $step->reply_seq, (int) $step->tool_index);
    }

    private function call(TurnStepKind $kind, int $replySeq, int $index): ?TurnStepRecord
    {
        return array_values(array_filter($this->of($kind), fn (TurnStepRecord $step) => $step->reply_seq === $replySeq && $step->tool_index === $index))[0] ?? null;
    }

    /** @return list<TurnStepRecord> */
    private function succeededCalls(string $toolName): array
    {
        return array_values(array_filter($this->of(TurnStepKind::ToolResult), fn (TurnStepRecord $step) => $step->tool_name === $toolName && ! $step->is_error));
    }

    /** @return list<TurnStepRecord> */
    private function of(TurnStepKind $kind): array
    {
        return array_values(array_filter($this->steps, fn (TurnStepRecord $step) => $step->kind === $kind));
    }
}
