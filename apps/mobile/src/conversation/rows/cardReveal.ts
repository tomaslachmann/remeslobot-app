import { isCard, type BlockRow, type CardRow, type ConversationRow, type ProposalRow } from './conversationRows';

/**
 * Které karty (bloky a návrhy) jsou držené a které už jsou vidět. Jediné místo s touhle odpovědí: řádky seznamu,
 * ohlášení čtečky i hlášení Minule ji jen čtou (`useCardReveal`).
 */

/** Bára větu právě říká: objevuje se po slovech a ještě nedoběhla. */
export const isSpeaking = (row: ConversationRow, said: ReadonlyMap<string, string>) => row.arriving && said.get(row.key) !== row.text.trim();

const sentenceOf = ({ turnId }: CardRow, rows: readonly ConversationRow[]) => rows.findLast((row) => row.view === 'assistant' && row.turnId === turnId);

const isFreshCard = (row: ConversationRow): row is CardRow => isCard(row) && row.fresh;

const isFreshBlock = (row: ConversationRow): row is BlockRow => row.view === 'block' && row.fresh;

const isFreshProposal = (row: ConversationRow): row is ProposalRow => row.view === 'proposal' && row.fresh;

/**
 * Karta až po větě (rozhodnutí zakladatele k #594): nová karta čeká, dokud Bára nedořekne větu
 * svého tahu, a když věta nepřijde vůbec, do konce tahu. Platí pro bloky i návrhy (rozhodnutí
 * zakladatele k #613). Karta z otevření rozhovoru nečeká, stejně jako karta mimo tah: ta nemá na co čekat.
 */
// TODO(#678): po výpadku spojení může `done(end_turn)` přijít dřív než záznam věty; konec tahu kartu
// pustí a ta se ukáže a ohlásí před větou.
function isHeld(card: CardRow, rows: readonly ConversationRow[], said: ReadonlyMap<string, string>, overTurns: ReadonlySet<string>): boolean {
  if (!card.fresh || card.turnId === null) return false;
  const sentence = sentenceOf(card, rows);
  if (sentence && isSpeaking(sentence, said)) return true;

  return sentence?.final !== true && !overTurns.has(card.turnId);
}

/** Karty, které ještě nemají být vidět. Odhalení je jednosměrné: co jednou prošlo (`revealed`), se znovu neschová. */
export const heldCards = (
  rows: readonly ConversationRow[],
  said: ReadonlyMap<string, string>,
  overTurns: ReadonlySet<string>,
  revealed: ReadonlySet<string> = new Set(),
): readonly CardRow[] => rows.filter(isCard).filter((card) => !revealed.has(card.key) && isHeld(card, rows, said, overTurns));

/**
 * Karty, které právě prošly: nejsou držené a ještě nejsou mezi ukázanými. I ty, které nečekaly:
 * návrh se může ukázat dřív, než dorazí jeho záznam, a pozdější záznam ho nesmí schovat.
 */
export const justRevealed = (rows: readonly ConversationRow[], held: readonly CardRow[], revealed: ReadonlySet<string>): readonly string[] =>
  rows.filter(isCard).flatMap(({ key }) => (revealed.has(key) || held.some((card) => card.key === key) ? [] : [key]));

/** Věta tahu je zatím jen náhled ze streamu: záznam může přijít až po konci tahu. */
const sentenceOnItsWay = (card: CardRow, rows: readonly ConversationRow[]) => sentenceOf(card, rows)?.final === false;

/** Tahy, na jejichž kartu nebo větu se čeká: bez nich by karta mohla zůstat skrytá nebo neohlášená navždy. */
export const awaitedTurns = (rows: readonly ConversationRow[], held: readonly CardRow[], silentTurns: ReadonlySet<string>): readonly string[] => {
  const awaited = rows.filter(isFreshCard).filter((card) => held.includes(card) || sentenceOnItsWay(card, rows));

  return [...new Set(awaited.flatMap(({ turnId }) => turnId ?? []))].filter((turnId) => !silentTurns.has(turnId));
};

/**
 * Rozepsaná věta tahu ještě může dostat záznam a čtečka ji pak řekne: `done` chodí dřív než záznam.
 * Karta na ni s ohlášením počká, dokud tah nezmlkne: záznam přijít nemusí.
 */
const sentenceStillComing = (card: CardRow, shown: readonly ConversationRow[], silentTurns: ReadonlySet<string>) =>
  card.turnId !== null && !silentTurns.has(card.turnId) && sentenceOnItsWay(card, shown);

/** Věta tahu je uložená, čtečka ji řekla. */
const sentenceSaid = (card: CardRow, shown: readonly ConversationRow[]) => card.turnId !== null && sentenceOf(card, shown)?.final === true;

/**
 * Co má čtečka ohlásit o ukázaných kartách. Karta se ohlašováním nezdrží, čeká jen ohlášení.
 * Blok: jen nejnovější a jen když ho žádná věta neuvede; starší by přišel pozdě, až po větě novější
 * karty, a novější ho pokrývá. Návrh: každý nový, i pod větou, ta neříká, že se čeká na odpověď.
 */
export const cardsToAnnounce = (shown: readonly ConversationRow[], silentTurns: ReadonlySet<string>): readonly CardRow[] => {
  const block = shown.findLast(isFreshBlock);
  const unvoiced = block && !sentenceSaid(block, shown) && !sentenceStillComing(block, shown, silentTurns) ? [block] : [];

  return [...unvoiced, ...shown.filter(isFreshProposal).filter((proposal) => !sentenceStillComing(proposal, shown, silentTurns))];
};

/** Nejnovější záznam, který se smí hlásit jako viděný: nic za drženou kartou, ta by se počítala jako Věc, kterou nikdo neviděl. */
export const seenLimit = (held: readonly CardRow[]) => Math.min(...held.map(({ seq }) => seq ?? Number.POSITIVE_INFINITY)) - 1;
