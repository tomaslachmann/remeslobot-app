import { useCallback, useEffect, useRef } from 'react';
import { AppState } from 'react-native';

/** Jak dlouho musí záznam zůstat na obrazovce, aby se počítal za viděný. */
export const SEEN_AFTER_MS = 1_000;

/**
 * Seznam ho musí dostat jako stálou hodnotu, za běhu se měnit nesmí. Čtvrtina řádku stačí, ať se
 * počítá i věta vyšší než obrazovka; na obrazovce pak ještě musí zůstat {@link SEEN_AFTER_MS}.
 */
export const seenViewability = { itemVisiblePercentThreshold: 25 };

type Row = { readonly seq?: number };

/**
 * Hlásí Minule (#220): poslední záznam, který byl opravdu vidět na obrazovce, ne otevření
 * aplikace. Kdo aplikaci otevře a hned zavře, nic neviděl a věta o změnách ho příště upozorní
 * znovu. Neúspěch se neopakuje sám, zkusí se při dalším posunu. `limit`: novější záznam se zatím
 * nesmí nahlásit (za ním je karta, která ještě není vidět).
 */
export function useReportSeen(seen: (seq: number) => Promise<unknown>, limit: number = Number.POSITIVE_INFINITY) {
  const report = useRef(seen);
  const allowed = useRef(limit);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const reported = useRef(0);
  const newestVisible = useRef(0);

  useEffect(() => {
    report.current = seen;
  }, [seen]);

  const cancel = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
  }, []);

  const schedule = useCallback(() => {
    cancel();
    const newest = Math.min(newestVisible.current, allowed.current);
    if (newest <= reported.current) return;
    timer.current = setTimeout(() => {
      report.current(newest).then(
        () => {
          reported.current = Math.max(reported.current, newest);
        },
        () => undefined,
      );
    }, SEEN_AFTER_MS);
  }, [cancel]);

  // Po uvolnění limitu se seznam sám neozve: věta, která už je na obrazovce, se viditelnosti nezměnila.
  useEffect(() => {
    allowed.current = limit;
    schedule();
  }, [limit, schedule]);

  // Kdo aplikaci opustil, nic dalšího neviděl, ani když na iOS časovač běží v pozadí dál. Po návratu
  // se počítá znovu: seznam se ozve jen při změně řádků, a ty se bez posunu nezmění.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', (status) => {
      if (status === 'active') schedule();
      else cancel();
    });

    return () => {
      cancel();
      subscription.remove();
    };
  }, [cancel, schedule]);

  return useCallback(
    ({ viewableItems }: { viewableItems: readonly { item: Row }[] }) => {
      newestVisible.current = Math.max(0, ...viewableItems.map(({ item }) => item.seq ?? 0));
      schedule();
    },
    [schedule],
  );
}
