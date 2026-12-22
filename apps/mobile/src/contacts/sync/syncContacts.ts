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

/** Telefon se na oprávnění ke kontaktům ještě neptal (nový nebo přeinstalovaný telefon): není to odebrání. */
export const UNASKED = 'unasked';
/** Přístup ke kontaktům na serveru není udělený: nic se nečte ani neposílá. */
export const NOT_GRANTED = 'off';

/** Jak synchronizace skončila: s jakým přístupem telefonu, nebo proč nic neposlala. */
export type ContactsSyncOutcome = ContactAccess | typeof UNASKED | typeof NOT_GRANTED;

/** Kontakty telefonu: jaký přístup systém aplikaci dává a čísla tak, jak je má člověk zapsaná. */
export type PhoneContacts = {
  readonly access: () => Promise<ContactAccess | typeof UNASKED>;
  readonly numbers: () => Promise<readonly string[]>;
};

export type ContactsSyncDeps = {
  readonly api: ApiClient;
  readonly companyId: string;
  readonly userId: string;
  readonly phone: PhoneContacts;
  /** Je přístup ke kontaktům na serveru udělený? Ptá se každý pokus a vždy novým čtením ze serveru, nikdy z cache. */
  readonly granted: () => Promise<boolean>;
  readonly sha256: Sha256;
  /** Pamatuje si jen verzi, přístup a otisk seznamu z poslední úplné synchronizace; čísla ani jejich otisky ne. */
  readonly store: SecretStore;
  readonly newKey: () => string;
  /** Zrušení (odhlášení, přepnutí účtu): před další dávkou synchronizace skončí. */
  readonly signal?: AbortSignal;
};

/** Otisků v jednom požadavku; server jich přijme nejvýš 10 000. */
export const CONTACT_BATCH = 2000;
/** Kolik otisků se počítá naráz, ať tisíce kontaktů nezahltí nativní modul. */
const HASHED_AT_ONCE = 100;
/** Po kolika převedených číslech dostane slovo obrazovka, ať se s tisíci kontakty nezasekne. */
const NORMALIZED_AT_ONCE = 200;

const chunks = <Item>(items: readonly Item[], size: number): Item[][] =>
  Array.from({ length: Math.ceil(items.length / size) }, (_, index) => items.slice(index * size, (index + 1) * size));

/** Pustí ke slovu čekající práci aplikace (dotyky, vykreslení). */
const breathe = () => new Promise<void>((resolve) => setTimeout(resolve, 0));

/** Čísla v E.164 bez opakování a seřazená: tentýž seznam v jiném pořadí a zápisu je pořád tentýž. */
async function normalized(written: readonly string[], region: string): Promise<string[]> {
  const numbers = new Set<string>();
  for (const part of chunks(written, NORMALIZED_AT_ONCE)) {
    part.forEach((value) => {
      const number = normalizePhone(value, region);
      if (number !== null) numbers.add(number);
    });
    await breathe();
  }

  return [...numbers].sort();
}

/** Klíč paměti poslední synchronizace člena ve firmě. */
export const syncMemoryKey = (userId: string, companyId: string) => `contacts-sync.${userId}.${companyId}`;

/**
 * Jedna synchronizace kontaktů (#238): přečte stav na serveru a kontakty v telefonu, čísla převede na E.164 jako server,
 * spočítá otisky klíčem člena a pošle je po dávkách. Vždy posílá celý seznam (`reset` v první dávce), takže opakování
 * nic nezdvojí a nedokončená synchronizace se příště prostě pošle znovu. Když se od poslední úplné synchronizace nezměnil
 * seznam, přístup ani verze na serveru, neposílá nic. Bez oprávnění telefonu pošle `none` a server otisky smaže; telefon,
 * který se na oprávnění ještě neptal, neposílá nic, aby nesmazal otisky z jiného telefonu člena.
 * Každý pokus přečte verzi a teprve potom si na serveru ověří, že je přístup ke kontaktům udělený. Pořadí je podstatné:
 * odebrání verzi posune, takže odebrání před ověřením ukáže ověření a odebrání po něm odmítne server (409). Po odebrání
 * se tak nic nenahraje, i když přijde uprostřed synchronizace. Nic se neodkládá do fronty: výpadek sítě je vyhozené
 * odmítnutí (ADR 0043). Souběžnou změnu (409) zkusí jednou znovu od stavu serveru.
 *
 * Verzi posune i ruční označení soukromého čísla na serveru: telefon pak pošle celý seznam znovu, i když se kontakty
 * nezměnily. Rozlišit to nejde a poslat ho znovu nic nepokazí.
 */
export async function syncContacts(deps: ContactsSyncDeps): Promise<ContactsSyncOutcome> {
  try {
    return await attempt(deps);
  } catch (error) {
    if (!isRejection(error) || error.status !== 409) throw error;

    return attempt(deps);
  }
}

async function attempt({ api, companyId, userId, phone, granted, sha256, store, newKey, signal }: ContactsSyncDeps): Promise<ContactsSyncOutcome> {
  const path = { company: companyId };
  const memoryKey = syncMemoryKey(userId, companyId);
  const put = (body: SyncBody) => {
    if (signal?.aborted === true) throw new Error('Synchronizace kontaktů zrušena.');

    return answer(api.PUT('/companies/{company}/contacts', { params: { path, header: { [IDEMPOTENCY_HEADER]: newKey() } }, body }));
  };
  const state = await answer(api.GET('/companies/{company}/contacts', { params: { path } }));
  if (!(await granted())) return NOT_GRANTED;
  const access = await phone.access();
  if (access === UNASKED) return access;

  if (access === 'none') {
    if (state.access !== 'none') await put({ access, added: [], removed: [], version: state.version });
    await store.delete(memoryKey);

    return access;
  }

  const numbers = await normalized(await phone.numbers(), state.phone_region);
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
    // Přístup mohl zmizet mezi dávkami: další otisky už telefon neposílá (server by je stejně odmítl, 409).
    if (index > 0 && !(await granted())) return NOT_GRANTED;
    version = (await put({ access, added, removed: [], version, ...(index === 0 ? { reset: true } : {}) })).version;
  }
  await store.set(memoryKey, memory(version));

  return access;
}
