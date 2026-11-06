<?php

namespace App\Domain\Proposals;

use App\Support\Json\CanonicalJson;

/**
 * Zpráva, kterou zařízení řemeslníka podepisuje při souhlasu s návrhem (kontrakt pro telefon, #275).
 * Podepisují se bajty UTF-8 kanonického JSON (RFC 8785, {@see CanonicalJson}) objektu
 * `{"company_id", "proposal_id", "payload_hash", "answer"}`: `company_id` a `proposal_id`
 * jsou UUID malými písmeny, `payload_hash` je otisk obsahu návrhu, který řemeslník viděl
 * (SHA-256 kanonického JSON obsahu, malá hex), a `answer` je odpověď (u schválení
 * `{"decision": "approve"}`). Podpis tak nejde přenést na jinou firmu, návrh ani odpověď.
 * Stejnou zprávu ověřuje odpověď ({@see Actions\AnswerSignedProposal}) i vnitřní akce
 * odloženého příkazu, který podpis vyžaduje. Algoritmus a klíč zařízení řeší `DeviceSignatures`
 * (#275); vektory jsou v `packages/contracts/signatures/proposal-answer.json`.
 */
final class ProposalSignature
{
    /**
     * @param  array<string, mixed>  $answer
     */
    public static function message(string $companyId, string $proposalId, string $payloadHash, array $answer): string
    {
        return CanonicalJson::encode([
            'company_id' => strtolower($companyId),
            'proposal_id' => strtolower($proposalId),
            'payload_hash' => $payloadHash,
            'answer' => $answer,
        ]);
    }
}
