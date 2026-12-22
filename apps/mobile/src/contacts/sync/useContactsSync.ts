import { hashKey, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo } from 'react';
import { contactsAccess, phoneContacts } from '@/access/kinds/contacts/contactsAccess';
import { useAccessGrants } from '@/account/accessGrants/useAccessGrants';
import { accountKey } from '@/account/overview/useAccountOverview';
import { isRejection, rejectionOf } from '@/api/rejection';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import type { SecretStore } from '@/storage/SecretStore';
import type { Sha256 } from '../hash/contactHash';
import { syncContacts, type ContactAccess } from './syncContacts';

/** Co aplikace ví o synchronizaci kontaktů člena ve firmě. */
export type ContactsSync = {
  /** S jakým přístupem telefonu poslední synchronizace doběhla; `null` bez uděleného přístupu a dokud žádná nedoběhla. */
  readonly access: ContactAccess | null;
  /** Poslední pokus se nepovedl (síť, server, čtení kontaktů). Nic nečeká ve frontě, další pokus je `retry`. */
  readonly failed: boolean;
  readonly running: boolean;
  readonly retry: () => void;
  /** Otevře systémový výběr dalších kontaktů (omezený přístup na iOS) a pak synchronizuje znovu. */
  readonly chooseMore: () => void;
};

// Nativní moduly se načítají až při synchronizaci, jako u žádosti o oprávnění (`nativeAccess`): v testech se nenačtou.
// Modul otisků se načte jednou, ne pro každé číslo zvlášť.
let cryptoModule: Promise<typeof import('expo-crypto')> | undefined;
const nativeSha256: Sha256 = async (data) => {
  const Crypto = await (cryptoModule ??= import('expo-crypto'));

  return new Uint8Array(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, data as Uint8Array<ArrayBuffer>));
};
const nativeStore = async () => (await import('@/storage/secureStore')).secureStore;
const store: SecretStore = {
  get: async (key) => (await nativeStore()).get(key),
  set: async (key, value) => (await nativeStore()).set(key, value),
  delete: async (key) => (await nativeStore()).delete(key),
};

/**
 * Je přístup ke kontaktům na serveru udělený? „Povolit“ na kartě nabídky ho udělí mimo Účet: dokud udělený není, po každém
 * načtení návrhů se přístupy načtou znovu.
 */
function useContactsGranted(companyId: string): boolean {
  const client = useQueryClient();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const { grants, retry: reloadGrants } = useAccessGrants(companyId);
  const granted = grants?.some((grant) => grant.kind === 'contacts' && grant.state === 'granted') === true;

  useEffect(() => {
    if (granted || userId === null) return undefined;
    const proposals = hashKey(proposalsKey(userId, companyId));

    return client.getQueryCache().subscribe((event) => {
      if (event.type === 'updated' && event.action.type === 'success' && event.query.queryHash === proposals) reloadGrants();
    });
  }, [client, companyId, granted, reloadGrants, userId]);

  return granted;
}

/**
 * Synchronizace kontaktů telefonu (#238) jako dotaz TanStack pod klíčem Účtu: běží, jen když je přístup ke kontaktům
 * na serveru udělený (`granted`) a sestavení aplikace kontakty umí. Spustí se po udělení přístupu (z Účtu i z karty
 * nabídky), při startu aplikace, při otevření Účtu, po návratu do popředí a po připojení; nic si neodkládá (ADR 0043).
 * Vypnutý přístup nesynchronizuje: otisky při vypnutí smazal server. Rozhovor ji drží v chodu
 * ({@link ContactsSyncRunner}), Účet ukazuje její stav.
 */
export function useContactsSync(companyId: string, granted: boolean): ContactsSync {
  const { api, newUuid } = useServices();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const sync = useQuery({
    queryKey: [...accountKey(userId, companyId), 'contacts-sync'],
    queryFn: async () => {
      if (userId === null) return null;
      try {
        return await syncContacts({ api, companyId, userId, phone: phoneContacts, sha256: nativeSha256, store, newKey: newUuid });
      } catch (error) {
        if (isRejection(error)) throw error;
        // Nativní chyba (kontakty nejdou přečíst): surový text jen do logu, člověk dostane větu s tlačítkem.
        console.warn('Synchronizace kontaktů selhala', error);
        throw rejectionOf(null);
      }
    },
    enabled: granted && userId !== null && contactsAccess.available(),
  });
  const { refetch } = sync;

  return useMemo(
    () => ({
      access: granted && !sync.isError ? sync.data ?? null : null,
      failed: granted && sync.isError,
      running: sync.isFetching,
      retry: () => void refetch(),
      chooseMore: () => void phoneContacts.chooseMore().catch((error: unknown) => console.warn('Výběr kontaktů selhal', error)).then(() => refetch()),
    }),
    [granted, refetch, sync.data, sync.isError, sync.isFetching],
  );
}

/** Drží synchronizaci kontaktů v chodu, i když Účet není otevřený; nic nevykresluje. */
export function ContactsSyncRunner({ companyId }: { companyId: string }) {
  useContactsSync(companyId, useContactsGranted(companyId));

  return null;
}
