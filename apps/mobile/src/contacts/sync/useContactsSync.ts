import { hashKey, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo } from 'react';
import { contactsAccess, phoneContacts } from '@/access/kinds/contacts/contactsAccess';
import { requestOrDenied } from '@/access/phoneAccess';
import type { AccessGrant } from '@/account/accessGrants/kinds/accessKind';
import { grantsKey, readAccessGrants, useAccessGrants } from '@/account/accessGrants/useAccessGrants';
import { accountKey } from '@/account/overview/useAccountOverview';
import { isRejection, rejectionOf } from '@/api/rejection';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import type { SecretStore } from '@/storage/SecretStore';
import type { Sha256 } from '../hash/contactHash';
import { syncContacts, type ContactsSyncOutcome } from './syncContacts';

/** Co aplikace ví o synchronizaci kontaktů člena ve firmě. */
export type ContactsSync = {
  /** Jak poslední synchronizace skončila; `null` bez uděleného přístupu a dokud žádná nedoběhla. */
  readonly access: ContactsSyncOutcome | null;
  /** Poslední pokus se nepovedl (síť, server, čtení kontaktů). Nic nečeká ve frontě, další pokus je `retry`. */
  readonly failed: boolean;
  readonly running: boolean;
  readonly retry: () => void;
  /** Otevře systémový výběr dalších kontaktů (omezený přístup na iOS) a pak synchronizuje znovu. */
  readonly chooseMore: () => void;
  /** Požádá systém telefonu o oprávnění (telefon, který se ještě neptal) a pak synchronizuje. */
  readonly ask: () => void;
};

const grantsContacts = (grants: readonly AccessGrant[]) => grants.some((grant) => grant.kind === 'contacts' && grant.state === 'granted');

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

/** Kolikrát se po vyřízení karty nabídky přístupy načtou znovu: „Povolit“ provede server až chvíli po odpovědi. */
const RELOADS_AFTER_OFFER = 3;

const offersContacts = (proposals: readonly OpenProposal[] | undefined) =>
  proposals?.some(({ type, payload }) => type === 'question' && payload.kind === 'access_offer' && payload.access === 'contacts') === true;

/** Chyba telefonu do logu bez textu: text nativní chyby může nést údaje z kontaktů. */
const warn = (what: string, error: unknown) => console.warn(what, error instanceof Error ? error.name : typeof error);

/**
 * Je přístup ke kontaktům na serveru udělený? „Povolit“ na kartě nabídky ho udělí mimo Účet: když karta nabídky kontaktů
 * z výpisu návrhů zmizí, načtou se přístupy znovu (a ještě při několika dalších obnovách výpisu). Jinak se kvůli návrhům nečtou.
 */
function useContactsGranted(companyId: string): boolean {
  const client = useQueryClient();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const { grants, retry: reloadGrants } = useAccessGrants(companyId);
  const granted = grants !== null && grantsContacts(grants);

  useEffect(() => {
    if (granted || userId === null) return undefined;
    const key = proposalsKey(userId, companyId);
    const proposals = hashKey(key);
    let offered = offersContacts(client.getQueryData<readonly OpenProposal[]>(key));
    let reloads = 0;

    return client.getQueryCache().subscribe((event) => {
      if (event.type !== 'updated' || event.action.type !== 'success' || event.query.queryHash !== proposals) return;
      const before = offered;
      offered = offersContacts(event.query.state.data as readonly OpenProposal[] | undefined);
      if (before && !offered) reloads = RELOADS_AFTER_OFFER;
      if (offered || reloads === 0) return;
      reloads--;
      reloadGrants();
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
  const client = useQueryClient();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const sync = useQuery({
    queryKey: [...accountKey(userId, companyId), 'contacts-sync'],
    queryFn: async ({ signal }) => {
      if (userId === null) return null;
      try {
        // Přístup mohl mezitím zmizet (Bára, karta, jiný telefon). Čte se přímo, ne přes cache: ta by vrátila i čtení
        // rozběhnuté dřív než čtení verze a odebrání mezi nimi by nebylo vidět (`syncContacts`).
        const stillGranted = async () => {
          const still = grantsContacts(await readAccessGrants(api, companyId));
          if (!still) void client.invalidateQueries({ queryKey: grantsKey(userId, companyId) });

          return still;
        };

        return await syncContacts({ api, companyId, userId, phone: phoneContacts, granted: stillGranted, sha256: nativeSha256, store, newKey: newUuid, signal });
      } catch (error) {
        if (isRejection(error) || signal.aborted) throw error;
        // Nativní chyba (kontakty nejdou přečíst): člověk dostane větu s tlačítkem.
        warn('Synchronizace kontaktů selhala', error);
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
      chooseMore: () => void phoneContacts.chooseMore().catch((error: unknown) => warn('Výběr kontaktů selhal', error)).then(() => refetch()),
      ask: () => void requestOrDenied(contactsAccess).then(() => refetch()),
    }),
    [granted, refetch, sync.data, sync.isError, sync.isFetching],
  );
}

/** Drží synchronizaci kontaktů v chodu, i když Účet není otevřený; nic nevykresluje. */
export function ContactsSyncRunner({ companyId }: { companyId: string }) {
  useContactsSync(companyId, useContactsGranted(companyId));

  return null;
}
