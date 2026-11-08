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
 * Poslední záznam, který čtenář minul: všechno nad posledním viditelným řádkem, ale nic z toho, co je
 * ještě pod ním. Pořadí na obrazovce není pořadí `seq`, věta je nad kartou, i když se uložila po ní.
 * Hledá se v aktuálních řádcích podle `seq`, ne podle `index` z `viewableItems`: seznam se ozve jen
 * při změně viditelných klíčů, takže po dočtení starších dnů by byl `index` zastaralý.
 */
function passedSeq(rows: readonly Row[], visible: readonly number[]): number {
  const last = rows.findLastIndex(({ seq }) => seq !== undefined && visible.includes(seq));
  const seqs = (part: readonly Row[]) => part.flatMap(({ seq }) => seq ?? []);
  const passed = Math.max(0, ...seqs(rows.slice(0, last + 1)));

  return Math.min(passed, Math.min(...seqs(rows.slice(last + 1))) - 1);
}

/**
 * Hlásí Minule (#220): poslední záznam, který byl opravdu vidět na obrazovce, ne otevření
 * aplikace. Kdo aplikaci otevře a hned zavře, nic neviděl a věta o změnách ho příště upozorní
 * znovu. Neúspěch se neopakuje sám, zkusí se při dalším posunu. `limit`: novější záznam se zatím
 * nesmí nahlásit (za ním je karta, která ještě není vidět). `rows`: řádky v pořadí na obrazovce.
 * `focused`: obrazovka je vidět; překrytá místností nic nehlásí, i když seznam dál běží.
 */
export function useReportSeen(seen: (seq: number) => Promise<unknown>, rows: readonly Row[], limit: number, focused: boolean) {
  const report = useRef(seen);
  const allowed = useRef(limit);
  const onScreen = useRef(focused);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const reported = useRef(0);
  const listed = useRef(rows);
  const visible = useRef<readonly number[]>([]);

  useEffect(() => {
    report.current = seen;
  }, [seen]);

  useEffect(() => {
    listed.current = rows;
  }, [rows]);

  const cancel = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
  }, []);

  const schedule = useCallback(() => {
    cancel();
    // Kdo aplikaci opustil nebo má rozhovor překrytý, nic dalšího neviděl, ať se hlášení naplánuje odkudkoli.
    if (AppState.currentState !== 'active' || !onScreen.current) return;
    const newest = Math.min(passedSeq(listed.current, visible.current), allowed.current);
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

  // Překrytí zruší čekající hlášení. Po návratu se počítá znovu: seznam se bez změny řádků neozve.
  useEffect(() => {
    onScreen.current = focused;
    schedule();
  }, [focused, schedule]);

  // Po uvolnění limitu se seznam sám neozve: věta, která už je na obrazovce, se viditelnosti nezměnila.
  useEffect(() => {
    allowed.current = limit;
    schedule();
  }, [limit, schedule]);

  // Odchod z aplikace zruší čekající hlášení, i když na iOS časovač běží v pozadí dál. Po návratu se
  // počítá znovu: seznam se ozve jen při změně řádků, a ty se bez posunu nezmění.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', schedule);

    return () => {
      cancel();
      subscription.remove();
    };
  }, [cancel, schedule]);

  return useCallback(
    ({ viewableItems }: { viewableItems: readonly { item: Row }[] }) => {
      visible.current = viewableItems.flatMap(({ item }) => item.seq ?? []);
      schedule();
    },
    [schedule],
  );
}
