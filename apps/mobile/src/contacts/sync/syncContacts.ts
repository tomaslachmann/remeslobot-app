import type { ApiClient, paths } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { isRejection, rejectionOf } from '@/api/rejection';
import type { SecretStore } from '@/storage/SecretStore';
import { contactHash, contactKey, listFingerprint, type Sha256 } from '../hash/contactHash';
import { normalizePhone } from '../phone/normalizePhone';

type SyncBody = paths['/companies/{company}/contacts']['put']['requestBody']['content']['application/json'];

/** Kolik kontaktů telefon Báře dává: všechny, jen vybrané (iOS 18 a novější), nebo žádné. Výčet kontraktu. */
export type ContactAccess = SyncBody['access'];

/** Kontakty telefonu: jaký přístup systém aplikaci dává a čísla tak, jak je má člověk zapsaná. */
export type PhoneContacts = {
  readonly access: () => Promise<ContactAccess>;
  readonly numbers: () => Promise<readonly string[]>;
};

export type ContactsSyncDeps = {
  readonly api: ApiClient;
  readonly companyId: string;
  readonly userId: string;
  readonly phone: PhoneContacts;
  readonly sha256: Sha256;
  /** Pamatuje si jen verzi, přístup a otisk seznamu z poslední úplné synchronizace; čísla ani jejich otisky ne. */
  readonly store: SecretStore;
  readonly newKey: () => string;
};

/** Otisků v jednom požadavku; server jich přijme nejvýš 10 000. */
export const CONTACT_BATCH = 2000;
/** Kolik otisků se počítá naráz, ať tisíce kontaktů nezahltí nativní modul. */
const HASHED_AT_ONCE = 100;

const chunks = <Item>(items: readonly Item[], size: number): Item[][] =>
  Array.from({ length: Math.ceil(items.length / size) }, (_, index) => items.slice(index * size, (index + 1) * size));

/** Klíč paměti poslední synchronizace člena ve firmě. */
export const syncMemoryKey = (userId: string, companyId: string) => `contacts-sync.${userId}.${companyId}`;

/**
 * Jedna synchronizace kontaktů (#238): přečte stav na serveru a kontakty v telefonu, čísla převede na E.164 jako server,
 * spočítá otisky klíčem člena a pošle je po dávkách. Vždy posílá celý seznam (`reset` v první dávce), takže opakování
 * nic nezdvojí a nedokončená synchronizace se příště prostě pošle znovu. Když se od poslední úplné synchronizace nezměnil
 * seznam, přístup ani verze na serveru, neposílá nic. Bez oprávnění telefonu pošle `none` a server otisky smaže.
 * Nic se neodkládá do fronty: výpadek sítě je vyhozené odmítnutí (ADR 0043). Souběžnou změnu z jiného telefonu (409)
 * zkusí jednou znovu od stavu serveru.
 */
export async function syncContacts(deps: ContactsSyncDeps): Promise<ContactAccess> {
  try {
    return await attempt(deps);
  } catch (error) {
    if (!isRejection(error) || error.status !== 409) throw error;

    return attempt(deps);
  }
}

async function attempt({ api, companyId, userId, phone, sha256, store, newKey }: ContactsSyncDeps): Promise<ContactAccess> {
  const path = { company: companyId };
  const memoryKey = syncMemoryKey(userId, companyId);
  const put = (body: SyncBody) => answer(api.PUT('/companies/{company}/contacts', { params: { path, header: { [IDEMPOTENCY_HEADER]: newKey() } }, body }));
  const access = await phone.access();
  const state = await answer(api.GET('/companies/{company}/contacts', { params: { path } }));

  if (access === 'none') {
    if (state.access !== 'none') await put({ access, added: [], removed: [], version: state.version });
    await store.delete(memoryKey);

    return access;
  }

  const numbers = [...new Set((await phone.numbers()).flatMap((written) => normalizePhone(written) ?? []))].sort();
  const fingerprint = await listFingerprint(sha256, numbers);
  const memory = (version: number) => JSON.stringify({ version, access, fingerprint });
  if ((await store.get(memoryKey)) === memory(state.version)) return access;

  const key = contactKey((await answer(api.GET('/companies/{company}/contacts/key', { params: { path } }))).key_hex);
  if (key === null) throw rejectionOf(null);
  const hashes: string[] = [];
  for (const part of chunks(numbers, HASHED_AT_ONCE)) hashes.push(...(await Promise.all(part.map((e164) => contactHash(sha256, key, e164)))));

  let version = state.version;
  // I prázdný seznam se pošle: `reset` smaže, co na serveru zbylo z dřívějška.
  const batches = hashes.length === 0 ? [[]] : chunks(hashes, CONTACT_BATCH);
  for (const [index, added] of batches.entries()) {
    version = (await put({ access, added, removed: [], version, ...(index === 0 ? { reset: true } : {}) })).version;
  }
  await store.set(memoryKey, memory(version));

  return access;
}
