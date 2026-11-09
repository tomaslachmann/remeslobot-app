import { useCallback, useEffect, useRef } from 'react';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { SupersededProposal } from './useSupersededToday';

/**
 * Proč zmizel návrh, na který ve výpisu nikdo neukazuje. `supersedes_id` míří jen o článek zpět, takže
 * z řetězu Q1→Q2→Q3 výpis o Q1 nic neřekne a odpověď je jen v nahrazených otázkách dneška. „Už
 * vyřízeno.“ platí až po jejich přečtení: když čtení selže, karta zůstává a zkusí se to s další
 * obnovou výpisu (`listRefreshedAt`). Čte se jedno po druhém, co přibude během čtení, přijde na řadu hned po něm.
 */
export function useExplainVanished(
  supersededToday: () => Promise<readonly SupersededProposal[]>,
  conclude: (proposal: OpenProposal, outcome: string) => void,
  listRefreshedAt: number,
) {
  const unexplained = useRef(new Map<string, OpenProposal>());
  const reading = useRef(false);

  const explainWaiting = useCallback(async () => {
    if (reading.current) return;
    reading.current = true;
    try {
      while (unexplained.current.size > 0) {
        const batch = [...unexplained.current.values()];
        const superseded = new Set((await supersededToday()).map(({ proposal_id: proposalId }) => proposalId));
        batch.forEach((proposal) => {
          unexplained.current.delete(proposal.id);
          conclude(proposal, superseded.has(proposal.id) ? proposalTexts.replaced : proposalTexts.alreadyDecided);
        });
      }
    } catch {
      // Návrhy zůstávají v `unexplained`: bez odpovědi se nesmí tvrdit, že je někdo vyřídil.
    } finally {
      reading.current = false;
    }
  }, [conclude, supersededToday]);

  useEffect(() => void explainWaiting(), [explainWaiting, listRefreshedAt]);

  return useCallback(
    (proposals: readonly OpenProposal[]) => {
      proposals.forEach((proposal) => unexplained.current.set(proposal.id, proposal));
      void explainWaiting();
    },
    [explainWaiting],
  );
}
