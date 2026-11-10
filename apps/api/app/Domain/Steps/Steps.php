<?php

namespace App\Domain\Steps;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;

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

    /** Krok „udělal“ k vyřízenému návrhu (krok exekutora), nebo `null`. */
    public function ofProposal(string $proposalId): ?string
    {
        $id = AssistantStep::query()->where('proposal_id', $proposalId)->where('kind', StepKind::Did)->value('id');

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
     * Kroky firmy z kontextu s ID z `$ids`, od nejstaršího. Které kroky jsou čí, říká rozhovor
     * (záznam rozhovoru ukazuje na krok), ne deník.
     *
     * @param  list<string>  $ids
     * @return list<AssistantStep>
     */
    public function among(array $ids): array
    {
        return array_values(AssistantStep::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** Doplní výsledek kroku, který pokračuje (stav odpovědi zákazníkovi). */
    public function update(Actor $actor, UpdateStepResult $update, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, $update, $idempotencyKey);
    }
}
