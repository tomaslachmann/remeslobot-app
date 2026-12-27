import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { isRejection, networkFailure, SERVER_FAILURE_MESSAGE } from '@/api/rejection';
import { isOnline } from '@/connectivity/onlineSignal';
import { useReadFailure } from '@/connectivity/useReadFailure';
import type { PhonePhoto } from '@/photos/PhonePhotos';
import { useServices } from '@/services/ServicesContext';
import { useCatchUp } from './catchUp/useCatchUp';
import { apiConversationSource, type ConversationEntry } from './conversationSource';
import { photoBytes } from './composer/photo/photoBytes';
import { conversationTexts } from './conversationTexts';
import { proposalsKey } from './proposals/proposalSource';
import { forgottenIds } from './rows/kinds/entryKinds';
import { useSupersededToday } from './proposals/superseded/useSupersededToday';
import { answered, closeDraft, handleStreamMessage, type Draft } from './stream/streamHandlers';
import { useForegroundRound } from './stream/useForegroundRound';
import { useThinkingRound } from './thinking/useThinkingRound';

/** Jak dlouho smí rozepsaná odpověď mlčet, než ji Bára dořekne: spadlý worker `done` nepošle. */
export const DRAFT_SILENCE_MS = 30_000;

const NO_ENTRIES: readonly ConversationEntry[] = [];

const noop = () => undefined;

const failureMessage = (error: unknown) => (isRejection(error) ? error.message : SERVER_FAILURE_MESSAGE);

/**
 * Rozhovor řemeslníka s Bárou: stránky dnů z API v cache TanStack Query a stream z gateway.
 * Klíč cache nese i uživatele: rozhovor je soukromý a telefon může střídat účty.
 */
export function useConversation(userId: string, companyId: string, onSignatureRequested: (proposalId: string) => void = noop) {
  const { api, newUuid, openConversationSocket, photos } = useServices();
  const client = useQueryClient();
  const source = useMemo(() => apiConversationSource(api, companyId, newUuid), [api, companyId, newUuid]);
  const key = useMemo(() => ['conversation', userId, companyId], [userId, companyId]);
  const { today, catchUp, reconnected, afterFetch, sent } = useCatchUp(client, key, source);
  const supersededToday = useSupersededToday(client, key, source);
  const days = useInfiniteQuery({
    queryKey: key,
    initialPageParam: null as string | null,
    queryFn: ({ pageParam }) => source.day(pageParam),
    getNextPageParam: (page) => page.previous_day?.date ?? null,
  });
  const readFailure = useReadFailure(days);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [sendError, setSendError] = useState<string | null>(null);
  // Poslední záznam z otevření rozhovoru: co přijde po něm, Bára říká právě teď.
  const [settledSeq, setSettledSeq] = useState<number | null>(null);
  const [streamEnded, setStreamEnded] = useState<ReadonlySet<string>>(new Set());
  const endTurn = useCallback((turnId: string) => setStreamEnded((current) => (current.has(turnId) ? current : new Set(current).add(turnId))), []);
  const resumeTurn = useCallback((turnId: string) => setStreamEnded((current) => (current.has(turnId) ? new Set([...current].filter((ended) => ended !== turnId)) : current)), []);
  // Po výpadku `done` nedokazuje, že věta je vidět: text z výpadku utekl a rozepsanou větu smazal `onOpen`.
  // Konec platí jen u tahu, o kterém od obnovení spojení víme, že jeho věta neutekla: po volání nástroje
  // slyšíme další odpověď od začátku a po chybě věta nepřijde. Text to nedokazuje, po výpadku může být jen
  // konec věty. Karta ostatních čeká na záznam věty, a když nepřijde, na ticho (`useCardReveal`, #678).
  // `null`: výpadek nebyl a platí každý konec.
  const [heardTurns, setHeardTurns] = useState<ReadonlySet<string> | null>(null);
  const turnHeard = useCallback((turnId: string) => setHeardTurns((current) => (current === null || current.has(turnId) ? current : new Set(current).add(turnId))), []);
  const nextOpenFollowsGap = useRef(false);
  const endedTurns = useMemo(() => (heardTurns === null ? streamEnded : new Set([...streamEnded].filter((turnId) => heardTurns.has(turnId)))), [heardTurns, streamEnded]);
  // Tahy, které aplikace viděla ve streamu, z jakékoli události tahu: tah může začít voláním nástroje
  // bez textu a rozepsaná věta po obnovení spojení zmizí dřív, než dorazí záznamy tahu. Karta tahu na
  // větu čeká dál (`conversationRows`).
  const [streamedTurns, setStreamedTurns] = useState<ReadonlySet<string>>(new Set());
  const turnSeen = useCallback((turnId: string) => setStreamedTurns((current) => (current.has(turnId) ? current : new Set(current).add(turnId))), []);
  const liveTurns = useMemo(() => new Set([...streamedTurns].filter((turnId) => !endedTurns.has(turnId))), [endedTurns, streamedTurns]);
  const newestSeq = days.data ? (days.data.pages[0]?.entries.at(-1)?.seq ?? 0) : null;
  if (settledSeq === null && newestSeq !== null) setSettledSeq(newestSeq);
  const forgotten = useMemo(() => forgottenIds(days.data?.pages ?? []), [days.data]);
  const { thinking, thinkingEvents } = useThinkingRound(days.data?.pages[0]?.entries ?? NO_ENTRIES, settledSeq, DRAFT_SILENCE_MS, forgotten);
  // Dokud se přemýšlení přehrává, tah pro karty ještě neskončil: karta počká, až Bára domyslí.
  const playingTurn = thinking.round?.turnId ?? null;
  const shownEndedTurns = useMemo(() => (playingTurn === null ? endedTurns : new Set([...endedTurns].filter((turnId) => turnId !== playingTurn))), [endedTurns, playingTurn]);
  const ids = useRef(new Map<string, string>());
  const wasFetching = useRef(false);
  const olderWanted = useRef(false);
  const round = useForegroundRound();
  // Výchozí `cancelRefetch` by zrušil rozběhnuté načtení dneška a nová zpráva by se neukázala.
  const { fetchNextPage } = days;
  const fetchOlder = useCallback(() => fetchNextPage({ cancelRefetch: false }), [fetchNextPage]);

  useEffect(() => {
    if (wasFetching.current && !days.isFetching) {
      if (olderWanted.current) void fetchOlder();
      olderWanted.current = false;
      afterFetch();
    }
    wasFetching.current = days.isFetching;
  }, [afterFetch, days.isFetching, fetchOlder]);

  const refreshProposals = useCallback(() => void client.invalidateQueries({ queryKey: proposalsKey(userId, companyId) }), [client, companyId, userId]);

  const refreshToday = useCallback(() => client.invalidateQueries({ queryKey: key }), [client, key]);

  // Žádost o podpis se čte z výpisu: list se nabízí až po jeho obnově (#1811).
  const signatureRequested = useCallback(
    (proposalId: string) => void client.invalidateQueries({ queryKey: proposalsKey(userId, companyId) }).then(() => onSignatureRequested(proposalId)),
    [client, companyId, onSignatureRequested, userId],
  );

  const onMessage = useCallback(
    (message: ConversationStreamMessage) => handleStreamMessage(message, { catchUp, today, setDraft, turnSeen, turnHeard, endTurn, resumeTurn, refreshProposals, reloadConversation: () => void refreshToday(), signatureRequested, thinking: thinkingEvents }),
    [catchUp, endTurn, refreshProposals, refreshToday, resumeTurn, signatureRequested, thinkingEvents, today, turnHeard, turnSeen],
  );

  useEffect(
    () =>
      openConversationSocket(companyId, {
        onMessage,
        onOpen: () => {
          // Mezera ve streamu je každé otevření kromě prvního, kterému nepředcházel spadlý pokus
          // (i návrat z pozadí, ten `onClose` nezavolá).
          if (nextOpenFollowsGap.current) setHeardTurns(new Set());
          nextOpenFollowsGap.current = true;
          // Kousky textu z výpadku jsou pryč; celá odpověď přijde jako záznam. Smazat hned, ne až po
          // dočtení: tah po obnovení může mluvit dál a nový text by se přilepil k useknuté větě.
          setDraft(null);
          // Výpis až po dočtení. `turn_id` návrhu (#651) samo nestačí: tah platí, jen když ho rozhovor
          // zná z řádku dneška, z rozepsané věty nebo ze streamu (`liveTurns`, `conversationRows`),
          // jinak je to tah u zákazníka nebo Hlídače, na jehož větu se nečeká. Rozepsaná věta je teď
          // pryč a tah zná jen `liveTurns`: karta pod ní čeká dál, i když výpis předběhne záznamy tahu
          // z výpadku nebo další text tahu (`isHeld`). Konec tahu z výpadku stream nepošle a ten po něm kartu
          // nepustí (`heardTurns`): když nepřijde ani věta, kartu po tichu ukáže `useCardReveal`.
          void reconnected().then(refreshProposals);
        },
        onClose: () => {
          // I první pokus o spojení, který spadl: tah mezitím běží a stream z něj ukáže jen konec.
          nextOpenFollowsGap.current = true;
          setDraft(closeDraft);
        },
      }),
    [companyId, onMessage, openConversationSocket, reconnected, refreshProposals, round],
  );

  useEffect(() => {
    if (draft === null || draft.closed) return undefined;
    const timer = setTimeout(() => setDraft(closeDraft), DRAFT_SILENCE_MS);

    return () => clearTimeout(timer);
  }, [draft]);

  /** Doručí zprávu, případně s fotkou; opakování po neúspěchu nese stejné ID, server nezaloží druhou. */
  const deliver = useCallback(
    async (text: string, photo: PhonePhoto | null): Promise<boolean> => {
      const content = photo === null ? text : `${photo.uri}\n${text}`;
      const id = ids.current.get(content) ?? newUuid();
      ids.current.set(content, id);
      try {
        sent(await (photo === null ? source.send(id, text) : source.sendPhoto(id, text, await photoBytes(photos, photo))));
        ids.current.delete(content);
        setSendError(null);

        return true;
      } catch (error) {
        setSendError(failureMessage(error));

        return false;
      }
    },
    [newUuid, photos, sent, source],
  );

  /**
   * Pošle zprávu, případně s fotkou. Bez signálu nezačne (`false`) a text zůstane v poli: čekající zpráva by po připojení
   * odešla sama (ADR 0043).
   */
  const send = useCallback(
    (text: string, photo: PhonePhoto | null = null): Promise<boolean> | false => {
      if (isOnline()) return deliver(text, photo);
      setSendError(networkFailure.message);

      return false;
    },
    [deliver],
  );

  const pages = useMemo(() => days.data?.pages ?? [], [days.data]);
  // Koncept, který má záznam (nebo jehož tah byl smazán), se zahodí, ne jen skryje: po výmazu záznam text nemá
  // a koncept by se s původním textem ukázal znovu (#1569).
  const spent = draft !== null && (forgotten.has(draft.turnId) || answered(draft, pages[0]?.entries ?? []));
  if (spent) setDraft(null);

  return {
    /** Stránky dnů od dneška po nejstarší načtený; `null`, dokud nic nedorazilo. */
    pages: days.data ? pages : null,
    draft: spent ? null : draft,
    /** Tahy a záznamy, jejichž obsah z rozhovoru zmizel (`forgottenIds`). */
    forgotten,
    settledSeq: settledSeq ?? 0,
    /** Nejnovější záznam dneška; `null`, dokud nic nedorazilo. */
    newestSeq,
    /** Tahy, o kterých stream řekl, že skončily (`done`, `error`), a po výpadku jen ty, jejichž konci jde věřit; ticho si hlídá `useCardReveal`. Tah, který ještě domýšlí, tu není. */
    endedTurns: shownEndedTurns,
    /** Tahy, které aplikace viděla ve streamu a které neskončily, po výpadku i ty, jejichž konci nejde věřit; i bez textu a i když rozepsaná věta zmizela. */
    liveTurns,
    /** Co Bára právě promýšlí a co už domyslela (`placeThinking`). */
    thinking,
    loading: days.isPending,
    error: sendError ?? (readFailure ? failureMessage(readFailure) : null),
    clearSendError: useCallback(() => setSendError(null), []),
    /** Řekne, proč teď nejde poslat další: předchozí zpráva ještě odchází. Výsledek zprávy to přepíše. */
    explainBusy: useCallback(() => setSendError(conversationTexts.stillSending), []),
    send,
    seen: source.seen,
    /** Načte dnešek znovu ze serveru (údaje, které z řádků nevyčtu: nepřítomnost v hlavičce). */
    refreshToday,
    /** Nahrazené otázky dneška přímo ze serveru; zapíše je i do dne v cache. */
    supersededToday,
    retry: () => void days.refetch(),
    // Klepnutí během načítání by se ztratilo, starší den se načte hned po něm.
    loadOlder: () => {
      if (days.isFetchingNextPage) return;
      if (days.isFetching) olderWanted.current = true;
      else void fetchOlder();
    },
  };
}
