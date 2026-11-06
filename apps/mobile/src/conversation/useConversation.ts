import type { ConversationStreamMessage, ConversationTurnEvent } from '@remeslobot/contracts';
import { useInfiniteQuery, useQueryClient, type InfiniteData } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { SERVER_FAILURE_MESSAGE } from '../api/rejection';
import { useServices } from '../services/ServicesContext';
import { apiConversationSource, ENTRIES_PAGE, type ConversationDay, type ConversationEntry } from './conversationSource';

/** Rozepsaná odpověď Báry; platí, dokud nepřijde jako záznam novější než `afterSeq`. */
export type Draft = { readonly turnId: string; readonly text: string; readonly afterSeq: number };

type Days = InfiniteData<ConversationDay, string | null>;

const failureMessage = (error: unknown) =>
  typeof error === 'object' && error !== null && 'code' in error && 'message' in error && typeof error.message === 'string'
    ? error.message
    : SERVER_FAILURE_MESSAGE;

const answered = (draft: Draft, entries: readonly ConversationEntry[]) =>
  entries.some((entry) => entry.author === 'assistant' && entry.turn_id === draft.turnId && entry.text !== null && entry.seq > draft.afterSeq);

/** Záznamy dne doplněné o nové, seřazené podle `seq`, bez dvojitých (odpověď na PUT a stream). */
function withEntries(day: ConversationDay, added: readonly ConversationEntry[]): ConversationDay {
  const bySeq = new Map([...day.entries, ...added].map((entry) => [entry.seq, entry]));

  return { ...day, entries: [...bySeq.values()].sort((a, b) => a.seq - b.seq) };
}

type Handlers<Union extends { type: string }, Context> = {
  [Type in Union['type']]: (message: Extract<Union, { type: Type }>, context: Context) => void;
};

/** Zavolá obsluhu podle druhu. Druh, který tahle verze aplikace nezná (novější server), přeskočí. */
function dispatch<Union extends { type: string }, Context>(handlers: Handlers<Union, Context>, message: Union, context: Context) {
  const handler = handlers[message.type as Union['type']] as ((message: Union, context: Context) => void) | undefined;
  handler?.(message, context);
}

type StreamContext = {
  catchUp: () => void;
  today: () => readonly ConversationEntry[];
  setDraft: (update: (current: Draft | null) => Draft | null) => void;
};

const turnHandlers: Handlers<ConversationTurnEvent, StreamContext & { turnId: string }> = {
  text_delta: ({ text }, { turnId, today, setDraft }) =>
    setDraft((current) =>
      current && current.turnId === turnId && !answered(current, today())
        ? { ...current, text: current.text + text }
        : { turnId, text, afterSeq: today().at(-1)?.seq ?? 0 },
    ),
  // Celá odpověď přijde jako záznam, ten rozepsaný text nahradí.
  done: () => undefined,
  error: (_, { setDraft }) => setDraft(() => null),
};

const streamHandlers: Handlers<ConversationStreamMessage, StreamContext> = {
  entry_added: (_, { catchUp }) => catchUp(),
  turn_event: ({ turn_id: turnId, event }, context) => dispatch(turnHandlers, event, { ...context, turnId }),
};

/**
 * Rozhovor řemeslníka s Bárou: stránky dnů z API v cache TanStack Query a stream z gateway.
 * `entry_added` dočte nové záznamy po kurzoru `seq`, `text_delta` skládá rozepsanou odpověď.
 * Klíč cache nese i uživatele: rozhovor je soukromý a telefon může střídat účty.
 */
export function useConversation(userId: string, companyId: string) {
  const { api, newUuid, openConversationSocket } = useServices();
  const client = useQueryClient();
  const source = useMemo(() => apiConversationSource(api, companyId, newUuid), [api, companyId, newUuid]);
  const key = useMemo(() => ['conversation', userId, companyId], [userId, companyId]);
  const days = useInfiniteQuery({
    queryKey: key,
    initialPageParam: null as string | null,
    queryFn: ({ pageParam }) => source.day(pageParam),
    getNextPageParam: (page) => page.previous_day?.date ?? null,
  });
  const [draft, setDraft] = useState<Draft | null>(null);
  const [sendError, setSendError] = useState<string | null>(null);
  // Poslední záznam z otevření rozhovoru: co přijde po něm, Bára říká právě teď.
  const [settledSeq, setSettledSeq] = useState<number | null>(null);
  if (settledSeq === null && days.data) setSettledSeq(days.data.pages[0]?.entries.at(-1)?.seq ?? 0);
  const unsent = useRef<{ text: string; id: string } | null>(null);
  const catching = useRef<'idle' | 'running' | 'again'>('idle');

  const today = useCallback(() => client.getQueryData<Days>(key)?.pages[0]?.entries ?? [], [client, key]);

  const absorb = useCallback(
    (entries: readonly ConversationEntry[]) =>
      client.setQueryData<Days>(key, (data) =>
        data ? { ...data, pages: data.pages.map((page, index) => (index === 0 ? withEntries(page, entries) : page)) } : data,
      ),
    [client, key],
  );

  /** Dočte, co přibylo. Prázdný den kurzor nemá (`after_seq=0` by vrátilo celou historii), načte se znovu. */
  const catchUp = useCallback(async () => {
    if (catching.current !== 'idle') {
      catching.current = 'again';

      return;
    }
    catching.current = 'running';
    try {
      do {
        catching.current = 'running';
        if (client.getQueryData<Days>(key) === undefined) continue;
        const last = today().at(-1)?.seq;
        if (last === undefined) {
          await client.invalidateQueries({ queryKey: key });
          continue;
        }
        const added = await source.entriesAfter(last);
        absorb(added);
        if (added.length === ENTRIES_PAGE) catching.current = 'again';
      } while ((catching.current as string) === 'again');
    } catch {
      // Stream hlásí další záznamy a po návratu do aplikace se den načte znovu.
    } finally {
      catching.current = 'idle';
    }
  }, [absorb, client, key, source, today]);

  const onMessage = useCallback(
    (message: ConversationStreamMessage) => dispatch(streamHandlers, message, { catchUp: () => void catchUp(), today, setDraft }),
    [catchUp, today],
  );

  useEffect(
    () =>
      openConversationSocket(companyId, {
        onMessage,
        onOpen: () => {
          // Kousky textu z výpadku jsou pryč; celá odpověď přijde jako záznam.
          setDraft(null);
          void catchUp();
        },
      }),
    [catchUp, companyId, onMessage, openConversationSocket],
  );

  /** Pošle zprávu. Opakování po neúspěchu nese stejné ID, takže server nezaloží druhou. */
  const send = useCallback(
    async (text: string): Promise<boolean> => {
      const id = unsent.current?.text === text ? unsent.current.id : newUuid();
      unsent.current = { text, id };
      try {
        absorb([await source.send(id, text)]);
        unsent.current = null;
        setSendError(null);

        return true;
      } catch (error) {
        setSendError(failureMessage(error));

        return false;
      }
    },
    [absorb, newUuid, source],
  );

  const pages = useMemo(() => days.data?.pages ?? [], [days.data]);
  const visibleDraft = draft && !answered(draft, pages[0]?.entries ?? []) ? draft : null;

  return {
    /** Stránky dnů od dneška po nejstarší načtený; `null`, dokud nic nedorazilo. */
    pages: days.data ? pages : null,
    draft: visibleDraft,
    settledSeq: settledSeq ?? 0,
    loading: days.isPending,
    error: sendError ?? (days.error ? failureMessage(days.error) : null),
    send,
    seen: source.seen,
    retry: () => void days.refetch(),
    loadOlder: () => void days.fetchNextPage(),
  };
}
