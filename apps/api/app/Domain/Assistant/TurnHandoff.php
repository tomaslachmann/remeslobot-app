<?php

namespace App\Domain\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Předání řemeslníkovi (CONTEXT: Předání; #31): co parťák sám nezvládl, dostane řemeslník jako
 * otázku s obsahem předání do subjektu, za parťáka. Obsah jsou jen odkazy (rozsah vstupů,
 * čekající nástroje) a kód důvodu, žádný text. Jediné místo, které předání skládá.
 *
 * Každé předání má vlastní klíč a vznikne nejvýš jednou. Když pod klíčem už předání je (založil
 * ho dřívější pokus, třeba s jiným důvodem), bere se jako hotové: řemeslník už ví a druhé
 * předání by klíč odmítl.
 */
final readonly class TurnHandoff
{
    public function __construct(
        private Proposals $proposals,
        private PendingProposals $pending,
        private TurnSubjects $subjects,
        private TurnJournal $journal,
    ) {}

    /**
     * Předání z tahu (klíč `turn:{turn_id}:handoff`). Vrátí ID návrhu. `$topic` jsou pole z tvrzení
     * `handoff` (#629): o čem má řemeslník rozhodnout; záloha je nemá.
     *
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     * @param  array<string, mixed>  $topic
     */
    public function ask(AssistantTurn $turn, FallbackReason $reason, bool $customerNotified, array $pendingTools, array $topic = []): string
    {
        $key = TurnKey::handoff($turn->id);
        $proposalId = $this->existing($turn->companyId, $key)
            ?? $this->raise($turn, $key, [...$this->refs($turn, $reason, $pendingTools, $customerNotified), ...$topic]);

        if (! $this->journal->steps($turn)->hasProposal($proposalId)) {
            $this->journal->recordProposal($turn, $proposalId);
        }

        return $proposalId;
    }

    /**
     * Otázka předání téhož tématu a částky, která z dřívějšího tahu v místnosti ještě čeká na
     * řemeslníka (#629); `null`, když nečeká. Nová částka, kterou zákazník řekl, musí k řemeslníkovi
     * dojít, proto jiná částka založí novou otázku; `null` žádnou novou částku nepřináší. Rozlišuje se
     * jen podle polí tvrzení, jazyk kód nečte (ADR 0041). Předání z tohoto tahu se nepočítá: to je
     * obnova, ne zákazník, který se ptá znovu.
     *
     * Nahrazené předání čeká dál v podobě svého nástupce (#221): rozhoduje předání, kterým řetěz
     * nahrazení začal, a vrátí se ID čekajícího nástupce, ať řemeslník nedostane druhou kartu téže věci.
     * Shoda slevy se bere z toho předání na začátku řetězu: když zákazník slevu změnil a Bára to vepsala do
     * nástupce (text kód nečte), nové tvrzení se změněnou částkou založí novou kartu (rozhodnutí
     * orchestrátora v review #1107: okraj, nechat).
     *
     * @param  array<string, mixed>  $topic
     */
    public function waiting(AssistantTurn $turn, array $topic): ?string
    {
        $subject = $this->subjects->proposalSubjectOf($turn);
        $discount = $topic['requested_discount_bp'] ?? null;

        return CompanyContext::run($turn->companyId, function () use ($turn, $subject, $topic, $discount): ?string {
            foreach ($this->pending->ofMerged($subject, QuestionType::NAME) as $question) {
                $origin = $this->origin($question);
                $payload = $origin->payload;
                if ($origin->turn_id !== $turn->id && ($payload['kind'] ?? null) === HandoffContent::NAME && ($payload['topic_kind'] ?? null) === $topic['topic_kind']
                    && ($discount === null || ($payload['requested_discount_bp'] ?? null) === $discount)) {
                    return $question->id;
                }
            }

            return null;
        });
    }

    /** Otázka, kterou řetěz nahrazení `$question` začal; nenahrazená otázka je počátkem sama. */
    private function origin(Proposal $question): Proposal
    {
        $origin = $question;
        while (($prior = $origin->predecessor()) !== null) {
            $origin = $prior;
        }

        return $origin;
    }

    /**
     * Poslední pojistka, když plné předání tahu založit nejde: jen důvod a rozsah vstupů, pod
     * vlastním klíčem (`turn:{turn_id}:handoff:last-resort`), bez kroku tahu.
     */
    public function lastResort(AssistantTurn $turn, FallbackReason $reason): string
    {
        $key = TurnKey::lastResort($turn->id);

        return $this->existing($turn->companyId, $key) ?? $this->raise($turn, $key, $this->refs($turn, $reason, [], false));
    }

    /** Dostal už řemeslník k tahu předání (plné nebo poslední pojistku)? */
    public function exists(AssistantTurn $turn): bool
    {
        return $this->existing($turn->companyId, TurnKey::handoff($turn->id)) !== null
            || $this->existing($turn->companyId, TurnKey::lastResort($turn->id)) !== null;
    }

    private function existing(string $companyId, string $key): ?string
    {
        $id = CompanyContext::run($companyId, fn () => Proposal::query()->where('idempotency_key', $key)->value('id'));

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $handoff
     */
    private function raise(AssistantTurn $turn, string $key, array $handoff): string
    {
        $subject = $this->subjects->proposalSubjectOf($turn);
        $result = $this->proposals->raise(Actor::assistant($turn->companyId), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $subject->type,
            subjectId: $subject->id,
            payload: ['kind' => HandoffContent::NAME, ...$handoff],
            idempotencyKey: $key,
            turnId: $turn->id,
            agentVersion: $turn->agentVersion,
        ));

        return RaisedProposal::require($result, "Předání řemeslníkovi ({$key})");
    }

    /**
     * Odkazy předání. Obsah předání vstup ze zprávy vyžaduje (`HandoffContent`), tah z podnětů ho
     * nemá a sem nedojde: myšlení odpověď nedluží (`WatcherMode::answered()`), takže jeho záloha
     * ani poslední pojistka předání nezaloží. `lastInput()` tu ne, výjimka v záloze by nechala tah bez konce.
     *
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     * @return array<string, mixed>
     */
    private function refs(AssistantTurn $turn, FallbackReason $reason, array $pendingTools, bool $customerNotified): array
    {
        return [
            'reason' => $reason->value,
            'after_input_id' => $turn->afterInputId,
            'last_input_id' => $turn->lastInputId,
            'pending_tools' => $pendingTools,
            'customer_notified' => $customerNotified,
        ];
    }
}
