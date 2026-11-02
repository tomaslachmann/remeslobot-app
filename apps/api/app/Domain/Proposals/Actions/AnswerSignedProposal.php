<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Proposals\Internal\Decisions;

/**
 * Odpověď podepsaná klíčem zařízení (ADR 0038): `Actions::run` ji bez platného podpisu
 * neprovede. Podpis se váže na otisk obsahu, který řemeslník viděl; jiný otisk než otisk
 * návrhu je odmítnutí `payload_changed`. Schválení s podpisem je firemní akce, která klíč
 * zařízení jen čte (ADR 0038, vlastnictví akce).
 */
final readonly class AnswerSignedProposal implements Action, RequiresSignature
{
    /**
     * @param  array<string, mixed>  $answer
     */
    public function __construct(
        public string $proposalId,
        public array $answer,
        public string $payloadHash,
        public string $signature,
    ) {}

    public function handle(ActionContext $context): array
    {
        return Decisions::answer($context, $this->proposalId, $this->answer, $this->payloadHash, $this->signature);
    }
}
