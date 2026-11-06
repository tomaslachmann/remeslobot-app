import type { ReactElement } from 'react';
import { AssistantSentence } from '../../ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '../../ui/conversation/bubble/Bubble';
import { conversationTexts } from '../conversationTexts';
import type { ConversationDay, ConversationEntry } from '../conversationSource';
import type { Draft } from '../stream/streamHandlers';

/** Řádek rozhovoru na obrazovce; `seq` mají jen uložené záznamy. */
export type ConversationRow = {
  readonly key: string;
  readonly author: ConversationEntry['author'];
  readonly text: string;
  readonly seq?: number;
  /** Bára to říká teď, ne při otevření rozhovoru: věta se objevuje po slovech. Vždy jen nejnovější. */
  readonly arriving: boolean;
  /** Víc textu se nečeká a věta může doběhnout; rozepsaná odpověď ze streamu ještě ne. */
  readonly complete: boolean;
  /** Text je opravdu celý: po pádu spojení nebo v tichu je věta useknutá, čtečka ji nečte. */
  readonly final: boolean;
};

/** Jak vypadá řádek podle autora. Nový autor je nový záznam tady, seznam se podle něj nevětví. */
export const rowViews: Record<ConversationEntry['author'], (row: ConversationRow, speaking: boolean, onSpoken: (key: string, text: string) => void) => ReactElement> = {
  tradesman: ({ text }) => <Bubble kind="toAssistant" text={text} />,
  assistant: ({ key, text, complete }, speaking, onSpoken) => (
    <AssistantSentence
      assistantName={conversationTexts.assistantName}
      text={text}
      spoken={speaking ? { complete, onDone: () => onSpoken(key, text) } : undefined}
    />
  ),
};

/**
 * Stránky dnů od nejstaršího po dnešek: věta o změnách nad dneškem, pak záznamy s textem a nakonec
 * rozepsaná odpověď. Rozepsaná odpověď a její hotový záznam mají stejný klíč (tah a pořadí v něm):
 * je to pořád tatáž věta, která doběhne, ne nový řádek. `settledSeq` je poslední záznam z otevření;
 * co je novější, Bára říká právě teď. TODO(#531): bloky kalendáře a návštěv. TODO(#171): karty
 * návrhů. Záznamy bez textu se do té doby přeskakují, obrazovku neshodí.
 */
export function conversationRows(pages: readonly ConversationDay[], draft: Draft | null, settledSeq: number): readonly ConversationRow[] {
  const inTurn = new Map<string, number>();
  const turnKey = (turnId: string) => {
    const position = inTurn.get(turnId) ?? 0;
    inTurn.set(turnId, position + 1);

    return `${turnId}:${position}`;
  };
  const rowOf = (entry: ConversationEntry, text: string, today: boolean): ConversationRow => ({
    key: entry.turn_id === null ? entry.id : turnKey(entry.turn_id),
    author: entry.author,
    text,
    seq: entry.seq,
    arriving: entry.author === 'assistant' && today && entry.seq > settledSeq,
    complete: true,
    final: true,
  });
  const days = pages
    .map((day, index) => ({ day, today: index === 0 }))
    .toReversed()
    .flatMap(({ day, today }): ConversationRow[] => [
      ...(day.changes
        ? [{ key: `changes-${day.date}`, author: 'assistant' as const, text: day.changes.sentence, arriving: today && day.entries.length === 0, complete: true, final: true }]
        : []),
      ...day.entries.flatMap((entry) => (entry.text === null ? [] : [rowOf(entry, entry.text, today)])),
    ]);

  const rows: readonly ConversationRow[] = draft
    ? [...days, { key: turnKey(draft.turnId), author: 'assistant', text: draft.text, arriving: true, complete: draft.closed || draft.stalled, final: draft.closed }]
    : days;
  const newest = rows.findLastIndex((row) => row.arriving);

  return rows.map((row, index) => (row.arriving && index !== newest ? { ...row, arriving: false } : row));
}
