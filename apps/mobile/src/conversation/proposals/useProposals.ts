import type { ApiClient } from '@remeslobot/contracts';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { answer } from '../../api/answer';
import { IdempotentWrite } from '../../api/idempotency/IdempotentWrite';
import { rejectionOf } from '../../api/rejection';
import { useServices } from '../../services/ServicesContext';
import { announce } from '../../ui/accessibility/useAnnouncement';
import { isKnownProposal, type ProposalState } from './conversationProposals';
import type { OpenProposal, ProposalChoice, ProposalTarget } from './proposalModule';
import { proposalTexts } from './proposalTexts';

/**
 * Jak často se seznam obnoví, když je aplikace vpředu. Návrh mimo rozhovor (místnost, termín) nemá
 * záznam, takže o něm stream nic neřekne; v pozadí se neobnovuje (`focusManager`).
 */
const PROPOSALS_REFRESH_MS = 30_000;

const IDLE: ProposalState = { busy: null, failure: null, outcome: null };

/** Rozepsané rozhodnutí: opakování téže volby nese stejný klíč, jiná volba je nová akce. */
type PendingChoice = { readonly label: string; readonly write: IdempotentWrite; running: boolean };

/** Co potřebuje řádek rozhovoru, aby kartu návrhu vykreslil. */
export type ProposalCards = {
  readonly stateOf: (proposalId: string) => ProposalState;
  readonly isArriving: (proposalId: string) => boolean;
  readonly choose: (proposal: OpenProposal, choice: ProposalChoice) => void;
};

/** Návrhy firmy `companyId` z API (#170, #556): co čeká na rozhodnutí a kam rozhodnutí jde. Neúspěch vyhodí `Rejection`. */
function apiProposalSource(api: ApiClient, companyId: string) {
  return {
    open: async (): Promise<readonly OpenProposal[]> => (await answer(api.GET('/companies/{company}/proposals', { params: { path: { company: companyId } } }))).proposals,
    target: (proposalId: string): ProposalTarget => {
      const path = { company: companyId, proposal: proposalId };

      return {
        answer: (body, key) => answer(api.POST('/companies/{company}/proposals/{proposal}/answer', { params: { path, header: key }, body: { answer: body } })),
        confirmCancel: (key) => answer(api.POST('/companies/{company}/proposals/{proposal}/confirm-cancel', { params: { path, header: key } })),
      };
    },
  };
}

/**
 * Otevřené návrhy z TanStack Query a rozhodnutí o nich. Klíč cache nese i uživatele: telefon může
 * střídat účty. `newestSeq` je nejnovější záznam rozhovoru (`null`, dokud se nenačte): každý nový
 * záznam může být místo návrhu nebo jeho vyřízení, seznam se proto načte znovu. Klíče a stavy jsou
 * tady, ne v kartě: seznam kartu mimo obrazovku odpojí a opakování musí nést stejný klíč i po návratu.
 * Nic se neopakuje samo a nic nečeká ve frontě (ADR 0043).
 */
export function useProposals(userId: string, companyId: string, newestSeq: number | null) {
  const { api, newUuid } = useServices();
  const client = useQueryClient();
  const source = useMemo(() => apiProposalSource(api, companyId), [api, companyId]);
  const key = useMemo(() => ['proposals', userId, companyId], [userId, companyId]);
  const open = useQuery({ queryKey: key, queryFn: source.open, refetchInterval: PROPOSALS_REFRESH_MS });
  const [states, setStates] = useState<ReadonlyMap<string, ProposalState>>(new Map());
  // Vyřízený návrh ze seznamu serveru zmizí, ale jeho stopa v rozhovoru zůstává.
  const [settled, setSettled] = useState<ReadonlyMap<string, OpenProposal>>(new Map());
  const [opening, setOpening] = useState<ReadonlySet<string> | null>(null);
  if (opening === null && open.data) setOpening(new Set(open.data.map(({ id }) => id)));
  const pending = useRef(new Map<string, PendingChoice>());
  const announced = useRef(new Set<string>());
  const lastSeq = useRef(newestSeq);
  const lastOpen = useRef<readonly OpenProposal[]>([]);

  useEffect(() => {
    const previous = lastSeq.current;
    lastSeq.current = newestSeq;
    if (previous !== null && previous !== newestSeq) void client.invalidateQueries({ queryKey: key });
  }, [client, key, newestSeq]);

  useEffect(() => {
    if (opening === null) return;
    (open.data ?? []).filter((proposal) => !opening.has(proposal.id) && !announced.current.has(proposal.id) && isKnownProposal(proposal)).forEach((proposal) => {
      announced.current.add(proposal.id);
      announce(proposalTexts.arrived[proposal.type]);
    });
  }, [open.data, opening]);

  const update = useCallback((id: string, state: ProposalState) => setStates((current) => new Map(current).set(id, state)), []);

  const settle = useCallback(
    (proposal: OpenProposal, outcome: string) => {
      setSettled((current) => new Map(current).set(proposal.id, proposal));
      update(proposal.id, { ...IDLE, outcome });
      announce(outcome);
    },
    [update],
  );

  // Návrh, který ze seznamu zmizel bez odpovědi odsud, vyřídil někdo jiný: karta to řekne, nezmizí potichu.
  useEffect(() => {
    if (open.data === undefined) return;
    const still = new Set(open.data.map(({ id }) => id));
    lastOpen.current.filter(({ id }) => !still.has(id) && !settled.has(id)).forEach((proposal) => settle(proposal, proposalTexts.alreadyDecided));
    lastOpen.current = open.data;
  }, [open.data, settle, settled]);

  const decide = useCallback(
    async (proposal: OpenProposal, { label, send }: ProposalChoice) => {
      const previous = pending.current.get(proposal.id);
      if (previous?.running) return;
      const choice = previous?.label === label ? previous : { label, write: new IdempotentWrite(newUuid), running: false };
      pending.current.set(proposal.id, choice);
      choice.running = true;
      update(proposal.id, { ...IDLE, busy: label });
      try {
        await choice.write.run((requestKey) => send(source.target(proposal.id), requestKey.headers()));
        settle(proposal, proposalTexts.answered(label));
        void client.invalidateQueries({ queryKey: key });
      } catch (error) {
        const { code, message } = rejectionOf(error);
        if (code === 'already_decided') {
          settle(proposal, proposalTexts.alreadyDecided);
          void client.invalidateQueries({ queryKey: key });
        } else update(proposal.id, { ...IDLE, failure: message });
      } finally {
        choice.running = false;
      }
    },
    [client, key, newUuid, settle, source, update],
  );

  const proposals = useMemo(() => {
    const waiting = (open.data ?? []).filter(({ id }) => !settled.has(id));

    return [...waiting, ...settled.values()].toSorted((a, b) => a.created_at.localeCompare(b.created_at));
  }, [open.data, settled]);

  const cards: ProposalCards = {
    stateOf: (proposalId) => states.get(proposalId) ?? IDLE,
    isArriving: (proposalId) => opening !== null && !opening.has(proposalId),
    choose: (proposal, choice) => void decide(proposal, choice),
  };

  return {
    /** Návrhy k ukázání od nejstaršího, i ty, které se právě vyřídily. */
    proposals,
    cards,
    /** Proč se seznam nenačetl; s poslední známou kopií se neukazuje, obnoví se sám. */
    error: open.data === undefined && open.error ? rejectionOf(open.error).message : null,
  };
}
