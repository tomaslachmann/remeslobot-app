import { focusManager } from '@tanstack/react-query';
import { useEffect } from 'react';
import { isOnline } from '@/connectivity/onlineSignal';
import { useServices } from '@/services/ServicesContext';

/**
 * Rod účtu doplní server až chvíli po vstupu do firmy (`FillAccountGender` ve frontě, #992). Dokud
 * ho účet nemá, aplikace po návratu do popředí znovu načte `/me`, aby nová řemeslnice nečetla
 * mužské tvary celé první sezení; jakmile rod je, nevolá nic. Rozhodnutí manažera k #992.
 * Návrat do popředí hlásí `focusManager`, kterému ho předává `AppQueryProvider` z `AppState`;
 * ozve se jen při změně, ne při každé události. Rod může chybět natrvalo (model odpoví `unknown`),
 * proto je načtení tiché: výpadek `/me` přihlášeného uživatele nevyhodí na obrazovku „nepodařilo
 * se spojit“. Bez signálu se nevolá vůbec.
 */
export function useMissingGenderRefresh(): void {
  const { session } = useServices();

  useEffect(
    () =>
      focusManager.subscribe((focused) => {
        const state = session.getState();
        if (focused && isOnline() && state.status === 'signedIn' && state.me.gender === null) void session.refresh({ quiet: true });
      }),
    [session],
  );
}
