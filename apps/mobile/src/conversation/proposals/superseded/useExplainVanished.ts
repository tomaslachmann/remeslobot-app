import { useCallback, useEffect, useRef } from 'react';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { faceOf } from '@/conversation/proposals/conversationProposals';
import type { ReaderGender } from '@/session/useReaderGender';
import type { DayTraces, DecidedProposal } from './useSupersededToday';

export function choiceLabel(proposal: OpenProposal, said: Record<string, unknown>, reader: ReaderGender): string | undefined {
  const face = faceOf(proposal, reader);
  const choices = [...(face?.approval ? [face.approval] : []), ...(face?.replies ?? [])];

  return choices.find(({ answer }) => {
    const sent = Object.entries(answer ?? {});

    return sent.length > 0 && sent.length === Object.keys(said).length && sent.every(([key, value]) => said[key] === value);
  })?.label;
}

/**
 * Stopa karty, kterou vyřídil řemeslník sám a která zmizela z výpisu (#1811): stejná věta jako po ťuknutí, „Tvoje odpověď:
 * <popisek volby>“, když kartu vyřídil větou nebo dohodou. Volba je ta, jejíž odpověď server uložil (výběr dělá
 * modul druhu, `faceOf`); vlastní slova bez volby říká tak, jak je napsal. Dohoda neodpovídala on: má vlastní větu.
 * `null`: server o kartě nic neví nebo odpověď nepoznáme, platí „Už vyřízeno.“.
 */
function decidedOutcome(proposal: OpenProposal, decision: DecidedProposal | undefined, reader: ReaderGender): string | null {
  if (decision === undefined) return null;
  if (decision.answered_via === 'agreement') return proposalTexts.byAgreement;
  const said = decision.answer as Record<string, unknown>;
  const chosen = choiceLabel(proposal, said, reader);
  const words = [said['option'], said['text']].find((value) => typeof value === 'string');
  const label = chosen ?? (typeof words === 'string' ? words : undefined);

  return label === undefined ? null : proposalTexts.answered(label);
}

/**
 * Proč zmizel návrh, na který ve výpisu nikdo neukazuje. `supersedes_id` míří jen o článek zpět, takže
 * z řetězu Q1→Q2→Q3 výpis o Q1 nic neřekne a odpověď je jen v nahrazených otázkách dneška. „Už
 * vyřízeno.“ platí až po jejich přečtení: když čtení selže, karta zůstává a zkusí se to s další
 * obnovou výpisu (`listRefreshedAt`). Čte se jedno po druhém, co přibude během čtení, přijde na řadu hned po něm.
 * Kartu vyřízenou řemeslníkem popíše {@link decidedOutcome}. `otherwise`: co říct, když o ní server nic neví; `null` nechá kartu, jak je.
 * `awaitOutcome`: vyřízená karta, jejíž provedení ještě běží (`outcome: null`, např. schválená na druhém telefonu), čeká
 * na výsledek s kartami vyřízenými odsud, ať doklad (#1508) přibude bez restartu.
 */
export function useExplainVanished(
  supersededToday: () => Promise<DayTraces>,
  conclude: (proposal: OpenProposal, outcome: string) => void,
  listRefreshedAt: number,
  awaitOutcome: (proposalId: string) => void,
  reader: ReaderGender = null,
) {
  const unexplained = useRef(new Map<string, { readonly proposal: OpenProposal; readonly otherwise: string | null }>());
  const reading = useRef(false);

  const explainWaiting = useCallback(async () => {
    if (reading.current) return;
    reading.current = true;
    try {
      while (unexplained.current.size > 0) {
        const batch = [...unexplained.current.values()];
        const traces = await supersededToday();
        const superseded = new Set(traces.superseded.map(({ proposal_id: proposalId }) => proposalId));
        const decided = new Map(traces.decided.map((decision) => [decision.proposal_id, decision]));
        batch.forEach(({ proposal, otherwise }) => {
          unexplained.current.delete(proposal.id);
          if (decided.get(proposal.id)?.outcome === null) awaitOutcome(proposal.id);
          const outcome = superseded.has(proposal.id) ? proposalTexts.replaced : otherwise === null ? null : (decidedOutcome(proposal, decided.get(proposal.id), reader) ?? otherwise);
          if (outcome !== null) conclude(proposal, outcome);
        });
      }
    } catch {
      // Návrhy zůstávají v `unexplained`: bez odpovědi se nesmí tvrdit, že je někdo vyřídil.
    } finally {
      reading.current = false;
    }
  }, [awaitOutcome, conclude, reader, supersededToday]);

  useEffect(() => void explainWaiting(), [explainWaiting, listRefreshedAt]);

  return useCallback(
    (proposals: readonly OpenProposal[], otherwise: string | null = proposalTexts.alreadyDecided) => {
      proposals.forEach((proposal) => unexplained.current.set(proposal.id, { proposal, otherwise }));
      void explainWaiting();
    },
    [explainWaiting],
  );
}
