import { useEffect, useRef, useState } from 'react';
import type { ConversationDay } from '@/conversation/conversationSource';
import { COME_BACK_MESSAGE } from './absenceTexts';

/**
 * Nepřítomnost v rozhovoru (#1608): pruh nahoře, dokud ji server hlásí (`absence` dne z #1607). „Ukončit“
 * pošle Báře větu „Už jsem zpátky“ (stejnou cestou jako lišta, `send`) a nepřítomnost ukončí Bára. Tlačítko je
 * vypnuté do konce jejího tahu (`endedTurns` z `useConversation`, konec ohlásí `done` i `error`): tah, který běžel už
 * při klepnutí, se nepočítá. Po konci tahu se dnešek načte znovu: ukončená nepřítomnost pruh smaže, neukončená
 * (Bára se doptala) tlačítko pustí. Zpráva, která neodešla, tlačítko pustí hned. Zámek je `ref`, ne stav: dvě klepnutí
 * v jednom snímku pošlou jednu zprávu.
 */
export function useAbsence(
  today: ConversationDay | undefined,
  turns: { ended: ReadonlySet<string>; live: ReadonlySet<string> },
  send: (text: string) => Promise<boolean>,
  refreshToday: () => Promise<unknown>,
) {
  // Tahy, které při klepnutí už byly vidět (živé i skončené); `null`: nic se neukončuje.
  const [known, setKnown] = useState<ReadonlySet<string> | null>(null);
  const locked = useRef(false);
  const refreshing = useRef(false);
  const answered = known !== null && [...turns.ended].some((turn) => !known.has(turn));

  useEffect(() => {
    if (!answered || refreshing.current) return;
    refreshing.current = true;
    void refreshToday().finally(() => {
      refreshing.current = false;
      locked.current = false;
      setKnown(null);
    });
  }, [answered, refreshToday]);

  const end = async () => {
    if (locked.current) return;
    locked.current = true;
    setKnown(new Set([...turns.ended, ...turns.live]));
    if (!(await send(COME_BACK_MESSAGE))) {
      locked.current = false;
      setKnown(null);
    }
  };

  return { absence: today?.absence ?? null, ending: known !== null, end };
}
