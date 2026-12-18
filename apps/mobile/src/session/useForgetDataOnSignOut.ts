import { useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';

/**
 * Když přihlášená část aplikace zmizí (odhlášení, vypršení tokenu), zapomene všechno, co načetla ze
 * serveru: cache dotazů je jen v paměti (`AppQueryProvider`), takže po `clear` v telefonu nezůstanou
 * data účtu ani firmy (#315). Volá ho rozvržení přihlášeného uživatele; jeho obrazovky se odpojují
 * s ním, nic tedy hned znovu nenačítají.
 */
export function useForgetDataOnSignOut(): void {
  const client = useQueryClient();

  useEffect(() => () => client.clear(), [client]);
}
