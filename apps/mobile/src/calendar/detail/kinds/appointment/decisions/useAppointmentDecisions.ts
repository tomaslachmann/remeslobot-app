import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure, type Rejection } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import { announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { DetailDecision, DetailNotice } from '../../../DetailSheet';
import type { AppointmentData } from '../appointmentContent';
import type { AppointmentDecision } from './appointmentDecision';
import { appointmentDecisions } from './appointmentDecisions';
import { answerOf, useRequestCard } from './useRequestCard';

/** Za jak dlouho po odpovědi se termín čte znovu: server rozhodnutí provádí na pozadí, většinou hned. */
const REREAD_MS = 1_000;
/** Jak dlouho detail čeká, než se rozhodnutí v termínu ukáže; pak řekne, kde to řemeslník uvidí. */
const SETTLE_LIMIT_MS = 15_000;

type Sent = { readonly card: OpenProposal; readonly decision: AppointmentDecision };
type Request = { readonly decision: AppointmentDecision; readonly card: OpenProposal; readonly answer: ProposalAnswer };

/** Proč rozhodnutí neprošlo: nahrazená karta, karta vyřízená nebo stažená jinde, jinak věta serveru či výpadku sítě. */
const reasonOf = ({ code, message, successorId }: Rejection, decision: AppointmentDecision | undefined): string => {
  if (successorId !== undefined) return proposalTexts.replaced;

  return code === 'already_decided' && decision !== undefined ? decision.rejected : message;
};

export type AppointmentDecisions = {
  /** Tlačítka rozhodnutí; prázdné, když o termínu žádná karta nečeká. */
  readonly decisions: readonly DetailDecision[];
  /** Proč rozhodnutí neprošlo, že se v termínu zatím neukázalo, nebo že je předané Báře; jinak `null`. */
  readonly notice: DetailNotice | null;
  /** Rozhodnutí odsud se v termínu už ukázalo: čtečka řekne nový stav. */
  readonly settled: boolean;
};

/**
 * Rozhodnutí o termínu z jeho detailu (#607): odpověď na kartu žádosti o termín, stejná jako ťuknutí na ni v rozhovoru
 * (týž výpis, `answer` i příkaz na serveru), nic vlastního. Opakování po výpadku nese stejný klíč, jiná volba nebo karta
 * je nová akce (ADR 0043). Server příkaz provede na pozadí, detail se proto po odpovědi čte znovu, dokud termín
 * na řemeslníka čeká; do té doby tlačítko pracuje. Totéž po výpadku, po kterém karta zmizela: odpověď mohla dorazit.
 * Odmítnutí nic neprovedlo: detail hned řekne proč. Po každém neúspěchu termín přečte jednou znovu (zákazník ho mohl
 * v portálu přesunout).
 * Rozhodnutí, které termín samo nezmění (`handedOver`, „Jiný čas“ #608), na termín nečeká: detail po odeslání zůstane
 * otevřený a místo tlačítek řekne, že pokračuje Bára v rozhovoru. Věty o výsledku dodá modul rozhodnutí. Neúspěch, který
 * přijde až po ručním zavření detailu, řekne aspoň čtečka.
 */
export function useAppointmentDecisions(companyId: string, appointmentId: string, { data, loading, retry }: DrawerRead<AppointmentData>): AppointmentDecisions {
  const client = useQueryClient();
  const online = useOnline();
  const assistant = useAssistant();
  const { card, source, key } = useRequestCard(companyId, appointmentId);
  const [sent, setSent] = useState<Sent | null>(null);
  const [late, setLate] = useState(false);
  const lastSent = useRef<Sent | null>(null);
  // Odpověď běží: `isPending` se do tlačítek promítne až o chvíli později a ťuknutí na druhé tlačítko by přepsalo, co odešlo.
  const answering = useRef(false);
  const attached = useRef(true);
  useEffect(() => {
    attached.current = true;

    return () => {
      attached.current = false;
    };
  }, []);
  const { mutate, resetKey, isPending, isSuccess, error } = useIdempotentMutation((requestKey, { decision, card: asked, answer }: Request) =>
    // Uvnitř zápisu, ne v `onSuccess`: detail se během odesílání může zavřít. Výpis se obnoví i po neúspěchu,
    // karta v rozhovoru pak neukazuje, co už neplatí.
    source
      .target(asked)
      .answer(answer, requestKey.headers())
      // Klidný proužek se sám neohlašuje; ve frontě, protože ťuknuté tlačítko zmizí a čtečka přesune fokus.
      .then(() => (decision.handedOver === null ? undefined : announceAfterSpeech(forAssistant(decision.handedOver, assistant))))
      .catch((failure: unknown) => {
        // TODO(#604): neúspěch po ručním zavření detailu řekne jen čtečka. Pro oko zůstává čekající karta v rozhovoru;
        // věta u ní potřebuje, aby stav karty (`failure` v `useProposals`) šel nastavit i odsud.
        if (!attached.current && isRejection(failure)) announceAfterSpeech(isTemporaryFailure(failure) ? decision.unseen : reasonOf(failure, decision));
        retry();
        throw failure;
      })
      .finally(() => {
        answering.current = false;
        void client.invalidateQueries({ queryKey: key });
      }),
  );

  const waiting = data?.state === 'awaiting_tradesman';
  const maybeDone = isSuccess || isTemporaryFailure(error);
  const answered = waiting && sent !== null && !isPending && ((card === null && maybeDone) || (isSuccess && card?.id === sent.card.id));
  // Předané rozhodnutí se v termínu neukáže, detail na něj nečeká a rovnou řekne, že je u Báry, nebo že po výpadku mohlo dorazit.
  const handedOver = answered && sent.decision.handedOver !== null ? forAssistant(sent.decision.handedOver, assistant) : null;
  const settling = answered && handedOver === null;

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
    if (answering.current) return;
    answering.current = true;
    const next = { card: request.card, decision: request.decision };
    if (lastSent.current?.card.id !== next.card.id || lastSent.current.decision !== next.decision) resetKey();
    lastSent.current = next;
    setSent(next);
    mutate(request);
  };

  const working = isPending || settling;
  // Karta po odpovědi z výpisu zmizí dřív, než se změní termín: její tlačítka zatím zůstávají a to ťuknuté pracuje.
  const shown = card ?? (working ? (sent?.card ?? null) : null);
  const buttonOf = (decision: AppointmentDecision): DetailDecision[] => {
    const { option, label, hint, icon, variant } = decision;
    const answer = shown === null ? undefined : answerOf(shown, option);
    if (shown === null || answer === undefined) return [];
    const busy = working && sent?.decision === decision;

    // Ťuknuté tlačítko blokuje `busy`; `disabled` by ho zbledlo.
    return [{ label, icon, variant, hint: online ? forAssistant(hint, assistant) : offlineMessage, busy, disabled: !online || (working && !busy), onPress: () => choose({ decision, card: shown, answer }) }];
  };
  const failure = isRejection(error) ? reasonOf(error, sent?.decision) : null;
  const warning = (message: string | null): DetailNotice | null => (message === null ? null : { kind: 'warning', message });
  const outcome = (): DetailNotice | null => {
    if (handedOver !== null && isSuccess) return { kind: 'info', message: handedOver };
    if (handedOver !== null || (settling && late)) return warning(sent?.decision.unseen ?? null);

    return null;
  };
  const concluded = outcome();

  return {
    decisions: !waiting || concluded !== null ? [] : appointmentDecisions.flatMap(buttonOf),
    notice: concluded ?? (waiting && !working ? warning(failure) : null),
    settled: sent !== null && data !== null && !waiting,
  };
}
