import { useCallback, useEffect, useRef } from 'react';

/** Jak dlouho musí záznam zůstat na obrazovce, aby se počítal za viděný. */
export const SEEN_AFTER_MS = 1_000;

/** Seznam ho musí dostat jako stálou hodnotu, za běhu se měnit nesmí. */
export const seenViewability = { itemVisiblePercentThreshold: 50 };

type Row = { readonly seq?: number };

/**
 * Hlásí Minule (#220): poslední záznam, který byl opravdu vidět na obrazovce, ne otevření
 * aplikace. Kdo aplikaci otevře a hned zavře, nic neviděl a věta o změnách ho příště upozorní
 * znovu. Neúspěch se neopakuje sám, zkusí se při dalším posunu.
 */
export function useReportSeen(seen: (seq: number) => Promise<unknown>) {
  const report = useRef(seen);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const reported = useRef(0);

  useEffect(() => {
    report.current = seen;
  }, [seen]);

  useEffect(
    () => () => {
      if (timer.current !== null) clearTimeout(timer.current);
    },
    [],
  );

  return useCallback(({ viewableItems }: { viewableItems: readonly { item: Row }[] }) => {
    if (timer.current !== null) clearTimeout(timer.current);
    const newest = Math.max(0, ...viewableItems.map(({ item }) => item.seq ?? 0));
    if (newest <= reported.current) return;
    timer.current = setTimeout(() => {
      report.current(newest).then(
        () => {
          reported.current = Math.max(reported.current, newest);
        },
        () => undefined,
      );
    }, SEEN_AFTER_MS);
  }, []);
}
