import { useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useServices } from '@/services/ServicesContext';

/**
 * Když přihlášená část aplikace zmizí (odhlášení, vypršení tokenu), zapomene všechno, co načetla ze
 * serveru: cache dotazů je jen v paměti (`AppQueryProvider`), takže po `clear` v telefonu nezůstanou
 * data účtu ani firmy (#315). Volá ho rozvržení přihlášeného uživatele; jeho obrazovky se odpojují
 * s ním, nic tedy hned znovu nenačítají. Smaže i stažený export dat firmy (#1623).
 */
export function useForgetDataOnSignOut(): void {
  const client = useQueryClient();
  const { archiveSharer } = useServices();

  useEffect(
    () => () => {
      client.clear();
      archiveSharer.clear();
    },
    [client, archiveSharer],
  );
}
