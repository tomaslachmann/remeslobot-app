import { useCallback, useEffect, useRef } from 'react';
import { AppState } from 'react-native';

/**
 * Odložená práce nad tím, co je na obrazovce: běží, jen když se na to řemeslník opravdu dívá. Odchod
 * z aplikace nebo překrytí (`onScreen`) čekající práci zruší, i když na iOS časovač běží v pozadí dál.
 * Po návratu se naplánuje znovu: seznam se bez změny řádků sám neozve. `plan` je stálá funkce, dostane
 * poslední viditelné položky a vrátí práci, nebo `null`, když není co dělat. `reschedule`: změnilo se
 * něco jiného, na čem práce závisí.
 */
export function useDeferredOnScreen<Item>(plan: (visible: readonly Item[]) => (() => void) | null, delayMs: number, onScreen: boolean) {
  const inView = useRef(onScreen);
  const visible = useRef<readonly Item[]>([]);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const cancel = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
  }, []);

  const reschedule = useCallback(() => {
    cancel();
    if (AppState.currentState !== 'active' || !inView.current) return;
    const work = plan(visible.current);
    if (work !== null) timer.current = setTimeout(work, delayMs);
  }, [cancel, delayMs, plan]);

  useEffect(() => {
    inView.current = onScreen;
    reschedule();
  }, [onScreen, reschedule]);

  useEffect(() => {
    const subscription = AppState.addEventListener('change', reschedule);

    return () => {
      cancel();
      subscription.remove();
    };
  }, [cancel, reschedule]);

  const setVisible = useCallback(
    (items: readonly Item[]) => {
      visible.current = items;
      reschedule();
    },
    [reschedule],
  );

  return { setVisible, reschedule };
}
