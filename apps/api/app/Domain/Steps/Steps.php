<?php

namespace App\Domain\Steps;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deník parťáka (CONTEXT: Deník): jediný vstup pro zápis kroku. Do deníku jdou jen zápisy
 * a zprávy ven (udělal, navrhl, zahodil), čtení a rozhodnutí brány zůstávají v krocích tahu
 * (návrh §2.4). Klíč idempotence je povinný: tentýž krok se po opakování nezapíše dvakrát.
 */
final readonly class Steps
{
    public function __construct(private Actions $actions) {}

    public function record(Actor $actor, RecordStep $step, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, $step, $idempotencyKey);
    }

    /**
     * Poslední krok „udělal“ k návrhu, nebo `null`. Jednoduchý návrh ho má jeden (krok exekutora); řetěz má krok za
     * každý provedený krok příkazu a krok vyřízení (#352), takže deterministicky platí poslední zapsaný.
     */
    public function ofProposal(string $proposalId): ?string
    {
        $id = AssistantStep::query()->where('proposal_id', $proposalId)->where('kind', StepKind::Did)
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Návrh, jehož vyřízením (provedením nebo odmítnutím) vznikl záznam příkazu `$invocationId`, nebo `null`: příkaz
     * nepustila karta. Podle něj konzument události pozná kartu, která ji způsobila (vrácená změna, ADR 0050).
     */
    public function proposalBehind(string $invocationId): ?string
    {
        $id = AssistantStep::query()->where('action_invocation_id', $invocationId)->whereNotNull('proposal_id')
            ->orderByDesc('created_at')->orderByDesc('id')->value('proposal_id');

        return is_string($id) ? $id : null;
    }

    /**
     * Data výsledku příkazu, kterým exekutor návrh `$proposalId` firmy `$companyId` provedl (poslední krok „udělal“ se
     * záznamem příkazu), nebo `null`: návrh příkaz neměl, neprošel, nebo se ještě neprovedl. Podle nich karta řekne, co
     * se odpovědí stalo (#1522).
     *
     * @return array<string, mixed>|null
     */
    public function commandData(string $companyId, string $proposalId): ?array
    {
        $invocation = AssistantStep::query()->where('proposal_id', $proposalId)->where('kind', StepKind::Did)->whereNotNull('action_invocation_id')
            ->orderByDesc('created_at')->orderByDesc('id')->value('action_invocation_id');
        $result = is_string($invocation) ? $this->actions->outcomeOf(Actor::system($companyId), $invocation) : null;

        return $result !== null && $result->ok() ? $result->data : null;
    }

    /**
     * Krok, který aktér zapsal pod klíčem `$idempotencyKey`, nebo `null`. Volá ho jen ten, komu klíč
     * patří ({@see Actions::completed()}): deník zpráv u kroku zprávy bez návrhu, obnovený tah u kroku
     * odmítnutého volání.
     */
    public function recordedUnder(Actor $actor, string $idempotencyKey): ?string
    {
        $id = $this->actions->completed($actor, RecordStep::class, $idempotencyKey)?->data['step_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /**
     * Výsledek kroku „zahodil“ k vyřízenému návrhu (`outcome` a `reason` neprovedeného příkazu), nebo `null`.
     *
     * @return array<string, mixed>|null
     */
    public function discardedResult(string $proposalId): ?array
    {
        /** @var array<string, mixed>|null $result */
        $result = AssistantStep::query()->where('proposal_id', $proposalId)->where('kind', StepKind::Discarded)->value('result');

        return $result;
    }

    /**
     * Všechny kroky firmy z kontextu, které parťák zapsal v den `$date`, od nejstaršího. Jsou celé
     * firmy: komu který patří, říká rozhovor, takže čtenář je smí dostat jen přefiltrované
     * (`Conversation::ownSteps()`). Deník nezávisí na tom, kdo ho čte.
     *
     * @return Builder<AssistantStep>
     */
    public function on(LocalDate $date): Builder
    {
        return AssistantStep::query()->where('local_date', (string) $date)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Kroky firmy z kontextu, volitelně jen druhu `$kind`, bez řazení: základ deníku. Stejně jako
     * {@see on()} jsou celé firmy a co z nich smí čtenář vidět, zúží rozhovor (`Conversation::ownSteps()`).
     *
     * @return Builder<AssistantStep>
     */
    public function log(?StepKind $kind = null): Builder
    {
        return AssistantStep::query()->when($kind !== null, fn (Builder $steps) => $steps->where('kind', $kind));
    }

    /** Doplní výsledek kroku, který pokračuje (stav odpovědi zákazníkovi). */
    public function update(Actor $actor, UpdateStepResult $update, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, $update, $idempotencyKey);
    }
}
