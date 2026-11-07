import type { ReactElement } from 'react';
import { AssistantSentence } from '../../ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '../../ui/conversation/bubble/Bubble';
import type { ConversationBlock } from '../blocks/blockModule';
import { BlockView, isKnownBlock } from '../blocks/conversationBlocks';
import { conversationTexts } from '../conversationTexts';
import type { ConversationDay, ConversationEntry } from '../conversationSource';
import type { Draft } from '../stream/streamHandlers';

/** Řádek rozhovoru na obrazovce; `seq` mají jen uložené záznamy. */
type RowBase = {
  readonly key: string;
  readonly author: ConversationEntry['author'];
  readonly text: string;
  readonly seq?: number;
  /** Tah, do kterého řádek patří; `null` mimo tah. */
  readonly turnId: string | null;
  /** Bára to říká teď, ne při otevření rozhovoru: věta se objevuje po slovech. Vždy jen nejnovější. */
  readonly arriving: boolean;
  /** Víc textu se nečeká a věta může doběhnout; rozepsaná odpověď ze streamu ještě ne. */
  readonly complete: boolean;
  /** Text ze serveru, ne náhled ze streamu: ten může být useknutý, čtečka počká na záznam. */
  readonly final: boolean;
};

/**
 * Řádek s textem se ukáže podle autora; blok (kalendář, návštěvy, #531) jako karta svého druhu.
 * Blok nemá text: Bára ho nečte nahlas ani po slovech, věta o něm je vlastní záznam. `fresh`: blok
 * přišel až po otevření rozhovoru, takže počká na větu svého tahu (`heldBlocks`).
 */
export type BlockRow = RowBase & { readonly view: 'block'; readonly block: ConversationBlock; readonly today: string; readonly fresh: boolean };

export type ConversationRow = (RowBase & { readonly view: ConversationEntry['author'] }) | BlockRow;

type RowView<View extends ConversationRow['view']> = (
  row: Extract<ConversationRow, { view: View }>,
  speaking: boolean,
  onSpoken: (key: string, text: string) => void,
) => ReactElement;

/** Jak vypadá řádek podle pohledu. Nový pohled je nový záznam tady, seznam se podle něj nevětví. */
const rowViews: { readonly [View in ConversationRow['view']]: RowView<View> } = {
  tradesman: ({ text }) => <Bubble kind="toAssistant" text={text} />,
  assistant: ({ key, text, complete }, speaking, onSpoken) => (
    <AssistantSentence
      assistantName={conversationTexts.assistantName}
      text={text}
      spoken={speaking ? { complete, onDone: () => onSpoken(key, text) } : undefined}
    />
  ),
  block: ({ block, today }) => <BlockView block={block} today={today} />,
};

/** Řádek pohledem z registru `rowViews`. */
export function renderRow<View extends ConversationRow['view']>(
  row: Extract<ConversationRow, { view: View }>,
  speaking: boolean,
  onSpoken: (key: string, text: string) => void,
): ReactElement {
  const view: RowView<View> = rowViews[row.view];

  return view(row, speaking, onSpoken);
}

/**
 * Záznamy dne v pořadí na obrazovce. Server ukládá blok dřív než větu (nástroj běží před koncem
 * tahu), ale Bára nejdřív mluví a kartu podá pod větou: blok jde za poslední větu svého tahu.
 */
function sentencesBeforeBlocks(entries: readonly ConversationEntry[]): readonly ConversationEntry[] {
  const lastSentence = new Map<string, number>();
  entries.forEach((entry, index) => {
    if (entry.turn_id !== null && entry.author === 'assistant' && entry.text !== null) lastSentence.set(entry.turn_id, index);
  });
  const placeOf = (entry: ConversationEntry, index: number) => {
    const sentence = entry.turn_id === null || entry.text !== null ? undefined : lastSentence.get(entry.turn_id);

    return sentence !== undefined && sentence > index ? sentence + 0.5 : index;
  };

  return entries
    .map((entry, index) => ({ entry, place: placeOf(entry, index) }))
    .sort((a, b) => a.place - b.place)
    .map(({ entry }) => entry);
}

/**
 * Stránky dnů od nejstaršího po dnešek: věta o změnách nad dneškem, pak záznamy s textem a bloky
 * a nakonec rozepsaná odpověď, pod kterou jdou bloky jejího tahu. Rozepsaná odpověď a její hotový
 * záznam mají stejný klíč (tah a pořadí v něm): je to pořád tatáž věta, která doběhne, ne nový
 * řádek. `settledSeq` je poslední záznam z otevření; co je novější, Bára říká právě teď. Blok
 * dostane dnešek firmy (datum první stránky). Blok druhu, který tahle verze aplikace nezná
 * (novější server), se přeskočí. TODO(#171): karty návrhů. Záznamy bez textu i bloku se do té
 * doby přeskakují, obrazovku neshodí.
 */
export function conversationRows(pages: readonly ConversationDay[], draft: Draft | null, settledSeq: number): readonly ConversationRow[] {
  const inTurn = new Map<string, number>();
  const turnKey = (turnId: string) => {
    const position = inTurn.get(turnId) ?? 0;
    inTurn.set(turnId, position + 1);

    return `${turnId}:${position}`;
  };
  const companyToday = pages[0]?.date ?? '';
  const rowOf = (entry: ConversationEntry, text: string, today: boolean): ConversationRow => ({
    key: entry.turn_id === null ? entry.id : turnKey(entry.turn_id),
    view: entry.author,
    author: entry.author,
    text,
    seq: entry.seq,
    turnId: entry.turn_id,
    arriving: entry.author === 'assistant' && today && entry.seq > settledSeq,
    complete: true,
    final: true,
  });
  // Blok má klíč svého záznamu, ne pořadí v tahu: rozepsaná věta téhož tahu si klíč nechá, i když
  // blok přijde uprostřed psaní.
  const blockRowOf = (entry: ConversationEntry, block: ConversationBlock, today: boolean): ConversationRow => ({
    key: entry.id,
    view: 'block',
    block,
    today: companyToday,
    fresh: today && entry.seq > settledSeq,
    author: entry.author,
    text: '',
    seq: entry.seq,
    turnId: entry.turn_id,
    arriving: false,
    complete: true,
    final: true,
  });
  const entryRows = (entry: ConversationEntry, today: boolean): ConversationRow[] => {
    if (entry.text !== null) return [rowOf(entry, entry.text, today)];

    return entry.block !== null && isKnownBlock(entry.block) ? [blockRowOf(entry, entry.block, today)] : [];
  };
  const days = pages
    .map((day, index) => ({ day, today: index === 0 }))
    .toReversed()
    .flatMap(({ day, today }): ConversationRow[] => [
      ...(day.changes
        ? [{ key: `changes-${day.date}`, view: 'assistant' as const, author: 'assistant' as const, turnId: null, text: day.changes.sentence, arriving: today && day.entries.length === 0, complete: true, final: true }]
        : []),
      ...sentencesBeforeBlocks(day.entries).flatMap((entry) => entryRows(entry, today)),
    ]);

  const belowDraft = (row: ConversationRow) => row.view === 'block' && row.turnId === draft?.turnId;
  const rows: readonly ConversationRow[] = draft
    ? [
        ...days.filter((row) => !belowDraft(row)),
        { key: turnKey(draft.turnId), view: 'assistant', author: 'assistant', turnId: draft.turnId, text: draft.text, arriving: true, complete: draft.closed, final: false },
        ...days.filter(belowDraft),
      ]
    : days;
  const newest = rows.findLastIndex((row) => row.arriving);

  return rows.map((row, index) => (row.arriving && index !== newest ? { ...row, arriving: false } : row));
}
