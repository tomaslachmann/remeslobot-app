import { useCallback, useEffect, useRef, type RefObject } from 'react';
import type { FlatList } from 'react-native';

/** Kolikrát se posun smí zopakovat a za jak dlouho po skoku na odhad. */
const MAX_RETRIES = 3;
const RETRY_AFTER_MS = 120;

type IndexFailure = { readonly index: number; readonly averageItemLength: number };

/**
 * Sjede k řádku podle klíče tak, aby stál nahoře pod `clearance` (co seznam nahoře překrývá). Řádky
 * mají různou výšku a seznam je virtuální: k nezměřenému úseku jede jen podle odhadu a nemusí se
 * trefit, za poslední změřený řádek nejede vůbec. Volající proto po dojetí řekne `retry`, když cíl
 * pořád nevidí, a neúspěch skočí na odhad. Pokusů je omezený počet a každý hledá řádek znovu podle
 * klíče; když mezitím zmizel, cíl končí. Nic z toho neslibuje, že řádek přijede.
 */
export function useScrollToRow<Row extends { readonly key: string }>(list: RefObject<FlatList<Row> | null>, rows: readonly Row[], clearance: number) {
  const latest = useRef({ rows, clearance });
  const target = useRef<string | null>(null);
  const retries = useRef(0);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    latest.current = { rows, clearance };
  }, [clearance, rows]);

  const cancelTimer = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
  }, []);

  useEffect(() => cancelTimer, [cancelTimer]);

  const scroll = useCallback(() => {
    const index = latest.current.rows.findIndex(({ key }) => key === target.current);
    if (index === -1) target.current = null;
    else list.current?.scrollToIndex({ index, animated: true, viewPosition: 0, viewOffset: latest.current.clearance });
  }, [list]);

  const scrollToRow = useCallback(
    (key: string) => {
      cancelTimer();
      target.current = key;
      retries.current = 0;
      scroll();
    },
    [cancelTimer, scroll],
  );

  const spendRetry = useCallback(() => {
    if (target.current === null || retries.current >= MAX_RETRIES) return false;
    retries.current++;

    return true;
  }, []);

  /** Seznam dojel a cíl pořád není vidět. */
  const retry = useCallback(() => {
    if (spendRetry()) scroll();
  }, [scroll, spendRetry]);

  /** Cíl přijel, nebo si řemeslník seznam posouvá sám. */
  const stop = useCallback(() => {
    cancelTimer();
    target.current = null;
  }, [cancelTimer]);

  const onScrollToIndexFailed = useCallback(
    ({ index, averageItemLength }: IndexFailure) => {
      if (!spendRetry()) return;
      list.current?.scrollToOffset({ offset: averageItemLength * index, animated: false });
      timer.current = setTimeout(scroll, RETRY_AFTER_MS);
    },
    [list, scroll, spendRetry],
  );

  const scrollTarget = useCallback(() => target.current, []);

  return { scrollToRow, retry, stop, scrollTarget, onScrollToIndexFailed };
}
