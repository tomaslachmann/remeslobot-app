import type { InfiniteData, QueryClient, QueryKey } from '@tanstack/react-query';
import { useCallback, useEffect, useRef } from 'react';
import { ENTRIES_PAGE, type ConversationDay, type ConversationEntry, type ConversationSource } from '../conversationSource';
import { FIRST_RETRY_MS, LONGEST_RETRY_MS } from '../stream/conversationSocket';

type Days = InfiniteData<ConversationDay, string | null>;

/** Záznamy dne doplněné o nové, seřazené podle `seq`, bez dvojitých (odpověď na PUT a stream). */
function withEntries(day: ConversationDay, added: readonly ConversationEntry[]): ConversationDay {
  const bySeq = new Map([...day.entries, ...added].map((entry) => [entry.seq, entry]));

  return { ...day, entries: [...bySeq.values()].sort((a, b) => a.seq - b.seq) };
}

/**
 * Dočítání rozhovoru po kurzoru `seq` do cache dnů. Kurzor je poslední záznam, který přišel čtením:
 * vlastní zpráva z odpovědi na PUT má vyšší `seq` než odpověď Báry, která se ještě nedočetla,
 * a kurzor přes ni posouvat nesmí. Načítání dne přepíše cache svým snímkem, proto se během něj
 * nedočítá a po něm se dočte, co mezitím přibylo. Neúspěch se opakuje s rostoucím čekáním.
 */
export function useCatchUp(client: QueryClient, key: QueryKey, source: Pick<ConversationSource, 'entriesAfter'>) {
  const sentOnly = useRef(new Set<number>());
  const phase = useRef<'idle' | 'running' | 'again'>('idle');
  const stale = useRef(false);
  const reloadEmptyDay = useRef(false);
  const retry = useRef<{ timer: ReturnType<typeof setTimeout> | null; wait: number }>({ timer: null, wait: FIRST_RETRY_MS });

  const today = useCallback(() => client.getQueryData<Days>(key)?.pages[0]?.entries ?? [], [client, key]);
  const fetching = useCallback(() => client.isFetching({ queryKey: key }) > 0, [client, key]);

  const absorb = useCallback(
    (entries: readonly ConversationEntry[]) => {
      if (fetching()) stale.current = true;
      client.setQueryData<Days>(key, (data) =>
        data ? { ...data, pages: data.pages.map((page, index) => (index === 0 ? withEntries(page, entries) : page)) } : data,
      );
    },
    [client, fetching, key],
  );

  const run = useCallback(async () => {
    if (phase.current !== 'idle') {
      phase.current = 'again';

      return;
    }
    if (retry.current.timer !== null) clearTimeout(retry.current.timer);
    retry.current.timer = null;
    try {
      do {
        phase.current = 'running';
        if (fetching()) {
          stale.current = true;
          break;
        }
        const cursor = today().findLast((entry) => !sentOnly.current.has(entry.seq))?.seq;
        // Prázdný den kurzor nemá: `after_seq=0` by vrátilo celou historii, načte se znovu.
        if (cursor === undefined) {
          if (reloadEmptyDay.current) await client.invalidateQueries({ queryKey: key });
          reloadEmptyDay.current = false;
          continue;
        }
        reloadEmptyDay.current = false;
        const added = await source.entriesAfter(cursor);
        added.forEach((entry) => sentOnly.current.delete(entry.seq));
        absorb(added);
        if (added.length === ENTRIES_PAGE) phase.current = 'again';
      } while ((phase.current as string) === 'again');
      retry.current.wait = FIRST_RETRY_MS;
    } catch {
      retry.current.timer = setTimeout(() => void run(), retry.current.wait);
      retry.current.wait = Math.min(retry.current.wait * 2, LONGEST_RETRY_MS);
    } finally {
      phase.current = 'idle';
    }
  }, [absorb, client, fetching, key, source, today]);

  useEffect(
    () => () => {
      if (retry.current.timer !== null) clearTimeout(retry.current.timer);
    },
    [],
  );

  return {
    today,
    /** Něco přibylo na serveru (zpráva streamu, otevření spojení). */
    catchUp: useCallback(() => {
      reloadEmptyDay.current = true;
      void run();
    }, [run]),
    /** Načítání dne doběhlo: dočte, co jeho snímek nezná nebo přepsal. */
    afterFetch: useCallback(() => {
      if (!stale.current) return;
      stale.current = false;
      void run();
    }, [run]),
    /** Vlastní zpráva z odpovědi na PUT: je vidět hned, kurzor neposouvá. */
    sent: useCallback(
      (entry: ConversationEntry) => {
        sentOnly.current.add(entry.seq);
        if (client.getQueryData<Days>(key) === undefined) stale.current = true;
        absorb([entry]);
      },
      [absorb, client, key],
    ),
    /** Snímek dne ze serveru: co v něm je, přišlo čtením. */
    confirmDay: useCallback((day: ConversationDay) => {
      day.entries.forEach((entry) => sentOnly.current.delete(entry.seq));

      return day;
    }, []),
  };
}
