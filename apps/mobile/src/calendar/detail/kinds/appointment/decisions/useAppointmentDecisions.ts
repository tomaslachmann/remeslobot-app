import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import { calendarDetailTexts as texts } from '../../../calendarDetailTexts';
import type { DetailDecision } from '../../../DetailSheet';
import type { AppointmentData } from '../appointmentContent';
import type { AppointmentDecision } from './appointmentDecision';
import { appointmentDecisions } from './appointmentDecisions';
import { answerOf, useRequestCard } from './useRequestCard';

/** Za jak dlouho po odpovědi se termín čte znovu: server rozhodnutí provádí na pozadí, většinou hned. */
const REREAD_MS = 1_000;
/** Jak dlouho detail čeká, než se rozhodnutí v termínu ukáže; pak řekne, kde to řemeslník uvidí. */
const SETTLE_LIMIT_MS = 15_000;

type Sent = { readonly card: string; readonly option: string };
type Request = { readonly decision: AppointmentDecision; readonly card: OpenProposal; readonly answer: ProposalAnswer };

export type AppointmentDecisions = {
  /** Tlačítka rozhodnutí; prázdné, když o termínu žádná karta nečeká. */
  readonly decisions: readonly DetailDecision[];
  /** Proč rozhodnutí neprošlo, nebo že se v termínu zatím neukázalo; jinak `null`. */
  readonly notice: string | null;
  /** Rozhodnutí odsud se v termínu už ukázalo: čtečka řekne nový stav. */
  readonly settled: boolean;
};

/**
 * Rozhodnutí o termínu z jeho detailu (#607): odpověď na kartu žádosti o termín, stejná jako ťuknutí na ni v rozhovoru
 * (týž výpis, `answer` i příkaz na serveru), nic vlastního. Opakování po výpadku nese stejný klíč, jiná volba nebo karta
 * je nová akce (ADR 0043). Server příkaz provede na pozadí, detail se proto po odpovědi čte znovu, dokud termín
 * na řemeslníka čeká; do té doby tlačítko pracuje. Kartu, kterou mezitím vyřídil někdo jiný, bere stejně.
 */
export function useAppointmentDecisions(companyId: string, appointmentId: string, { data, loading, retry }: DrawerRead<AppointmentData>): AppointmentDecisions {
  const client = useQueryClient();
  const online = useOnline();
  const { card, source, key } = useRequestCard(companyId, appointmentId);
  const [sent, setSent] = useState<Sent | null>(null);
  const [late, setLate] = useState(false);
  const lastSent = useRef<Sent | null>(null);
  const { mutate, resetKey, isPending, isSuccess, error } = useIdempotentMutation((requestKey, { card: asked, answer }: Request) =>
    // Výpis se obnoví i po zavření detailu a po neúspěchu: karta v rozhovoru pak neukazuje, co už neplatí.
    source.target(asked).answer(answer, requestKey.headers()).finally(() => void client.invalidateQueries({ queryKey: key })),
  );

  const waiting = data?.state === 'awaiting_tradesman';
  const answered = sent !== null && !isPending && (card === null || (isSuccess && card.id === sent.card));
  const settling = waiting && answered;

  useEffect(() => {
    if (!settling || late || loading) return;
    const timer = setTimeout(retry, REREAD_MS);

    return () => clearTimeout(timer);
  }, [late, loading, retry, settling]);

  useEffect(() => {
    if (!settling) return setLate(false);
    const timer = setTimeout(() => setLate(true), SETTLE_LIMIT_MS);

    return () => clearTimeout(timer);
  }, [settling]);

  const choose = (request: Request) => {
    const next = { card: request.card.id, option: request.decision.option };
    if (lastSent.current?.card !== next.card || lastSent.current.option !== next.option) resetKey();
    lastSent.current = next;
    setSent(next);
    mutate(request);
  };

  const working = isPending || settling;
  const buttonOf = (decision: AppointmentDecision): DetailDecision[] => {
    const { option, label, hint, icon, variant } = decision;
    const answer = card === null ? undefined : answerOf(card, option);
    const request = card === null || answer === undefined ? null : { decision, card, answer };
    // Karta po odpovědi z výpisu zmizí dřív, než se změní termín: tlačítko zatím zůstává a pracuje.
    const busy = working && sent?.option === option;
    if (request === null && !busy) return [];

    return [{ label, icon, variant, hint: online ? hint : offlineMessage, busy, disabled: working || !online, onPress: () => (request === null ? undefined : choose(request)) }];
  };
  const failure = isRejection(error) ? (error.successorId === undefined ? error.message : proposalTexts.replaced) : null;
  const gaveUp = settling && late;

  return {
    decisions: !waiting || gaveUp ? [] : appointmentDecisions.flatMap(buttonOf),
    notice: gaveUp ? texts.decisionLate : waiting && !working ? failure : null,
    settled: sent !== null && data !== null && !waiting,
  };
}
