import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { signProposalAnswer, type SignedAnswer } from '@/signature/proposalSignature';
import { signedAction, type Signing } from '@/signature/signedAction';

export type { Signing };

const texts = proposalTexts.signature;

/**
 * Podepsaná odpověď na návrh (#1784): pravidlo podpisu zařízení (`signedAction`) s podpisem obsahu, který
 * karta ukázala (`payload` z výpisu), a požadavkem `send` s otiskem a podpisem. Neúspěch vyhodí `Rejection`
 * s textem pro řemeslníka.
 */
export function signedAnswer<T>(signing: Signing, companyId: string, proposal: OpenProposal, answer: unknown, send: (signed: SignedAnswer) => Promise<T>): Promise<T> {
  return signedAction(
    signing,
    texts.failures,
    () => signProposalAnswer(signing.signer, signing.sha256Hex, { companyId, proposalId: proposal.id, payload: proposal.payload, answer, reason: texts.reason }),
    send,
  );
}
