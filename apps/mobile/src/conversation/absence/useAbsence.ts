import { useEffect, useRef, useState } from 'react';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import { COME_BACK_MESSAGE } from './absenceTexts';

/**
 * Nepřítomnost v rozhovoru (#1608): pruh nahoře, dokud ji server hlásí (`absence` dne z #1607). „Ukončit“
 * pošle Báře větu „Už jsem zpátky“ (stejnou cestou jako lišta, `send`) a nepřítomnost ukončí Bára; do její odpovědi je
 * tlačítko vypnuté, ať neodejde druhá zpráva. Po odpovědi se dnešek načte znovu: ukončená nepřítomnost
 * pruh smaže, neukončená (Bára se třeba doptala) tlačítko zase pustí. Zpráva, která neodešla, tlačítko pustí hned.
 */
export function useAbsence(today: ConversationDay | undefined, send: (text: string) => Promise<boolean>, refreshToday: () => Promise<unknown>) {
  const [waitingFor, setWaitingFor] = useState<number | null>(null);
  const refreshing = useRef(false);
  const entries: readonly ConversationEntry[] = today?.entries ?? [];
  const newestAnswer = entries.findLast((entry) => entry.author === 'assistant')?.seq ?? 0;

  useEffect(() => {
    if (waitingFor === null || newestAnswer <= waitingFor || refreshing.current) return;
    refreshing.current = true;
    void refreshToday().finally(() => {
      refreshing.current = false;
      setWaitingFor(null);
    });
  }, [newestAnswer, refreshToday, waitingFor]);

  const end = async () => {
    if (waitingFor !== null) return;
    setWaitingFor(newestAnswer);
    if (!(await send(COME_BACK_MESSAGE))) setWaitingFor(null);
  };

  return { absence: today?.absence ?? null, ending: waitingFor !== null, end };
}
