import { useCallback, useEffect, useRef, useState } from 'react';
import { AppState } from 'react-native';
import { faceOf } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { isSigned } from '@/conversation/proposals/signature/useSignatureConfirmation';
import { useServices } from '@/services/ServicesContext';
import type { ReaderGender } from '@/session/useReaderGender';

const NONE: ReadonlySet<string> = new Set();

/**
 * Karty, o jejichž podpis server požádal (zpráva streamu `signature_requested`, #1810), dokud je aplikace
 * na popředí v rozhovoru: `note` se zavolá po obnově výpisu karet a žádost zapíše jen tehdy. Zpráva, která
 * dorazí s aplikací v pozadí nebo s rozhovorem překrytým místností, se zahodí: karta čeká a ukazuje to sama.
 * Odchod z popředí (pozadí, místnost přes rozhovor) zapsané žádosti zruší, po návratu se list sám neotevře; přechodný stav `inactive` (dotaz na obličej) ne.
 */
export function useSignatureSignals(focused: boolean) {
  const [wanted, setWanted] = useState<ReadonlySet<string>>(NONE);
  const [active, setActive] = useState(AppState.currentState === 'active');
  const inView = useRef(focused);

  useEffect(() => {
    inView.current = focused;
    if (!focused) setWanted(NONE);
  }, [focused]);

  useEffect(() => {
    // `inactive` (iOS, dotaz na obličej, přepínač aplikací) žádosti nechává: po podpisu první karty se otevře list druhé.
    // Z popředí je jen `background`.
    const subscription = AppState.addEventListener('change', (status) => {
      setActive(status === 'active');
      if (status === 'background') setWanted(NONE);
    });

    return () => subscription.remove();
  }, []);

  const note = useCallback((proposalId: string) => {
    if (AppState.currentState === 'active' && inView.current) setWanted((current) => (current.has(proposalId) ? current : new Set(current).add(proposalId)));
  }, []);
  const done = useCallback((proposalId: string) => setWanted((current) => new Set([...current].filter((id) => id !== proposalId))), []);

  return { wanted, active, note, done };
}

type Prompt = {
  readonly signals: ReturnType<typeof useSignatureSignals>;
  /** Otevřené návrhy z výpisu: žádost o podpis se čte z nich. */
  readonly proposals: readonly OpenProposal[];
  /** Volba schválení jde stejnou cestou jako ťuknutí: `useSignatureConfirmation` otevře list. */
  readonly choose: (proposal: OpenProposal, choice: ProposalChoice) => void;
  /** Karta, jejíž list je už otevřený: druhý se nad něj neotevírá. */
  readonly pending: OpenProposal | null;
  readonly reader: ReaderGender;
  readonly focused: boolean;
};

/**
 * Otevře potvrzovací list s podpisem pro kartu, o kterou server požádal (#1811). Jen karta, kterou
 * obnovený výpis ukazuje se `signature_request`, a jen její schvalující volba s podpisem; na telefonu,
 * který podepisovat neumí, se nic neotevírá. Pro tutéž žádost (`requested_at`) se list otevře nejvýš
 * jednou: po zavření karta čeká a schválit jde ťuknutím, nová žádost list otevře znovu.
 */
export function useSignaturePrompt({ signals, proposals, choose, pending, reader, focused }: Prompt) {
  const { signer } = useServices();
  const prompted = useRef(new Map<string, string>());
  const { wanted, active, done } = signals;

  useEffect(() => {
    if (!focused || pending !== null || !signer.supported || !active) return;
    for (const proposalId of wanted) {
      const proposal = proposals.find(({ id }) => id === proposalId);
      const request = proposal?.signature_request;
      if (proposal === undefined || request === undefined) continue;
      done(proposalId);
      const approval = faceOf(proposal, reader)?.approval ;
      if (approval === undefined || !isSigned(approval) || prompted.current.get(proposalId) === request.requested_at) continue;
      prompted.current.set(proposalId, request.requested_at);
      choose(proposal, approval);

      return;
    }
  }, [active, choose, done, focused, pending, proposals, reader, signer.supported, wanted]);
}
