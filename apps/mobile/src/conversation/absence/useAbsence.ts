import { useEffect, useRef, useState } from 'react';
import type { ConversationDay } from '@/conversation/conversationSource';
import { COME_BACK_MESSAGE } from './absenceTexts';

/**
 * Nepřítomnost v rozhovoru (#1608): pruh nahoře, dokud ji server hlásí a po konci každého tahu Báry (`endedTurns`) znovu načtený (`absence` dne z #1607). „Ukončit“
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
  // Tahy, jejichž konec už dnešek znovu načetl; tahy z doby před otevřením obrazovky se nepočítají.
  const handled = useRef<Set<string>>(new Set(turns.ended));
  const shown = today?.absence ?? null;

  useEffect(() => {
    const fresh = [...turns.ended].filter((turn) => !handled.current.has(turn));
    if (fresh.length === 0) return;
    fresh.forEach((turn) => handled.current.add(turn));
    // Pruh nic nesleduje, dokud není vidět: nepřítomnost ukončenou napsanou větou (ne tlačítkem) pozná jen znovunačtení po tahu.
    if (shown === null && known === null) return;
    void refreshToday().finally(() => {
      if (known === null || !fresh.some((turn) => !known.has(turn))) return;
      locked.current = false;
      setKnown(null);
    });
  }, [turns.ended, shown, known, refreshToday]);

  const end = async () => {
    if (locked.current) return;
    locked.current = true;
    setKnown(new Set([...turns.ended, ...turns.live]));
    if (!(await send(COME_BACK_MESSAGE))) {
      locked.current = false;
      setKnown(null);
    }
  };

  return { absence: shown, ending: known !== null, end };
}
