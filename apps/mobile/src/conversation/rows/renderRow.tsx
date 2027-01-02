import type { ReactElement, Ref } from 'react';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { Widget } from '@/ui/conversation/widget/Widget';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import type { DetailRequest } from '@/calendar/detail/detailModule';
import type { DrawerSectionName } from '@/drawer/sections/drawerSection';
import { ProposalCard, type CardAnchor, type CardLinks, type CardReplyAttachment, type RoomOpening } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { ProposalCards } from '@/conversation/proposals/useProposals';
import type { QuickReplyActions } from '@/conversation/quickReplies/QuickReplies';
import { ThinkingNow, ThinkingTook } from '@/conversation/thinking/AssistantThinking';
import type { ReaderGender } from '@/session/useReaderGender';
import { AssistantRow } from './assistant/AssistantRow';
import type { ConversationRow } from './conversationRows';
import { ErasedPlace } from './kinds/erased/ErasedPlace';

/** Co řádek potřebuje od obrazovky. `anchorCard`: odkaz na kartu, ať na ni přejde čtečka z připnutí. */
export type RowActions = {
  /** Přečte uloženou odpověď nahlas; chybí, když aplikace službu hlasu nemá. */
  readonly readAloud?: ((entryId: string) => void) | undefined;
  /** Proč teď číst nejde (#2471); tlačítko je pak zablokované. */
  readonly readAloudBlocked?: string | undefined;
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

type RowView<View extends ConversationRow['view']> = (row: Extract<ConversationRow, { view: View }>, speaking: boolean, actions: RowActions) => ReactElement;

/** Jak vypadá řádek podle pohledu. Nový pohled je nový záznam tady, seznam se podle něj nevětví. */
const rowViews: { readonly [View in ConversationRow['view']]: RowView<View> } = {
  tradesman: ({ text }) => <Bubble kind="toAssistant" text={text} />,
  photo: ({ text }) => <Bubble kind="toAssistant" text={text} />,
  assistant: ({ key, text, complete, quickReplies, spokenEntry }, speaking, { onSpoken, quickReplies: actions, readAloud, readAloudBlocked }) => (
    <AssistantRow
      onReadAloud={readAloud && spokenEntry !== undefined ? () => readAloud(spokenEntry) : undefined}
      readAloudBlocked={readAloudBlocked}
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
      onPreview={proposals.preview}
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
  erased: () => <ErasedPlace />,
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

