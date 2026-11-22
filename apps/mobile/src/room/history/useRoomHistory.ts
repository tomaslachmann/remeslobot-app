import { replaceEqualDeep, useInfiniteQuery, useQuery, useQueryClient, type QueryKey, type UseInfiniteQueryResult, type UseQueryResult } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import { isNetworkFailure, isRejection, type Rejection } from '@/api/rejection';
import { coveredByOfflineBar } from '@/connectivity/coveredByOfflineBar';
import { useOnline } from '@/connectivity/useOnline';
import { useOnReconnect } from '@/connectivity/useOnReconnect';
import { useReadFailure } from '@/connectivity/useReadFailure';
import { throwUnlessRejection } from '@/query/throwUnlessRejection';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { changesDuringRead } from './changesDuringRead';
import { headerKey, messagesKey, readPage, roomKey, shownMessages, withUndone, withWritten, type RoomPage, type RoomPages } from './roomPages';
import { apiRoomSource, type Room, type RoomDraft, type RoomMessage, type RoomSource } from './roomSource';
import { useNarrowing } from './useNarrowing';

/**
 * Co obrazovka místnosti ukazuje. `messages` je `null`, dokud pro zvolené zúžení (`jobId`, `null` =
 * všechno) nepřišla první stránka. `failure` je neúspěch, o kterém má obrazovka mluvit; data, která
 * už přišla, zůstávají (bez signálu aplikace ukáže poslední stav, ADR 0043).
 */
export type RoomHistoryState = {
  readonly room: Room | null;
  readonly jobId: string | null;
  readonly messages: readonly RoomMessage[] | null;
  readonly hasOlder: boolean;
  readonly loading: boolean;
  readonly failure: Rejection | null;
};

/** Co jde s historií místnosti udělat. Zápis a vrácení při neúspěchu vyhodí `Rejection`. */
export type RoomHistory = {
  /** Zúží historii na zakázku (`null` = všechno). */
  readonly narrow: (jobId: string | null) => void;
  /** Dočte starší zprávy před první, kterou obrazovka má. */
  readonly older: () => void;
  /** Zopakuje to, o jehož neúspěchu obrazovka mluví. */
  readonly retry: () => void;
  /** Načte znovu nejnovější zprávy (a hlavičku, když ještě není). */
  readonly load: () => void;
  /** Znovu načte hlavičku s nabídkou kanálů; historii nechá být. */
  readonly refreshRoom: () => void;
  /** „Píšu sám“ (#180): zprávu z odpovědi přidá na konec historie. */
  readonly write: (draft: RoomDraft, key: IdempotencyHeader) => Promise<void>;
  /** „Vrátit“ (#464): zprávu z odpovědi promítne do historie a vrátí ji i s textem. */
  readonly undo: (messageId: string, key: IdempotencyHeader) => Promise<RoomMessage>;
};

/** Historie místnosti `roomId` firmy `companyId` z API, hned zúžená na zakázku `jobId` (z „Do místnosti“ u zakázky, 25b), nebo celá. */
export function useRoomHistory(companyId: string, roomId: string, jobId: string | null): { state: RoomHistoryState; history: RoomHistory } {
  const { api } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const source = useMemo(() => apiRoomSource(api, companyId, roomId), [api, companyId, roomId]);
  const room = useMemo(() => roomKey(userId, companyId, roomId), [companyId, roomId, userId]);

  return useRoomHistoryOf(source, room, jobId);
}

const rejectionOrNull = (failure: unknown): Rejection | null => (isRejection(failure) ? failure : null);

/**
 * Historie místnosti ze zdroje `source` v cache TanStack Query pod klíčem `room`: hlavička,
 * stránky zpráv každého zúžení a dočítání starších. Chybu v kódu (ne odmítnutí z API) dotaz vyhodí
 * při renderu, ať ji chytí error boundary. Síťová chyba nad zprávami, které už jsou vidět, bez
 * signálu mlčí, výpadek řekne lišta (`useReadFailure`). Po připojení se obnoví nejnovější zprávy,
 * až po nich hlavička a starší zprávy, které výpadek přerušil (`reconnected`); signál, který se
 * vrátí během čtení, spadlé čtení jednou zopakuje. Zápis nebo vrácení se promítne do historie
 * všech zúžení i do odpovědi čtení, které během něj běželo (`changesDuringRead`).
 */
export function useRoomHistoryOf(source: RoomSource, room: QueryKey, initialJob: string | null): { state: RoomHistoryState; history: RoomHistory } {
  const client = useQueryClient();
  const online = useOnline();
  const latest = useRef<Latest | null>(null);
  const [duringRead] = useState(changesDuringRead);
  const shown = () => ({ hasMessages: latest.current?.messages.data !== undefined, reload: () => void latest.current?.messages.refetch() });
  const narrowing = useNarrowing(initialJob, shown);
  const { jobId } = narrowing;
  const header = useQuery({ queryKey: headerKey(room), queryFn: source.room, throwOnError: throwUnlessRejection, refetchOnReconnect: false });
  const key = messagesKey(room, jobId);
  const messages = useInfiniteQuery<RoomPage, unknown, RoomPages, QueryKey, string | null>({
    queryKey: key,
    initialPageParam: null,
    queryFn: ({ pageParam, signal }) => {
      duringRead.started(signal);

      return readPage(source, jobId, pageParam);
    },
    getNextPageParam: (page) => page.before,
    structuralSharing: (previous, fresh) => replaceEqualDeep(previous, duringRead.applyTo(fresh as RoomPages)),
    throwOnError: throwUnlessRejection,
    refetchOnReconnect: false,
  });
  narrowing.forgetFallback(messages.data !== undefined);
  const shownList = useMemo(() => (messages.data === undefined ? null : shownMessages(messages.data)), [messages.data]);
  latest.current = { header, messages, narrowing };
  const messagesFailure = useReadFailure(messages);
  const headerFailure = useReadFailure(header);
  const reconnectedDuringRead = useRef(false);
  const wasFetching = useRef(false);

  const reconnected = useCallback(async () => {
    const now = latest.current;
    if (now === null) return;
    if (now.messages.isFetching) {
      reconnectedDuringRead.current = true;

      return;
    }
    now.narrowing.clearFailure();
    const interruptedOlder = now.messages.isFetchNextPageError && isNetworkFailure(now.messages.error);
    const headerShown = now.header.data !== undefined;
    const [read, headerRead] = await Promise.all([now.messages.refetch(), headerShown ? null : now.header.refetch()]);
    if (read.isError || headerRead?.isError) return;
    if (headerShown) await now.header.refetch();
    if (interruptedOlder) await now.messages.fetchNextPage();
  }, []);

  useOnReconnect(useCallback(() => void reconnected(), [reconnected]));

  useEffect(() => duringRead.clear, [duringRead]);

  // Čtení doběhlo. Když se mezitím vrátil signál a čtení spadlo na síti, obnoví se jednou po něm;
  // když výpadek přerušil čtení nového zúžení, vrátí se, co bylo vidět.
  useEffect(() => {
    const settled = wasFetching.current && !messages.isFetching;
    wasFetching.current = messages.isFetching;
    if (!settled) return;
    duringRead.clear();
    const outage = messages.isError && isNetworkFailure(messages.error);
    if (reconnectedDuringRead.current) {
      reconnectedDuringRead.current = false;
      if (outage) void reconnected();
    } else if (outage && messages.data === undefined && isRejection(messages.error)) {
      narrowing.interrupted(messages.error);
    }
  });

  /** Promítne zápis nebo vrácení do historie všech zúžení i do odpovědi rozběhlého čtení. */
  const change = (update: (data: RoomPages) => RoomPages) => {
    if (client.isFetching({ queryKey: messagesKey(room) }) > 0) duringRead.record(update);
    client.setQueriesData<RoomPages>({ queryKey: messagesKey(room) }, (data) => (data === undefined ? data : update(data)));
  };

  const narrowFailure = narrowing.failure !== null && !coveredByOfflineBar(online, narrowing.failure.failure, true) ? narrowing.failure : null;
  const failure = narrowFailure?.failure ?? rejectionOrNull(messagesFailure) ?? rejectionOrNull(headerFailure);

  const history: RoomHistory = {
    narrow: narrowing.narrow,
    older: () => {
      const { data, hasNextPage, isFetching, fetchNextPage } = messages;
      if (data === undefined || !hasNextPage || isFetching) return;
      // Ťuknutí během načítání další stránku nepošle podruhé: výchozí `cancelRefetch` by běžící čtení zrušil a poslal nové.
      void fetchNextPage({ cancelRefetch: false });
    },
    retry: () => {
      if (narrowFailure !== null) narrowing.narrow(narrowFailure.wanted);
      else if (messagesFailure !== null) void (messages.isFetchNextPageError ? messages.fetchNextPage() : messages.refetch());
      else if (headerFailure !== null) void header.refetch();
    },
    load: () => {
      void messages.refetch();
      if (header.data === undefined) void header.refetch();
    },
    refreshRoom: () => void header.refetch(),
    write: async (draft, idempotency) => {
      const written = await source.write(draft, idempotency);
      change((data) => withWritten(data, written));
    },
    undo: async (messageId, idempotency) => {
      const returned = await source.undo(messageId, idempotency);
      change((data) => withUndone(data, messageId, returned));

      return returned;
    },
  };

  const state: RoomHistoryState = {
    room: header.data ?? null,
    jobId,
    messages: shownList,
    hasOlder: messages.hasNextPage,
    loading: messages.isFetching,
    failure,
  };

  return { state, history };
}

type Latest = {
  readonly header: UseQueryResult<Room, unknown>;
  readonly messages: UseInfiniteQueryResult<RoomPages, unknown>;
  readonly narrowing: ReturnType<typeof useNarrowing>;
};
