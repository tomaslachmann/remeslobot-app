import type { ApiClient } from '@remeslobot/contracts';
import { answer } from '../../api/answer';
import type { OpenProposal, ProposalTarget } from './proposalModule';

/** Odkud se návrhy čtou a kam jde rozhodnutí. Neúspěch vyhodí `Rejection`. */
export type ProposalSource = {
  /** Návrhy, které čekají na rozhodnutí, od nejstaršího. */
  readonly open: () => Promise<readonly OpenProposal[]>;
  readonly target: (proposalId: string) => ProposalTarget;
};

/** Klíč výpisu návrhů v cache. Nese i uživatele: telefon může střídat účty. */
export const proposalsKey = (userId: string, companyId: string) => ['proposals', userId, companyId];

/** Návrhy firmy `companyId` z API (#170, #556). */
export function apiProposalSource(api: ApiClient, companyId: string): ProposalSource {
  return {
    open: async () => (await answer(api.GET('/companies/{company}/proposals', { params: { path: { company: companyId } } }))).proposals,
    target: (proposalId) => {
      const path = { company: companyId, proposal: proposalId };

      return {
        answer: (body, key) => answer(api.POST('/companies/{company}/proposals/{proposal}/answer', { params: { path, header: key }, body: { answer: body } })),
        confirmCancel: (key) => answer(api.POST('/companies/{company}/proposals/{proposal}/confirm-cancel', { params: { path, header: key } })),
      };
    },
  };
}
