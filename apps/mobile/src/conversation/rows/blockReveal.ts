import type { BlockRow, ConversationRow } from './conversationRows';

/**
 * Které karty jsou držené a které už jsou vidět. Jediné místo s touhle odpovědí: řádky seznamu,
 * ohlášení čtečky i hlášení Minule ji jen čtou (`useBlockReveal`).
 */

/** Bára větu právě říká: objevuje se po slovech a ještě nedoběhla. */
export const isSpeaking = (row: ConversationRow, said: ReadonlyMap<string, string>) => row.arriving && said.get(row.key) !== row.text.trim();

const sentenceOf = ({ turnId }: BlockRow, rows: readonly ConversationRow[]) => rows.findLast((row) => row.view === 'assistant' && row.turnId === turnId);

const isFreshBlock = (row: ConversationRow): row is BlockRow => row.view === 'block' && row.fresh;

/**
 * Karta až po větě (rozhodnutí zakladatele k #594): nová karta čeká, dokud Bára nedořekne větu
 * svého tahu, a když věta nepřijde vůbec, do konce tahu. Karta z otevření rozhovoru nečeká,
 * stejně jako blok mimo tah: ten nemá na co čekat.
 */
function isHeld(block: BlockRow, rows: readonly ConversationRow[], said: ReadonlyMap<string, string>, overTurns: ReadonlySet<string>): boolean {
  if (!block.fresh || block.turnId === null) return false;
  const sentence = sentenceOf(block, rows);
  if (sentence && isSpeaking(sentence, said)) return true;

  return sentence?.final !== true && !overTurns.has(block.turnId);
}

/** Karty, které ještě nemají být vidět. Odhalení je jednosměrné: co jednou prošlo (`revealed`), se znovu neschová. */
export const heldBlocks = (
  rows: readonly ConversationRow[],
  said: ReadonlyMap<string, string>,
  overTurns: ReadonlySet<string>,
  revealed: ReadonlySet<string> = new Set(),
): readonly BlockRow[] => rows.filter((row): row is BlockRow => row.view === 'block' && !revealed.has(row.key) && isHeld(row, rows, said, overTurns));

/** Nové karty, které právě prošly: nejsou držené a ještě nejsou mezi ukázanými. */
export const justRevealed = (rows: readonly ConversationRow[], held: readonly BlockRow[], revealed: ReadonlySet<string>): readonly string[] =>
  rows.filter(isFreshBlock).flatMap(({ key }) => (revealed.has(key) || held.some((block) => block.key === key) ? [] : [key]));

/** Věta tahu je zatím jen náhled ze streamu: záznam může přijít až po konci tahu. */
const sentenceOnItsWay = (block: BlockRow, rows: readonly ConversationRow[]) => sentenceOf(block, rows)?.final === false;

/** Tahy, na jejichž kartu nebo větu se čeká: bez nich by karta mohla zůstat skrytá nebo neohlášená navždy. */
export const awaitedTurns = (rows: readonly ConversationRow[], held: readonly BlockRow[], silentTurns: ReadonlySet<string>): readonly string[] => {
  const awaited = rows.filter(isFreshBlock).filter((block) => held.includes(block) || sentenceOnItsWay(block, rows));

  return [...new Set(awaited.flatMap(({ turnId }) => turnId ?? []))].filter((turnId) => !silentTurns.has(turnId));
};

/**
 * Nejnovější ukázaná karta, když ji žádná věta neuvede, takže ji čtečka musí ohlásit sama. Rozepsaná
 * věta ji uvést může, dokud tah nezmlkne: `done` chodí dřív než záznam. Starší karta se neohlašuje:
 * pozdě by přišla až po větě novější karty, a tu novější ohlášení pokrývá.
 */
export const unvoicedCard = (shown: readonly ConversationRow[], silentTurns: ReadonlySet<string>): BlockRow | undefined => {
  const card = shown.findLast(isFreshBlock);
  if (!card) return undefined;
  const sentence = sentenceOf(card, shown);
  const unvoiced = card.turnId === null || sentence === undefined || (!sentence.final && silentTurns.has(card.turnId));

  return unvoiced ? card : undefined;
};

/** Nejnovější záznam, který se smí hlásit jako viděný: nic za drženou kartou, ta by se počítala jako Věc, kterou nikdo neviděl. */
export const seenLimit = (held: readonly BlockRow[]) => Math.min(...held.map(({ seq }) => seq ?? Number.POSITIVE_INFINITY)) - 1;
