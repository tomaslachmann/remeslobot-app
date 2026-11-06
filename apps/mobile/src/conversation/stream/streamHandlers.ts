import type { ConversationStreamMessage, ConversationTurnEvent } from '@remeslobot/contracts';
import type { ConversationEntry } from '../conversationSource';

/**
 * Rozepsaná odpověď Báry; platí, dokud nepřijde jako záznam novější než `afterSeq`. `closed`:
 * volání modelu skončilo, další text téhož tahu začíná znovu (uloží se jen poslední odpověď).
 * `stalled`: text přestal chodit (pád spojení, ticho). Bára dořekne, co má, a kdyby text přišel, pokračuje.
 */
export type Draft = {
  readonly turnId: string;
  readonly text: string;
  readonly afterSeq: number;
  readonly closed: boolean;
  readonly stalled: boolean;
};

export const answered = (draft: Draft, entries: readonly ConversationEntry[]) =>
  entries.some((entry) => entry.author === 'assistant' && entry.turn_id === draft.turnId && entry.text !== null && entry.seq > draft.afterSeq);

export const stallDraft = (draft: Draft | null): Draft | null => (draft === null ? null : { ...draft, stalled: true });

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
};

const turnHandlers: Handlers<ConversationTurnEvent, StreamContext & { turnId: string }> = {
  text_delta: ({ text }, { turnId, today, setDraft }) =>
    setDraft((current) =>
      current && current.turnId === turnId && !current.closed && !answered(current, today())
        ? { ...current, text: current.text + text, stalled: false }
        : { turnId, text, afterSeq: today().at(-1)?.seq ?? 0, closed: false, stalled: false },
    ),
  // Text z volání modelu skončil. Celá odpověď přijde jako záznam, ten ho nahradí.
  done: (_, { turnId, setDraft }) => setDraft((current) => (current?.turnId === turnId ? { ...current, closed: true } : current)),
  error: (_, { setDraft }) => setDraft(() => null),
};

const streamHandlers: Handlers<ConversationStreamMessage, StreamContext> = {
  entry_added: (_, { catchUp }) => catchUp(),
  turn_event: ({ turn_id: turnId, event }, context) => dispatch(turnHandlers, event, { ...context, turnId }),
};

export const handleStreamMessage = (message: ConversationStreamMessage, context: StreamContext) => dispatch(streamHandlers, message, context);
