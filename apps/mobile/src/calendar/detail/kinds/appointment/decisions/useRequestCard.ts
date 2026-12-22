import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { sameId } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { apiProposalSource, proposalsKey, type ProposalSource } from '@/conversation/proposals/proposalSource';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';

/** Čeká karta `proposal` na rozhodnutí právě o termínu `appointmentId` (žádost o termín)? */
const asksAbout = ({ type, payload }: OpenProposal, appointmentId: string): boolean =>
  type === 'question' && 'kind' in payload && payload.kind === 'appointment_request' && 'appointment_id' in payload && sameId(payload.appointment_id, appointmentId);

/** Odpověď karty pro možnost `option` přesně tak, jak přišla z výpisu; `undefined`, když ji karta nenabízí. */
export const answerOf = (card: OpenProposal, option: string): ProposalAnswer | undefined => card.answer_options.find((answer) => answer['option'] === option);

type RequestCard = {
  /** Otevřená karta žádosti o termín; `null`, dokud se výpis nenačte nebo když o termínu žádná nečeká. */
  readonly card: OpenProposal | null;
  readonly source: ProposalSource;
  /** Klíč výpisu návrhů, společný s rozhovorem. */
  readonly key: readonly string[];
};

/**
 * Karta žádosti o termín `appointmentId` z výpisu návrhů firmy, který má v cache i rozhovor pod detailem: odpověď
 * z detailu je odpověď na tutéž kartu, takže se v rozhovoru složí do stopy sama. Nejnovější, kdyby jich bylo víc.
 */
export function useRequestCard(companyId: string, appointmentId: string): RequestCard {
  const { api, signer, signingKey, sha256Hex, biometricLock } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const source = useMemo(() => apiProposalSource(api, companyId, { signer, signingKey, sha256Hex, biometricLock }), [api, companyId, signer, signingKey, sha256Hex, biometricLock]);
  const key = useMemo(() => proposalsKey(userId ?? '', companyId), [companyId, userId]);
  const open = useQuery({ queryKey: key, queryFn: source.open, enabled: userId !== null });
  const cards = (open.data ?? []).filter((proposal) => asksAbout(proposal, appointmentId));

  return { card: cards[cards.length - 1] ?? null, source, key };
}
