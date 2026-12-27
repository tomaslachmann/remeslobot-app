import type { ConversationStreamMessage, ConversationTurnEvent } from '@remeslobot/contracts';
import type { ConversationEntry } from '@/conversation/conversationSource';
import type { ThinkingEvents } from '@/conversation/thinking/useThinkingRound';

/**
 * Rozepsaná odpověď Báry je jen náhled, platí záznam: ten ji nahradí, jakmile přijde novější než
 * `afterSeq`. `closed`: text přestal chodit (konec volání modelu, pád spojení, ticho). Další text
 * téhož tahu začíná znovu: uloží se jen poslední odpověď a opakovaný pokus po pádu workeru volá
 * model od začátku, klient to nepozná od pokračování a nesmí věty slepit.
 */
export type Draft = { readonly turnId: string; readonly text: string; readonly afterSeq: number; readonly closed: boolean };

/** Má tah uloženou odpověď (novější než `afterSeq`)? */
const recorded = (turnId: string, entries: readonly ConversationEntry[], afterSeq = -1) =>
  entries.some((entry) => entry.author === 'assistant' && entry.turn_id === turnId && entry.text !== null && entry.seq > afterSeq);

export const answered = (draft: Draft, entries: readonly ConversationEntry[]) => recorded(draft.turnId, entries, draft.afterSeq);

export const closeDraft = (draft: Draft | null): Draft | null => (draft === null ? null : { ...draft, closed: true });

type Handlers<Union extends { type: string }, Context> = {
  [Type in Union['type']]: (message: Extract<Union, { type: Type }>, context: Context) => void;
};

/** Zavolá obsluhu podle druhu. Druh, který tahle verze aplikace nezná (novější server), přeskočí. */
function dispatch<Union extends { type: string }, Context>(handlers: Handlers<Union, Context>, message: Union, context: Context) {
  const handler = handlers[message.type as Union['type']] as ((message: Union, context: Context) => void) | undefined;
  handler?.(message, context);
}

export type StreamContext = {
  catchUp: () => void;
  today: () => readonly ConversationEntry[];
  setDraft: (update: (current: Draft | null) => Draft | null) => void;
  /** Přišla událost tahu (i `done` po volání nástroje bez textu): aplikace tah viděla, jeho karta čeká na větu. */
  turnSeen: (turnId: string) => void;
  /** Od obnovení spojení je jisté, že věta tahu neutekla (po volání nástroje jde další odpověď od začátku, po chybě nepřijde): jeho konci jde věřit. Text to nedokazuje, může to být jen konec věty. */
  turnHeard: (turnId: string) => void;
  /** Tah skončil: karta bez věty už na nic nečeká. */
  endTurn: (turnId: string) => void;
  /** Konec tahu neplatí: jádro odpověď stáhlo a karta tahu čeká na opravenou větu (#1727). */
  resumeTurn: (turnId: string) => void;
  /** Vznikl návrh: událost data nenese, přijdou z výpisu návrhů. */
  refreshProposals: () => void;
  /** Výmaz člověka smazal obsah záznamů, které aplikace už má (#1569): rozhovor načte znovu ze serveru. */
  reloadConversation: () => void;
  /** Karta žádá o podpis (#1810): obnoví výpis a pak nabídne list s podpisem, jen když je aplikace na popředí v rozhovoru (#1811). */
  signatureRequested: (proposalId: string) => void;
  /** Přemýšlení nad odpovědí (#705). */
  thinking: ThinkingEvents;
};

const turnHandlers: Handlers<ConversationTurnEvent, StreamContext & { turnId: string }> = {
  thinking_delta: ({ text }, { turnId, thinking }) => thinking.thought(turnId, text),
  text_delta: ({ text }, { turnId, today, setDraft, thinking }) => {
    thinking.answer(turnId);
    setDraft((current) =>
      current && current.turnId === turnId && !current.closed && !answered(current, today())
        ? { ...current, text: current.text + text }
        : { turnId, text, afterSeq: today().at(-1)?.seq ?? 0, closed: false },
    );
  },
  // Text z volání modelu skončil. Celá odpověď přijde jako záznam, ten ho nahradí. Po volání
  // nástroje tah pokračuje dalším voláním modelu.
  done: ({ stop_reason: reason }, { turnId, setDraft, turnHeard, endTurn, thinking }) => {
    setDraft((current) => (current?.turnId === turnId ? closeDraft(current) : current));
    if (reason === 'tool_call') {
      turnHeard(turnId);
      thinking.working(turnId);
    } else {
      endTurn(turnId);
      thinking.answer(turnId);
    }
  },
  // Jádro odpověď vrátilo modelu (výtka za písmo, nález v částkách, #1727): text, který z ní odtekl, zmizí,
  // i když ho už uzavřel konec volání. Opravená odpověď přijde dalším `text_delta` a založí nový koncept.
  // Tah tím běží dál: `done` ho ukončil předčasně, karta tahu i Bára čekají na opravenou odpověď. Tah s
  // uloženou odpovědí už neběží, platí záznam.
  text_retracted: (_, { turnId, today, setDraft, resumeTurn, thinking }) => {
    setDraft((current) => (current?.turnId === turnId ? null : current));
    if (recorded(turnId, today())) return;
    resumeTurn(turnId);
    thinking.retracted(turnId);
  },
  error: (_, { turnId, setDraft, turnHeard, endTurn, thinking }) => {
    setDraft(() => null);
    thinking.failed(turnId);
    turnHeard(turnId);
    endTurn(turnId);
  },
};

const streamHandlers: Handlers<ConversationStreamMessage, StreamContext> = {
  entry_added: (_, { catchUp }) => catchUp(),
  // Napřed `turnSeen`, pak obsluha: `done(end_turn)` a `error` tah hned zase ukončí (`endTurn`).
  turn_event: ({ turn_id: turnId, event }, context) => {
    context.turnSeen(turnId);
    dispatch(turnHandlers, event, { ...context, turnId });
  },
  proposal_raised: (_, { refreshProposals }) => refreshProposals(),
  // Smazané záznamy mají `seq` pod kurzorem, dočtení by je nenašlo. Karty vymazaného zmizely z výpisu.
  entries_erased: (_, { reloadConversation, refreshProposals }) => {
    reloadConversation();
    refreshProposals();
  },
  // Žádost o podpis (#1810): žádost čte aplikace z obnoveného výpisu, zpráva nese jen kartu.
  signature_requested: ({ proposal_id: proposalId }, { signatureRequested }) => signatureRequested(proposalId),
};

export const handleStreamMessage = (message: ConversationStreamMessage, context: StreamContext) => dispatch(streamHandlers, message, context);
