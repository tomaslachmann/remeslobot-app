import type { ReactElement, Ref } from 'react';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { Widget } from '@/ui/conversation/widget/Widget';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { BlockView, isKnownBlock } from '@/conversation/blocks/conversationBlocks';
import type { DetailRequest } from '@/calendar/detail/detailModule';
import type { DrawerSectionName } from '@/drawer/sections/drawerSection';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import { isKnownProposal, ProposalCard, type CardAnchor, type CardLinks, type CardReplyAttachment, type RoomOpening } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { issuedDocumentRow, issuedDocumentsOf, type IssuedDocumentRow } from '@/conversation/proposals/issued/issuedDocuments';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { supersededTraces, type SupersededTraceRow } from '@/conversation/proposals/superseded/supersededTraces';
import type { ProposalCards } from '@/conversation/proposals/useProposals';
import type { QuickReplyActions } from '@/conversation/quickReplies/QuickReplies';
import { quickRepliesPlacement } from '@/conversation/quickReplies/quickRepliesPlacement';
import type { Draft } from '@/conversation/stream/streamHandlers';
import type { ThinkingStageRow, ThinkingTraceRow } from '@/conversation/thinking/placeThinking';
import { ThinkingNow, ThinkingTook } from '@/conversation/thinking/AssistantThinking';
import type { ReaderGender } from '@/session/useReaderGender';
import { defaultAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { AssistantRow } from './assistant/AssistantRow';
import { placeByTime, type Timed } from './placeByTime';
import { placeUnderTurn } from './placeUnderTurn';
import { sentencesBeforeBlocks } from './sentencesBeforeBlocks';

/** Řádek rozhovoru na obrazovce; `seq` mají jen uložené záznamy. */
export type RowBase = {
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
  /** Rychlé odpovědi pod větou (#1817): jen u poslední zprávy rozhovoru, kterou napsala Bára; jinde chybí. */
  readonly quickReplies?: readonly string[];
};

/**
 * Řádek s textem se ukáže podle autora; blok (kalendář, návštěvy, #531) jako karta svého druhu.
 * Blok nemá text: Bára ho nečte nahlas ani po slovech, věta o něm je vlastní záznam. `fresh`: blok
 * přišel až po otevření rozhovoru, takže počká na větu svého tahu (`heldCards`) a karta jednou vyjede (#602).
 */
export type BlockRow = RowBase & { readonly view: 'block'; readonly block: ConversationBlock; readonly today: string; readonly fresh: boolean; readonly arrival: string };

/**
 * Otevřený návrh: karta s tlačítky. Text i stav nese návrh, záznam je jen jeho místo v rozhovoru.
 * `fresh`: návrh přišel až po otevření rozhovoru: karta vyjede, ohlásí se a se záznamem v tahu počká
 * na větu jako blok. `arrival`: co o kartě řekne čtečka (`cardsToAnnounce`).
 */
export type ProposalRow = RowBase & { readonly view: 'proposal'; readonly proposal: OpenProposal; readonly fresh: boolean; readonly arrival: string };

/** Karta pod větou svého tahu: nová počká, až Bára větu dořekne (`heldCards`). */
export type CardRow = BlockRow | ProposalRow;

export type ConversationRow = (RowBase & { readonly view: ConversationEntry['author'] }) | CardRow | ThinkingStageRow | ThinkingTraceRow | SupersededTraceRow | IssuedDocumentRow;

/** Řádky, které stojí pod větou svého tahu, i když se ta teprve píše. */
const belowItsSentence: ReadonlySet<ConversationRow['view']> = new Set(['block', 'proposal']);

export const isCard = (row: ConversationRow): row is CardRow => belowItsSentence.has(row.view);

/** Návrhy, jejichž karta je na obrazovce. */
export const shownProposals = (rows: readonly ConversationRow[]): readonly OpenProposal[] => rows.flatMap((row) => (row.view === 'proposal' ? [row.proposal] : []));

/** Karty, které čekají na řemeslníka, v pořadí na obrazovce. Druh návrhu nerozhoduje, jen že ještě není vyřízený; oznámení, které jen informuje (`informs_only`), nečeká. */
export const waitingCards = (rows: readonly ConversationRow[], stateOf: ProposalCards['stateOf']): readonly ProposalRow[] =>
  rows.filter((row): row is ProposalRow => row.view === 'proposal' && !row.proposal.informs_only && stateOf(row.proposal.id).outcome === null);

/** Co řádek potřebuje od obrazovky. `anchorCard`: odkaz na kartu, ať na ni přejde čtečka z připnutí. */
export type RowActions = {
  readonly onSpoken: (key: string, text: string) => void;
  readonly proposals: ProposalCards;
  readonly openRoom: (roomId: string, opening?: RoomOpening) => void;
  /** Přihrádka šuplíku, kam vede blok (shrnutí toho, co se Bára naučila → Dohody). */
  readonly openSection: (name: DrawerSectionName) => void;
  /** Detail člověka v šuplíku, kam vede blok (návštěvy → zákazník). */
  readonly openPerson: (personId: string) => void;
  /** Odkaz pod kartou předávacího protokolu (#280). */
  readonly protocolLink: (protocolId: string) => ReactElement;
  /** Tlačítko PDF pod kartou dokumentu (#2286). */
  readonly paperPdf: (paperId: string, title: string) => ReactElement;
  /** Detail termínu nebo volného okna, kam vede klepnutí na kalendář v bloku (#606). */
  readonly openDetail: (request: DetailRequest) => void;
  readonly anchorCard: (key: string) => Ref<CardAnchor>;
  /** Rod toho, kdo rozhovor čte: karty návrhů mluví o něm v jeho rodě (#992). */
  readonly reader: ReaderGender;
  /** Připojení karty návrhu k odpovědi z lišty (7j): co napíšeš, patří jí. */
  readonly replyAttachment: (proposal: OpenProposal) => CardReplyAttachment;
  /** Karty v rozhovoru, na které jiná karta odkazuje (#1726): předání po neúspěšném tahu na karty, které tah založil. */
  readonly cardLinks: CardLinks;
  /** Rychlé odpovědi pod větou Báry (#1817): `pending` je odpověď, která právě odchází (nabídka je skrytá). */
  readonly quickReplies: QuickReplyActions;
  /** „Otevřít PDF“ dokladu, který karta vystavila (#1508); `null`, když žádný nevystavila. */
  readonly issuedPdf: (proposalId: string) => ReactElement | null;
  /** Jméno k číslu na kartě z kontaktů telefonu (#238). */
  readonly contactName: (phone: string) => ReactElement;
};

/** Klíč řádku karty návrhu: podle něj řádek najde posun i odkaz z jiné karty. */
export const proposalRowKey = (proposalId: string) => `proposal-${proposalId}`;

type RowView<View extends ConversationRow['view']> = (row: Extract<ConversationRow, { view: View }>, speaking: boolean, actions: RowActions) => ReactElement;

/** Jak vypadá řádek podle pohledu. Nový pohled je nový záznam tady, seznam se podle něj nevětví. */
const rowViews: { readonly [View in ConversationRow['view']]: RowView<View> } = {
  tradesman: ({ text }) => <Bubble kind="toAssistant" text={text} />,
  assistant: ({ key, text, complete, quickReplies }, speaking, { onSpoken, quickReplies: actions }) => (
    <AssistantRow
      text={text}
      complete={complete}
      speaking={speaking}
      onDone={() => onSpoken(key, text)}
      quickReplies={quickReplies && { replies: quickReplies, ...actions }}
    />
  ),
  thinkingStage: ({ thought, words }) => <ThinkingNow thought={thought} words={words} />,
  thinkingTrace: ({ thought, fresh }) => <ThinkingTook thought={thought} arriving={fresh} />,
  block: ({ block, today, fresh }, _speaking, { openSection, openPerson, protocolLink, paperPdf, openDetail, quickReplies }) => (
    <BlockView block={block} today={today} openSection={openSection} openPerson={openPerson} protocolLink={protocolLink} paperPdf={paperPdf} openDetail={openDetail} sendText={quickReplies.onReply} busy={quickReplies.busy} arriving={fresh} />
  ),
  proposal: ({ key, proposal, fresh }, _speaking, { proposals, openRoom, anchorCard, reader, replyAttachment, cardLinks, issuedPdf, contactName }) => (
    <ProposalCard
      proposal={proposal}
      state={proposals.stateOf(proposal.id)}
      arriving={fresh}
      onChoose={proposals.choose}
      onReviseLines={proposals.revise}
      onOpenRoom={openRoom}
      anchor={anchorCard(key)}
      reader={reader}
      reply={replyAttachment(proposal)}
      cardLinks={cardLinks}
      issuedPdf={issuedPdf(proposal.id)}
      contactName={contactName}
    />
  ),
  supersededTrace: () => <Widget kind="trace" content={{ text: proposalTexts.replaced }} />,
  issuedDocument: ({ proposalId }, _speaking, { issuedPdf }) => issuedPdf(proposalId) ?? <></>,
};

/** Řádek pohledem z registru `rowViews`. */
export function renderRow<View extends ConversationRow['view']>(
  row: Extract<ConversationRow, { view: View }>,
  speaking: boolean,
  actions: RowActions,
): ReactElement {
  const view: RowView<View> = rowViews[row.view];

  return view(row, speaking, actions);
}

/**
 * Stránky dnů od nejstaršího po dnešek: věta o změnách nad dneškem, pak záznamy s textem, bloky
 * a návrhy a nakonec rozepsaná odpověď, pod kterou jdou bloky a návrhy jejího tahu. Rozepsaná odpověď a její hotový
 * záznam mají stejný klíč (tah a pořadí v něm): je to pořád tatáž věta, která doběhne, ne nový
 * řádek. `settledSeq` je poslední záznam z otevření; co je novější, Bára říká právě teď. Blok
 * dostane dnešek firmy (datum první stránky). Blok druhu, který tahle verze aplikace nezná
 * (novější server), se přeskočí, stejně jako záznam bez textu, bloku i otevřeného návrhu. Návrh se
 * záznamem z dneška stojí na místě záznamu (pod větou svého tahu, 7j, 28a). Návrh bez záznamu v dnešku
 * (místnost, termín, starší den) stojí podle času vzniku mezi záznamy dneška a starší na jeho začátku,
 * pod větou o změnách (rozhodnutí zakladatele k #643): nová zpráva je vždy dole. Záznam ze starší
 * stránky místo nedává: karta se po načtení historie nehne, čekající ani vyřízená, a jiné návrhy tu
 * nejsou (`useProposals`). Návrh bez záznamu z tahu, který dnešek zná (řádek dneška, rozepsaná věta
 * nebo `liveTurns`), na větu svého tahu čeká (#651); stojí pod ní a jejími kartami, a dokud tah řádek
 * nemá, podle času. Návrh, který aplikace neumí ukázat, se přeskočí. `isNew`: návrh přišel až po
 * otevření rozhovoru. `liveTurns`: tahy, které aplikace viděla ve streamu a které neskončily, po výpadku
 * i ty, jejichž konci nejde věřit. Nahrazená otázka dne má stopu podle času nahrazení, ve dni, kam ji
 * zařadil server; otázka s kartou (i složenou do stopy) druhou nemá. Záznam karty, která vystavila doklad a kterou
 * rozhovor nemá, dá „Otevřít PDF“ (#1508).
 */
export function conversationRows(
  pages: readonly ConversationDay[],
  draft: Draft | null,
  settledSeq: number,
  proposals: readonly OpenProposal[] = [],
  isNew: (proposalId: string) => boolean = () => false,
  liveTurns: ReadonlySet<string> = new Set(),
  assistant: Assistant = defaultAssistant,
): readonly ConversationRow[] {
  const inTurn = new Map<string, number>();
  const turnKey = (turnId: string) => {
    const position = inTurn.get(turnId) ?? 0;
    inTurn.set(turnId, position + 1);

    return `${turnId}:${position}`;
  };
  const companyToday = pages[0]?.date ?? '';
  const quickRepliesOfRow = quickRepliesPlacement(pages[0]?.entries ?? [], draft);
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
    ...(today ? quickRepliesOfRow(entry) : {}),
  });
  // Blok má klíč svého záznamu, ne pořadí v tahu: rozepsaná věta téhož tahu si klíč nechá, i když
  // blok přijde uprostřed psaní.
  const blockRowOf = (entry: ConversationEntry, block: ConversationBlock, today: boolean): ConversationRow => ({
    key: entry.id,
    view: 'block',
    block,
    today: companyToday,
    fresh: today && entry.seq > settledSeq,
    arrival: blockTexts.arrived(assistant)[block.type],
    author: entry.author,
    text: '',
    seq: entry.seq,
    turnId: entry.turn_id,
    arriving: false,
    complete: true,
    final: true,
  });
  const shown = new Map(proposals.filter(isKnownProposal).map((proposal) => [proposal.id, proposal]));
  // Kopie: `entryRows` z `shown` vyřazuje návrhy, které našly svůj záznam.
  const onCards = new Set(shown.keys());
  const issued = issuedDocumentsOf(pages);
  const proposalRowOf = (proposal: OpenProposal, turnId: string | null, seq?: number): ProposalRow => ({
    key: proposalRowKey(proposal.id),
    view: 'proposal',
    proposal,
    fresh: isNew(proposal.id),
    arrival: proposalTexts.arrived[proposal.type],
    author: 'assistant',
    text: '',
    ...(seq === undefined ? {} : { seq }),
    turnId,
    arriving: false,
    complete: true,
    final: true,
  });
  const entryRows = (entry: ConversationEntry, today: boolean): ConversationRow[] => {
    if (entry.text !== null) return [rowOf(entry, entry.text, today)];
    const proposal = entry.proposal_id === null ? undefined : shown.get(entry.proposal_id);
    if (proposal && today) {
      shown.delete(proposal.id);

      return [proposalRowOf(proposal, entry.turn_id, entry.seq)];
    }

    // Karta, která doklad vystavila a v rozhovoru už není (restart, druhý telefon), nechá na svém místě PDF (#1508).
    if (entry.proposal_id !== null && !onCards.has(entry.proposal_id) && issued.has(entry.proposal_id)) return [issuedDocumentRow(entry, entry.proposal_id)];

    return entry.block !== null && isKnownBlock(entry.block) ? [blockRowOf(entry, entry.block, today)] : [];
  };
  const days = pages
    .map((day, index) => ({ day, today: index === 0 }))
    .toReversed()
    .map(({ day, today }) => {
      const changes: ConversationRow[] = day.changes
        ? [{ key: `changes-${day.date}`, view: 'assistant', author: 'assistant', turnId: null, text: day.changes.sentence, arriving: today && day.entries.length === 0, complete: true, final: true }]
        : [];

      return { today, changes, traces: supersededTraces(day, onCards), entries: sentencesBeforeBlocks(day.entries).map((entry) => ({ createdAt: entry.created_at, rows: entryRows(entry, today) })) };
    });
  // Tahy z řádků dneška, ne ze surových záznamů: záznam, který řádek nedá (vyřízený návrh, blok
  // neznámého druhu), větu tahu neukazuje a karta by pod ní neměla kde stát.
  const rowTurns = new Set(days.flatMap(({ today, entries }) => (today ? entries.flatMap(({ rows }) => rows.flatMap(({ turnId }) => turnId ?? [])) : [])));
  // Tah návrhu bez záznamu platí, jen když ho rozhovor dneška zná: z řádku, z rozepsané věty, nebo ze
  // streamu (`liveTurns`: tah bez textu, nebo rozepsaná věta po obnovení spojení zmizí dřív, než dorazí záznamy tahu).
  // Návrh z tahu u zákazníka nebo Hlídače tu větu nemá a karta by na ni čekala zbytečně (`isHeld`).
  const knownTurns = new Set([...rowTurns, ...liveTurns, ...(draft ? [draft.turnId] : [])]);
  const turnOf = ({ turn_id: turnId }: OpenProposal) => (turnId !== null && knownTurns.has(turnId) ? turnId : null);
  // Až po záznamech: `entryRows` vyřazuje ze `shown` návrhy, které svůj záznam našly.
  const placeless = [...shown.values()].map((proposal) => proposalRowOf(proposal, turnOf(proposal)));
  // Pod větu svého tahu jde karta, jejíž tah má v dnešku řádek; pod rozepsanou větu ji přesune
  // `belowDraft`. Ostatní stojí podle času, ne na konci pod novějšími zprávami; čekat smí i tak.
  const underTurn = placeless.filter(({ turnId }) => turnId !== null && rowTurns.has(turnId));
  const byTime = placeless.filter((row) => !underTurn.includes(row)).map((row) => ({ createdAt: row.proposal.created_at, rows: [row] }));
  // Stopy před kartami: nástupce vzniká v okamžiku nahrazení a při stejném čase stojí pod stopou.
  const todayRows = (entries: readonly Timed<ConversationRow>[], traces: readonly Timed<ConversationRow>[]) => placeUnderTurn<ConversationRow>(placeByTime(entries, [...traces, ...byTime]), underTurn);
  const timeline =
    days.length === 0 ? todayRows([], []) : days.flatMap(({ today, changes, entries, traces }) => [...changes, ...(today ? todayRows(entries, traces) : placeByTime<ConversationRow>(entries, traces))]);

  const belowDraft = (row: ConversationRow) => isCard(row) && row.turnId === draft?.turnId;
  const rows: readonly ConversationRow[] = draft
    ? [
        ...timeline.filter((row) => !belowDraft(row)),
        { key: turnKey(draft.turnId), view: 'assistant', author: 'assistant', turnId: draft.turnId, text: draft.text, arriving: true, complete: draft.closed, final: false },
        ...timeline.filter(belowDraft),
      ]
    : timeline;
  const newest = rows.findLastIndex((row) => row.arriving);

  return rows.map((row, index) => (row.arriving && index !== newest ? { ...row, arriving: false } : row));
}
