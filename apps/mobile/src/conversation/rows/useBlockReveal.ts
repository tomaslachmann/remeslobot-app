import { useEffect, useMemo } from 'react';
import { DRAFT_SILENCE_MS } from '../useConversation';
import { heldBlocks } from './blockReveal';
import type { ConversationRow } from './conversationRows';

/**
 * Řádky, které mají být vidět: bez karet, které čekají na větu nebo na konec tahu. Konec tahu oznámí
 * stream, ten ale může spadnout nebo mlčet. Kdo čeká a nic se neděje, po {@link DRAFT_SILENCE_MS}
 * bere tah za skončený: karta nesmí zmizet navždy. Přijde-li věta přece, jde nad ni.
 */
export function useBlockReveal(
  rows: readonly ConversationRow[],
  said: ReadonlyMap<string, string>,
  endedTurns: ReadonlySet<string>,
  endTurn: (turnId: string) => void,
): readonly ConversationRow[] {
  const held = useMemo(() => heldBlocks(rows, said, endedTurns), [rows, said, endedTurns]);
  const shown = useMemo(() => (held.length === 0 ? rows : rows.filter((row) => !held.some((block) => block.key === row.key))), [held, rows]);
  const waiting = [...new Set(held.flatMap(({ turnId }) => turnId ?? []))].join(' ');
  const writing = rows.findLast((row) => !row.final)?.text;

  useEffect(() => {
    if (waiting === '') return undefined;
    const timer = setTimeout(() => waiting.split(' ').forEach(endTurn), DRAFT_SILENCE_MS);

    return () => clearTimeout(timer);
  }, [endTurn, waiting, writing]);

  return shown;
}
