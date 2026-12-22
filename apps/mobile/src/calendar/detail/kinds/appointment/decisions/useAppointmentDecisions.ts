import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import { announce } from '@/ui/accessibility/useAnnouncement';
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

type Sent = { readonly card: OpenProposal; readonly option: string };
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
 * Rozhodnutí, které termín nezmění (`handedOver`, „Jiný čas“ #608), detail po odeslání zavře: pokračuje v rozhovoru.
 */
export function useAppointmentDecisions(
  companyId: string,
  appointmentId: string,
  { data, loading, retry }: DrawerRead<AppointmentData>,
  onClose: () => void,
): AppointmentDecisions {
  const client = useQueryClient();
  const online = useOnline();
  const { card, source, key } = useRequestCard(companyId, appointmentId);
  const [sent, setSent] = useState<Sent | null>(null);
  const [late, setLate] = useState(false);
  const lastSent = useRef<Sent | null>(null);
  const { mutate, resetKey, isPending, isSuccess, error } = useIdempotentMutation((requestKey, { decision, card: asked, answer }: Request) =>
    // Uvnitř zápisu, ne v `onSuccess`: detail se během odesílání může zavřít. Výpis se obnoví i po neúspěchu,
    // karta v rozhovoru pak neukazuje, co už neplatí.
    source
      .target(asked)
      .answer(answer, requestKey.headers())
      .then(() => (decision.handedOver === null ? undefined : announce(decision.handedOver)))
      .finally(() => void client.invalidateQueries({ queryKey: key })),
  );

  const waiting = data?.state === 'awaiting_tradesman';
  const answered = sent !== null && !isPending && (card === null || (isSuccess && card.id === sent.card.id));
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
    const next = { card: request.card, option: request.decision.option };
    if (lastSent.current?.card.id !== next.card.id || lastSent.current.option !== next.option) resetKey();
    lastSent.current = next;
    setSent(next);
    mutate(request, request.decision.handedOver === null ? {} : { onSuccess: onClose });
  };

  const working = isPending || settling;
  // Karta po odpovědi z výpisu zmizí dřív, než se změní termín: její tlačítka zatím zůstávají a to ťuknuté pracuje.
  const shown = card ?? (working ? (sent?.card ?? null) : null);
  const buttonOf = (decision: AppointmentDecision): DetailDecision[] => {
    const { option, label, hint, icon, variant } = decision;
    const answer = shown === null ? undefined : answerOf(shown, option);
    if (shown === null || answer === undefined) return [];
    const busy = working && sent?.option === option;

    return [{ label, icon, variant, hint: online ? hint : offlineMessage, busy, disabled: working || !online, onPress: () => choose({ decision, card: shown, answer }) }];
  };
  const failure = isRejection(error) ? (error.successorId === undefined ? error.message : proposalTexts.replaced) : null;
  const gaveUp = settling && late;

  return {
    decisions: !waiting || gaveUp ? [] : appointmentDecisions.flatMap(buttonOf),
    notice: gaveUp ? texts.decisionLate : waiting && !working ? failure : null,
    settled: sent !== null && data !== null && !waiting,
  };
}
