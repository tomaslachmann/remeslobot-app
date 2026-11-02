<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Actions\ConfirmCancel;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;

/**
 * Návrhy parťáka (CONTEXT: Návrh): vznik, odpověď, stažení a potvrzení zrušení, každé jako příkaz přes
 * `Actions::run` s klíčem idempotence. Po rozhodnutí návrh vyřídí exekutor
 * (`Execution\ProposalExecutor`) z logu událostí, ne volající.
 */
final readonly class Proposals
{
    public function __construct(private Actions $actions) {}

    /** Klíč příkazu je klíč návrhu: opakování vrátí uložený výsledek, druhý návrh nevznikne. */
    public function raise(Actor $actor, RaiseProposal $proposal): Result
    {
        return $this->actions->run($actor, $proposal, $proposal->idempotencyKey);
    }

    /**
     * Odpověď řemeslníka; klíč idempotence nese požadavek z telefonu (ADR 0043). Souhlas
     * s návrhem, který vyžaduje podpis, musí nést podpis zařízení.
     *
     * @param  array<string, mixed>  $answer
     */
    public function answer(Actor $actor, string $proposalId, array $answer, string $idempotencyKey, ?DeviceSignature $signed = null): Result
    {
        return $signed === null
            ? $this->actions->run($actor, new AnswerProposal($proposalId, $answer), $idempotencyKey)
            : $this->actions->run($actor, new AnswerSignedProposal($proposalId, $answer, $signed->payloadHash, $signed->signature), $idempotencyKey, $signed->signature);
    }

    /** Parťák stáhne čekající návrh. */
    public function withdraw(Actor $actor, string $proposalId, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new WithdrawProposal($proposalId), $idempotencyKey);
    }

    /** Řemeslník potvrdí nabídnuté zrušení schválení; klíč nese požadavek z telefonu. */
    public function confirmCancel(Actor $actor, string $proposalId, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new ConfirmCancel($proposalId), $idempotencyKey);
    }
}
