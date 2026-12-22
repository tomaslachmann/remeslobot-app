import { useState } from 'react';
import type { OpenProposal, ProposalApproval, ProposalChoice } from '@/conversation/proposals/proposalModule';
import type { ProposalCards } from '@/conversation/proposals/useProposals';
import { useServices } from '@/services/ServicesContext';

type Pending = { readonly proposal: OpenProposal; readonly choice: ProposalChoice };

export const isSigned = (choice: ProposalChoice): boolean => (choice as ProposalApproval).signed === true;

/**
 * Volba, která odejde s podpisem zařízení (#1784), se nevybere hned: nejdřív potvrzovací list.
 * `cards` jsou karty s tímhle krokem navíc; ostatní volby jdou rovnou. `confirm` volbu z listu
 * vybere, `close` list zavře a nic neodešle. Neúspěch podpisu i odmítnutí serveru ukáže karta.
 * Telefon, který podepisovat neumí, list nedostane: volba jde rovnou a karta řekne proč
 * (`unsupported`, TODO(#1785) Android).
 */
export function useSignatureConfirmation(cards: ProposalCards) {
  const { signer, biometricLock } = useServices();
  const [pending, setPending] = useState<Pending | null>(null);

  return {
    cards: { ...cards, choose: (proposal, choice) => (isSigned(choice) && signer.supported ? setPending({ proposal, choice }) : cards.choose(proposal, choice)) } satisfies ProposalCards,
    /** Návrh, jehož list je otevřený. */
    pending: pending?.proposal ?? null,
    /** Čím tenhle telefon potvrzuje (text listu). */
    method: biometricLock.confirmationMethod(),
    confirm: () => {
      setPending(null);
      if (pending !== null) cards.choose(pending.proposal, pending.choice);
    },
    close: () => setPending(null),
  };
}
