import { createHmac } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fakeServer, memoryStore, type Recorded } from '@/testSupport/fakeServer';
import type { Sha256 } from '../hash/contactHash';
import { CONTACT_BATCH, syncContacts, type ContactAccess, type PhoneContacts } from './syncContacts';

/*
 * Synchronizace kontaktů přes šev kontraktu (#238): falešný server se chová jako `SyncContacts` (verze, `reset`, 409)
 * a drží otisky, telefon je atrapa kontaktů. Otisky se ověřují nezávislým HMAC z Node, jak je počítá server.
 */

const COMPANY = 'company-1';
const USER = 'user-1';
const KEY_HEX = '0f'.repeat(32);
const CONTACTS = `/companies/${COMPANY}/contacts`;
/** Kolik otisků server přijme v jednom požadavku (`SyncContacts`). */
const SERVER_LIMIT = 10_000;

const sha256: Sha256 = async (data) => new Uint8Array(await crypto.subtle.digest('SHA-256', data as Uint8Array<ArrayBuffer>));
/** Otisk čísla tak, jak ho spočítá server (`ContactKeys::hash`). */
const serverHash = (e164: string) => createHmac('sha256', Buffer.from(KEY_HEX, 'hex')).update(e164).digest('hex');
const number = (index: number) => `+420603${String(index).padStart(6, '0')}`;

type SyncBody = { access: ContactAccess; added: string[]; removed: string[]; version: number; reset?: boolean };
type Reply = { status: number; body?: unknown } | 'network';

/** Telefon s kontakty a server se stavem jednoho člena; `fail` umí odpověď na požadavek nahradit (výpadek, souběh). */
function setup(written: string[], access: Awaited<ReturnType<PhoneContacts['access']>> = 'all') {
  const phone = { access, written, read: 0 };
  const state = { access: 'none' as ContactAccess, version: 0, hashes: new Set<string>(), granted: true, keyHex: KEY_HEX, region: 'CZ' };
  /** Odebrání přístupu na serveru (`ContactsAccess::forget`): otisky zmizí a verze se posune. */
  const revoke = () => {
    state.granted = false;
    state.access = 'none';
    state.hashes.clear();
    state.version++;
  };
  const hooks = { fail: (_request: Recorded): Reply | null => null, afterGrantCheck: () => {}, afterPut: () => {} };
  const granted = async () => {
    const answer = state.granted;
    hooks.afterGrantCheck();

    return answer;
  };
  const server = fakeServer((request) => {
    const failure = hooks.fail(request);
    if (failure !== null) return failure;
    if (request.path === `${CONTACTS}/key`) return { status: 200, body: { key_hex: state.keyHex, algorithm: 'HMAC-SHA256' } };
    if (request.path !== CONTACTS) return { status: 404 };
    if (request.method === 'PUT') {
      const body = request.body as SyncBody;
      if (body.version !== state.version) return { status: 409, body: { code: 'conflict', message: 'Zastaralá verze synchronizace kontaktů.' } };
      if (body.reset === true || body.access === 'none') state.hashes.clear();
      body.added.forEach((hash) => state.hashes.add(hash));
      state.access = body.access;
      state.version++;
    }
    const reply = { status: 200, body: { access: state.access, version: state.version, phone_region: state.region } };
    if (request.method === 'PUT') hooks.afterPut();

    return reply;
  });
  const store = memoryStore();
  const numbers = async () => {
    phone.read++;

    return phone.written;
  };
  const run = (userId = USER, signal?: AbortSignal) =>
    syncContacts({ api: server.api, companyId: COMPANY, userId, sha256, store, newKey: server.newKey, phone: { access: async () => phone.access, numbers }, granted, ...(signal ? { signal } : {}) });
  const puts = () => server.requests.filter((request) => request.method === 'PUT');

  return { phone, state, hooks, revoke, server, store, run, puts, bodies: () => puts().map((request) => request.body as SyncBody) };
}

describe('synchronizace kontaktů', () => {
  it('pošle otisky čísel, jak je počítá server; totéž číslo v různém zápisu jen jednou a nic jiného než otisky', async () => {
    const { run, state, server, bodies, puts } = setup(['603 118 427', '+420603118427', '00420 603 118 427', '+421 905 123 456', 'kancelář', '123']);

    expect(await run()).toBe('all');

    expect([...state.hashes].sort()).toEqual([serverHash('+420603118427'), serverHash('+421905123456')].sort());
    expect(bodies()).toEqual([{ access: 'all', added: expect.any(Array), removed: [], version: 0, reset: true }]);
    expect(bodies()[0]?.added).toHaveLength(2);
    expect(puts()[0]?.headers.get('Idempotency-Key')).toEqual(expect.any(String));
    expect(JSON.stringify(server.requests.map((request) => request.body))).not.toMatch(/603|905|kancelář/);
  });

  it('velký seznam pošle po dávkách, každou s verzí z předchozí odpovědi a vlastním klíčem', async () => {
    const { run, state, bodies, puts } = setup(Array.from({ length: 2 * CONTACT_BATCH + 500 }, (_, index) => number(index)));

    await run();

    expect(bodies().map(({ added, version, reset }) => [added.length, version, reset])).toEqual([[CONTACT_BATCH, 0, true], [CONTACT_BATCH, 1, undefined], [500, 2, undefined]]);
    expect(new Set(puts().map((request) => request.headers.get('Idempotency-Key'))).size).toBe(3);
    expect(state.hashes.size).toBe(2 * CONTACT_BATCH + 500);
    expect(CONTACT_BATCH).toBeLessThanOrEqual(SERVER_LIMIT);
  });

  it('opakovaná synchronizace beze změny nic neposílá; změna v kontaktech pošle celý seznam znovu a nic nezdvojí', async () => {
    const { run, phone, state, server, puts } = setup(['603 118 427', '603 118 428']);
    await run();
    const before = server.requests.length;

    await run();
    expect(puts()).toHaveLength(1);
    expect(server.requests.slice(before).map((request) => request.path)).toEqual([CONTACTS]);

    // Tytéž kontakty v jiném pořadí a zápisu jsou pořád tentýž seznam.
    phone.written = ['+420 603 118 428', '603118427'];
    await run();
    expect(puts()).toHaveLength(1);

    phone.written = ['603 118 428', '603 118 429'];
    await run();
    expect([...state.hashes].sort()).toEqual([serverHash('+420603118428'), serverHash('+420603118429')].sort());
  });

  it('když se stav na serveru změnil jinde, pošle celý seznam znovu', async () => {
    const { run, state, bodies } = setup(['603 118 427']);
    await run();
    state.version = 7;
    state.hashes.clear();

    await run();

    expect(bodies()[1]).toMatchObject({ version: 7, reset: true });
    expect([...state.hashes]).toEqual([serverHash('+420603118427')]);
  });

  it('omezený přístup iOS pošle jen vybrané kontakty jako `limited`; prázdný výběr smaže, co server měl', async () => {
    const { run, phone, state, bodies } = setup(['603 118 427', '603 118 428']);
    await run();
    phone.access = 'limited';
    phone.written = ['603 118 428'];

    expect(await run()).toBe('limited');
    expect(state).toMatchObject({ access: 'limited', hashes: new Set([serverHash('+420603118428')]) });

    phone.written = [];
    await run();
    expect(bodies()[2]).toMatchObject({ access: 'limited', added: [], reset: true });
    expect(state.hashes.size).toBe(0);
  });

  it('po odebrání oprávnění v telefonu řekne serveru `none`, kontakty nečte a podruhé už nic neposílá', async () => {
    const { run, phone, state, bodies } = setup(['603 118 427']);
    await run();
    phone.access = 'none';
    phone.written = ['nesmí se číst'];

    expect(await run()).toBe('none');
    expect(bodies()[1]).toEqual({ access: 'none', added: [], removed: [], version: 1 });
    expect(state).toMatchObject({ access: 'none', hashes: new Set() });

    await run();
    expect(bodies()).toHaveLength(2);

    phone.access = 'all';
    phone.written = ['603 118 427'];
    await run();
    expect([...state.hashes]).toEqual([serverHash('+420603118427')]);
  });

  it('výpadek sítě uprostřed dávek vyhodí chybu, nic si neodloží a další pokus pošle všechno znovu', async () => {
    const { run, hooks, state, store, bodies } = setup(Array.from({ length: CONTACT_BATCH + 10 }, (_, index) => number(index)));
    let sent = 0;
    hooks.fail = (request) => (request.method === 'PUT' && ++sent === 2 ? 'network' : null);

    await expect(run()).rejects.toBe(networkFailure);
    expect(store.values.size).toBe(0);
    expect(state.hashes.size).toBe(CONTACT_BATCH);

    await run();
    expect(bodies()[2]).toMatchObject({ version: 1, reset: true });
    expect(state.hashes.size).toBe(CONTACT_BATCH + 10);
    expect(store.values.size).toBe(1);
  });

  it('souběžnou změnu z jiného telefonu (409) zkusí jednou znovu od stavu serveru', async () => {
    const { run, hooks, state, bodies } = setup(['603 118 427']);
    let raced = false;
    hooks.fail = (request) => {
      if (request.method === 'PUT' && !raced) {
        raced = true;
        state.version = 4;
      }

      return null;
    };

    await run();

    expect(bodies().map(({ version, reset }) => [version, reset])).toEqual([[0, true], [4, true]]);
    expect([...state.hashes]).toEqual([serverHash('+420603118427')]);
  });

  it('odmítnutí serveru předá dál a nepamatuje si nic', async () => {
    const { run, hooks, store } = setup(['603 118 427']);
    hooks.fail = (request) => (request.method === 'PUT' ? { status: 422, body: { code: 'invalid_contact_sync', message: 'Neplatná synchronizace kontaktů.' } } : null);

    await expect(run()).rejects.toMatchObject({ code: 'invalid_contact_sync', status: 422 });
    expect(store.values.size).toBe(0);
  });

  it('bez uděleného přístupu na serveru kontakty nečte a nic neposílá', async () => {
    const { run, state, phone, server } = setup(['603 118 427']);
    state.granted = false;

    expect(await run()).toBe('off');
    expect(phone.read).toBe(0);
    expect(server.requests.map(({ method, path }) => [method, path])).toEqual([['GET', CONTACTS]]);
  });

  it('přístup odebraný hned po ověření, před první dávkou: server dávku odmítne a nic se nenahraje', async () => {
    const { run, hooks, revoke, state, puts } = setup(['603 118 427']);
    hooks.afterGrantCheck = () => {
      if (state.granted) revoke();
    };

    expect(await run()).toBe('off');
    expect(puts()).toHaveLength(1);
    expect(state).toMatchObject({ access: 'none', hashes: new Set() });
  });

  it('číslo bez předvolby převede podle telefonního regionu firmy ze serveru', async () => {
    const { run, state } = setup(['0905 123 456', '+420 603 118 427']);
    state.region = 'SK';

    await run();

    expect([...state.hashes].sort()).toEqual([serverHash('+421905123456'), serverHash('+420603118427')].sort());
  });

  it('přístup odebraný během synchronizace: po 409 už nic nenahraje a na serveru nezůstane žádný otisk', async () => {
    const { run, hooks, revoke, state, store, puts } = setup(Array.from({ length: CONTACT_BATCH + 10 }, (_, index) => number(index)));
    let sent = 0;
    hooks.fail = (request) => {
      if (request.method === 'PUT' && ++sent === 2) revoke();

      return null;
    };

    expect(await run()).toBe('off');
    expect(puts()).toHaveLength(2);
    expect(state).toMatchObject({ access: 'none', hashes: new Set() });
    expect(store.values.size).toBe(0);
  });

  it('telefon, který se na oprávnění ještě neptal, nic neposílá a otisky z jiného telefonu nechá být', async () => {
    const { run, phone, state, puts } = setup(['603 118 427']);
    await run();
    phone.access = 'unasked';

    expect(await run()).toBe('unasked');
    expect(puts()).toHaveLength(1);
    expect(state).toMatchObject({ access: 'all', hashes: new Set([serverHash('+420603118427')]) });
  });

  it('paměť poslední synchronizace patří členovi: jiný člen na témže telefonu pošle svůj seznam', async () => {
    const { run, puts } = setup(['603 118 427']);
    await run();
    await run();
    expect(puts()).toHaveLength(1);

    await run('user-2');
    expect(puts()).toHaveLength(2);
  });

  it('klíč v jiném tvaru než 64 hex znaků je chyba serveru: nic nepošle', async () => {
    const { run, state, puts, store } = setup(['603 118 427']);
    state.keyHex = 'ab'.repeat(16);

    await expect(run()).rejects.toMatchObject({ code: null });
    expect(puts()).toEqual([]);
    expect(store.values.size).toBe(0);
  });

  it('zrušená synchronizace (odhlášení) další dávku nepošle', async () => {
    const { run, hooks, puts, store } = setup(Array.from({ length: CONTACT_BATCH + 10 }, (_, index) => number(index)));
    const cancel = new AbortController();
    hooks.fail = (request) => {
      if (request.method === 'PUT') cancel.abort();

      return null;
    };

    await expect(run(USER, cancel.signal)).rejects.toThrow();
    expect(puts()).toHaveLength(1);
    expect(store.values.size).toBe(0);
  });

  it('přístup odebraný mezi dávkami: další otisky už neodešle', async () => {
    const { run, hooks, revoke, state, store, puts } = setup(Array.from({ length: CONTACT_BATCH + 10 }, (_, index) => number(index)));
    hooks.afterPut = revoke;

    expect(await run()).toBe('off');
    expect(puts()).toHaveLength(1);
    expect(state).toMatchObject({ access: 'none', hashes: new Set() });
    expect(store.values.size).toBe(0);
  });

  it('žádná dávka nemá víc otisků, než server přijme', async () => {
    const { run, bodies } = setup(Array.from({ length: SERVER_LIMIT + 1 }, (_, index) => number(index)));

    await run();

    expect(bodies().every(({ added }) => added.length <= SERVER_LIMIT)).toBe(true);
    expect(bodies().reduce((total, { added }) => total + added.length, 0)).toBe(SERVER_LIMIT + 1);
  });
});
