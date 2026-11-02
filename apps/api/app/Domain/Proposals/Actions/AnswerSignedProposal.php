<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Proposals\Internal\Decisions;
use App\Support\Json\CanonicalJson;

/**
 * Odpověď podepsaná klíčem zařízení (ADR 0038): `Actions::run` ji bez platného podpisu
 * neprovede. Jiný otisk než otisk návrhu je odmítnutí `payload_changed`. Schválení s podpisem
 * je firemní akce, která klíč zařízení jen čte (ADR 0038, vlastnictví akce).
 *
 * Kontrakt podpisu pro #50 (telefon i ověření): podepisují se bajty UTF-8 kanonického JSON
 * (RFC 8785) objektu `{"company_id", "proposal_id", "payload_hash", "decision"}`, kde
 * `company_id` a `proposal_id` jsou UUID malými písmeny, `payload_hash` je otisk obsahu
 * návrhu, který řemeslník viděl (SHA-256 kanonického JSON obsahu, malá hex), a `decision`
 * je odpověď přesně tak, jak ji telefon posílá (u schválení `{"decision": "approve"}`).
 * Algoritmus a klíč zařízení určí #50. Vektory: `packages/contracts/signatures`.
 */
final readonly class AnswerSignedProposal implements RequiresSignature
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

    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'company_id' => $actor->companyId,
            'proposal_id' => strtolower($this->proposalId),
            'payload_hash' => $this->payloadHash,
            'decision' => $this->answer,
        ]);
    }
}
