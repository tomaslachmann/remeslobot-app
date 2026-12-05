import { useState } from 'react';
import type { OpenProposal, ProposalApproval, ProposalChoice } from '@/conversation/proposals/proposalModule';
import type { ProposalCards } from '@/conversation/proposals/useProposals';

type Pending = { readonly proposal: OpenProposal; readonly choice: ProposalChoice };

const isSigned = (choice: ProposalChoice): boolean => (choice as ProposalApproval).signed === true;

/**
 * Volba, která odejde s podpisem zařízení (#1784), se nevybere hned: nejdřív potvrzovací list.
 * `cards` jsou karty s tímhle krokem navíc; ostatní volby jdou rovnou. `confirm` volbu z listu
 * vybere, `close` list zavře a nic neodešle. Neúspěch podpisu i odmítnutí serveru ukáže karta.
 */
export function useSignatureConfirmation(cards: ProposalCards) {
  const [pending, setPending] = useState<Pending | null>(null);

  return {
    cards: { ...cards, choose: (proposal, choice) => (isSigned(choice) ? setPending({ proposal, choice }) : cards.choose(proposal, choice)) } satisfies ProposalCards,
    /** Návrh, jehož list je otevřený. */
    pending: pending?.proposal ?? null,
    confirm: () => {
      setPending(null);
      if (pending !== null) cards.choose(pending.proposal, pending.choice);
    },
    close: () => setPending(null),
  };
}
