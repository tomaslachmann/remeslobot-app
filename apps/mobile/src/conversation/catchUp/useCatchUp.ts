import type { InfiniteData, QueryClient, QueryKey } from '@tanstack/react-query';
import { useCallback, useEffect, useRef } from 'react';
import { isTemporaryFailure } from '@/api/rejection';
import { ENTRIES_PAGE, type ConversationDay, type ConversationEntry, type ConversationSource } from '@/conversation/conversationSource';
import { FIRST_RETRY_MS, LONGEST_RETRY_MS } from '@/conversation/stream/conversationSocket';

export type Days = InfiniteData<ConversationDay, string | null>;

/** Záznamy dne doplněné o nové, seřazené podle `seq`, bez dvojitých (odpověď na PUT a stream). */
function withEntries(day: ConversationDay, added: readonly ConversationEntry[]): ConversationDay {
  const bySeq = new Map([...day.entries, ...added].map((entry) => [entry.seq, entry]));

  return { ...day, entries: [...bySeq.values()].sort((a, b) => a.seq - b.seq) };
}

/**
 * Dočítání rozhovoru po kurzoru `seq` do cache dnů. Kurzor je poslední záznam, který přišel čtením:
 * vlastní zpráva z odpovědi na PUT má vyšší `seq` než odpověď Báry, která se ještě nedočetla,
 * a kurzor přes ni posouvat nesmí. Zpráva z kurzoru vypadne, až ji dočtení vrátí. Načítání dne přepíše
 * cache svým snímkem, proto se během něj nedočítá a po něm se dočte, co mezitím přibylo. Výpadek se
 * opakuje s rostoucím čekáním, odmítnutí serveru až s další událostí.
 */
export function useCatchUp(client: QueryClient, key: QueryKey, source: Pick<ConversationSource, 'entriesAfter'>) {
  const sentOnly = useRef(new Set<number>());
  const phase = useRef<'idle' | 'running' | 'again'>('idle');
  const stale = useRef(false);
  const reloadEmptyDay = useRef(false);
  const unmounted = useRef(false);
  const serverAlive = useRef(false);
  const retry = useRef<{ timer: ReturnType<typeof setTimeout> | null; wait: number }>({ timer: null, wait: FIRST_RETRY_MS });

  const today = useCallback(() => client.getQueryData<Days>(key)?.pages[0]?.entries ?? [], [client, key]);
  const fetching = useCallback(() => client.isFetching({ queryKey: key }) > 0, [client, key]);
  // První načtení selhalo: nic se samo neopakuje, jinak by se střídala chyba s načítáním. Zkusí to
  // tlačítko, nebo jednou událost, která dokazuje, že server žije.
  const dayMissing = useCallback(() => client.getQueryData<Days>(key) === undefined, [client, key]);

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
        if (dayMissing()) break;
        const cursor = today().findLast((entry) => !sentOnly.current.has(entry.seq))?.seq;
        // Prázdný den kurzor nemá: `after_seq=0` by vrátilo celou historii, načte se znovu.
        if (cursor === undefined) {
          if (reloadEmptyDay.current) {
            // Příznak se nuluje před čekáním: událost během načítání ho znovu nastaví a kolo se zopakuje.
            reloadEmptyDay.current = false;
            await client.invalidateQueries({ queryKey: key }, { throwOnError: true });
          }
          continue;
        }
        reloadEmptyDay.current = false;
        const added = await source.entriesAfter(cursor);
        added.forEach((entry) => sentOnly.current.delete(entry.seq));
        absorb(added);
        if (added.length === ENTRIES_PAGE) phase.current = 'again';
      } while ((phase.current as string) === 'again');
      retry.current.wait = FIRST_RETRY_MS;
    } catch (error) {
      reloadEmptyDay.current = true;
      if (!unmounted.current && isTemporaryFailure(error)) {
        retry.current.timer = setTimeout(() => void run(), retry.current.wait);
        retry.current.wait = Math.min(retry.current.wait * 2, LONGEST_RETRY_MS);
      }
    } finally {
      phase.current = 'idle';
    }
  }, [absorb, client, dayMissing, fetching, key, source, today]);

  const start = useCallback(() => {
    reloadEmptyDay.current = true;

    return run();
  }, [run]);

  /** Server žije, ale den se nenačetl. Běžící první načtení může ještě selhat, pak se zkusí jednou po něm. */
  const refreshMissingDay = useCallback(() => {
    if (fetching()) {
      serverAlive.current = true;
      stale.current = true;
    } else void client.invalidateQueries({ queryKey: key });
  }, [client, fetching, key]);

  useEffect(() => {
    unmounted.current = false;

    return () => {
      unmounted.current = true;
      if (retry.current.timer !== null) clearTimeout(retry.current.timer);
    };
  }, []);

  return {
    today,
    /** Něco přibylo na serveru (zpráva streamu). */
    catchUp: useCallback(() => {
      if (dayMissing()) refreshMissingDay();
      else void start();
    }, [dayMissing, refreshMissingDay, start]),
    /**
     * Spojení se otevřelo, mohlo něco přijít. Samo o sobě nedokazuje, že API žije. Splní se po tomhle
     * pokusu o dočtení, ne po dočtení všeho: běží-li načítání dne nebo pokus selže, dočte se později. Nikdy neselže.
     */
    reconnected: useCallback(async () => {
      if (!dayMissing() || fetching()) await start();
    }, [dayMissing, fetching, start]),
    /** Načítání dne doběhlo: dočte, co jeho snímek nezná nebo přepsal. */
    afterFetch: useCallback(() => {
      if (!stale.current) return;
      stale.current = false;
      const alive = serverAlive.current;
      serverAlive.current = false;
      if (dayMissing() && alive) {
        refreshMissingDay();

        return;
      }
      // Snímek mohl zapsané přepsat i na prázdný den, kde kurzor není.
      void start();
    }, [dayMissing, refreshMissingDay, start]),
    /** Vlastní zpráva z odpovědi na PUT: je vidět hned, kurzor neposouvá. */
    sent: useCallback(
      (entry: ConversationEntry) => {
        sentOnly.current.add(entry.seq);
        if (dayMissing()) refreshMissingDay();
        absorb([entry]);
      },
      [absorb, dayMissing, refreshMissingDay],
    ),
  };
}
