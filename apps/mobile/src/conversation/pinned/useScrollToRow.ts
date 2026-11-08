import { useCallback, useEffect, useRef, type RefObject } from 'react';
import type { FlatList } from 'react-native';

/** Kolikrát se posun zkusí znovu, když řádek ještě není změřený, a za jak dlouho se dorovná. */
const MAX_RETRIES = 3;
const RETRY_AFTER_MS = 120;

type IndexFailure = { readonly index: number; readonly averageItemLength: number };

/**
 * Sjede k řádku seznamu tak, aby stál nahoře pod `clearance` (co seznam nahoře překrývá). Řádky mají různou výšku a seznam je virtuální: k řádku,
 * který ještě nezměřil, neumí, `onScrollToIndexFailed` proto skočí na odhad a až se okolí vykreslí, zkusí to znovu.
 */
export function useScrollToRow<Item>(list: RefObject<FlatList<Item> | null>, clearance: number) {
  const retries = useRef(0);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const cancel = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
  }, []);
  const scroll = useCallback((index: number) => list.current?.scrollToIndex({ index, animated: true, viewPosition: 0, viewOffset: clearance }), [clearance, list]);

  useEffect(() => cancel, [cancel]);

  const scrollToRow = useCallback(
    (index: number) => {
      cancel();
      retries.current = 0;
      scroll(index);
    },
    [cancel, scroll],
  );

  const onScrollToIndexFailed = useCallback(
    ({ index, averageItemLength }: IndexFailure) => {
      if (retries.current >= MAX_RETRIES) return;
      retries.current++;
      list.current?.scrollToOffset({ offset: averageItemLength * index, animated: false });
      timer.current = setTimeout(() => scroll(index), RETRY_AFTER_MS);
    },
    [list, scroll],
  );

  return { scrollToRow, onScrollToIndexFailed };
}
