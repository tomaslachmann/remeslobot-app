import { canonicalJson } from './canonicalJson';
import type { DeviceSigner } from './deviceSigner';

/** Co podepsaný souhlas nese navíc k odpovědi (`AnswerRequest`): otisk obsahu, který řemeslník viděl, a podpis. */
export type SignedAnswer = { readonly payload_hash: string; readonly signature: string };

type SignedProposalAnswer = {
  readonly companyId: string;
  readonly proposalId: string;
  /** Obsah návrhu přesně tak, jak přišel ve výpisu (`payload`). */
  readonly payload: unknown;
  /** Odpověď přesně tak, jak odejde (`answer`). */
  readonly answer: unknown;
  /** Co systém ukáže u dotazu na obličej nebo kód. */
  readonly reason: string;
};

/**
 * Podepíše souhlas s návrhem podle kontraktu serveru (`ProposalSignature`, vektory
 * `packages/contracts/signatures/proposal-answer.json`): `payload_hash` je SHA-256 (malá hex)
 * kanonického JSON obsahu návrhu, podepisují se bajty UTF-8 kanonického JSON
 * `{company_id, proposal_id, payload_hash, answer}`. Otisk počítá telefon z toho, co ukázal, takže
 * změněný obsah server odmítne (`payload_changed`). Neúspěch podpisu vyhodí `SigningFailure`.
 */
export async function signProposalAnswer(
  signer: DeviceSigner,
  sha256Hex: (value: string) => Promise<string>,
  { companyId, proposalId, payload, answer, reason }: SignedProposalAnswer,
): Promise<SignedAnswer> {
  const payloadHash = await sha256Hex(canonicalJson(payload));
  const message = canonicalJson({ company_id: companyId.toLowerCase(), proposal_id: proposalId.toLowerCase(), payload_hash: payloadHash, answer });

  return { payload_hash: payloadHash, signature: await signer.sign(message, reason) };
}
