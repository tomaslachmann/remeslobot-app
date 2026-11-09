import { useEffect, useMemo, useState } from 'react';
import { DRAFT_SILENCE_MS } from '@/conversation/useConversation';
import { awaitedTurns, cardsToAnnounce, heldCards, justRevealed, seenLimit } from './cardReveal';
import type { CardRow, ConversationRow } from './conversationRows';

type CardReveal = {
  /** Řádky, které mají být vidět: bez držených karet. */
  readonly rows: readonly ConversationRow[];
  /** Nejnovější záznam, který se smí nahlásit jako viděný. */
  readonly seenLimit: number;
  /** Karty, které má ohlásit čtečka. */
  readonly announcedCards: readonly CardRow[];
};

/**
 * Co je z karet právě vidět (pravidla v `cardReveal`). Konec tahu oznámí stream (`endedTurns`), ten
 * ale může spadnout nebo mlčet a záznam věty po něm přijít nemusí. Kdo čeká a nic se neděje, po
 * {@link DRAFT_SILENCE_MS} bere tah za zmlklý: karta nesmí zmizet navždy. Přijde-li věta přece, jde
 * nad ni. Co jednou prošlo, se pamatuje ve stavu: pozdější věta už ukázanou kartu neschová. Tah, jehož
 * přemýšlení se přehrává (`playingTurn`), nezmlkl: přehrávání může trvat déle než ticho.
 */
export function useCardReveal(rows: readonly ConversationRow[], said: ReadonlyMap<string, string>, endedTurns: ReadonlySet<string>, playingTurn: string | null): CardReveal {
  const [silentTurns, setSilentTurns] = useState<ReadonlySet<string>>(new Set());
  const [revealed, setRevealed] = useState<ReadonlySet<string>>(new Set());
  const overTurns = useMemo(() => new Set([...endedTurns, ...silentTurns]), [endedTurns, silentTurns]);
  const held = useMemo(() => heldCards(rows, said, overTurns, revealed), [overTurns, revealed, rows, said]);
  const passed = justRevealed(rows, held, revealed);
  // Stav odvozený z předchozího vykreslení: React vykreslí znovu hned, ještě před potomky.
  if (passed.length > 0) setRevealed(new Set([...revealed, ...passed]));
  const shown = useMemo(() => (held.length === 0 ? rows : rows.filter((row) => !held.some((card) => card.key === row.key))), [held, rows]);
  const announcedCards = useMemo(() => cardsToAnnounce(shown, silentTurns), [shown, silentTurns]);
  const waiting = awaitedTurns(rows, held, silentTurns)
    .filter((turnId) => turnId !== playingTurn)
    .join(' ');
  const writing = rows.findLast((row) => !row.final)?.text;

  useEffect(() => {
    if (waiting === '') return undefined;
    const timer = setTimeout(() => setSilentTurns((current) => new Set([...current, ...waiting.split(' ')])), DRAFT_SILENCE_MS);

    return () => clearTimeout(timer);
  }, [waiting, writing]);

  return { rows: shown, seenLimit: seenLimit(held), announcedCards };
}
