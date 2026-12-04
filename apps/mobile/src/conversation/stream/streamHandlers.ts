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

export const answered = (draft: Draft, entries: readonly ConversationEntry[]) =>
  entries.some((entry) => entry.author === 'assistant' && entry.turn_id === draft.turnId && entry.text !== null && entry.seq > draft.afterSeq);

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
  /** Vznikl návrh: událost data nenese, přijdou z výpisu návrhů. */
  refreshProposals: () => void;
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
  text_retracted: (_, { turnId, setDraft }) => setDraft((current) => (current?.turnId === turnId ? null : current)),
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
};

export const handleStreamMessage = (message: ConversationStreamMessage, context: StreamContext) => dispatch(streamHandlers, message, context);
