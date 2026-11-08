import { useCallback, useRef, useState } from 'react';
import { useOnReconnect } from '@/connectivity/useOnReconnect';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { Screen } from '@/ui/screen/Screen';

/**
 * Uživatel je přihlášený, ale server teď neodpovídá. Moje rozhodnutí (implementace): jen „zkusit
 * znovu“. Po připojení to obrazovka zkusí sama, `/me` není dotaz TanStack. Signál, který se vrátí
 * během rozběhlého pokusu, spustí další: ten rozběhlý mohl selhat ještě bez signálu.
 */
export function UnreachableScreen() {
  const { session } = useServices();
  const [busy, setBusy] = useState(false);

  const running = useRef(false);
  const wanted = useRef(false);

  const retry = useCallback(async () => {
    wanted.current = true;
    if (running.current) return;
    running.current = true;
    setBusy(true);
    while (wanted.current && session.getState().status === 'unreachable') {
      wanted.current = false;
      await session.refresh();
    }
    running.current = false;
    setBusy(false);
  }, [session]);

  useOnReconnect(retry);

  return (
    <Screen
      title="Nepodařilo se spojit se serverem."
      subtitle="Zkontroluj signál a zkus to znovu."
      actions={<Button label="Zkusit znovu" onPress={() => void retry()} busy={busy} />}
    />
  );
}
