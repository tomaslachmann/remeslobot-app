import { focusManager } from '@tanstack/react-query';
import { useCallback, useEffect } from 'react';
import { isOnline } from '@/connectivity/onlineSignal';
import { useOnReconnect } from '@/connectivity/useOnReconnect';
import { useServices } from '@/services/ServicesContext';

/**
 * Po návratu do popředí a po návratu signálu přihlášená aplikace znovu načte `/me`: server v něm mezitím
 * mohl doplnit rod účtu (`FillAccountGender` ve frontě, #992) a parťák si mohl změnit jméno v tahu, jehož
 * konec aplikace neviděla nebo po kterém se `/me` nepovedlo (#457). Návrat do popředí hlásí `focusManager`,
 * kterému ho předává `AppQueryProvider` z `AppState`; ozve se jen při změně, ne při každé události.
 * Načtení je tiché: výpadek `/me` přihlášeného uživatele nevyhodí na obrazovku „nepodařilo se spojit“.
 * Bez signálu se nevolá vůbec.
 */
export function useMeRefresh(): void {
  const { session } = useServices();
  const refresh = useCallback(() => {
    if (isOnline() && session.getState().status === 'signedIn') void session.refresh({ quiet: true });
  }, [session]);

  useEffect(
    () =>
      focusManager.subscribe((focused) => {
        if (focused) refresh();
      }),
    [refresh],
  );
  useOnReconnect(refresh);
}
