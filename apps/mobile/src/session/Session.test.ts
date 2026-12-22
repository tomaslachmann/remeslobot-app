import { describe, expect, it, vi } from 'vitest';
import { fakeServer, me, memoryStore } from '@/testSupport/fakeServer';
import { requestKey } from '@/api/idempotency/RequestKey';
import { Session } from './Session';

const key = () => requestKey(() => 'tap-1');

function sessionWith(handler: Parameters<typeof fakeServer>[0], stored: Record<string, string> = {}) {
  const server = fakeServer(handler);
  const store = memoryStore(stored);
  const session = new Session(store, server.api);
  server.setToken(null);

  return { server, store, session };
}

describe('sezení', () => {
  it('po restartu zůstane uživatel přihlášený s tokenem ze zabezpečeného úložiště', async () => {
    const { server, session } = sessionWith(() => ({ status: 200, body: me }), { 'session.token': 't-1' });
    await session.restore();

    expect(session.getState()).toEqual({ status: 'signedIn', me });
    expect(session.token()).toBe('t-1');
    expect(server.requests.map((r) => r.path)).toEqual(['/me']);
  });

  it('bez tokenu je uživatel odhlášený a nic se nevolá', async () => {
    const { server, session } = sessionWith(() => ({ status: 200, body: me }));
    await session.restore();

    expect(session.getState()).toEqual({ status: 'signedOut' });
    expect(server.requests).toHaveLength(0);
  });

  it('po přihlášení uloží token a načte uživatele', async () => {
    const { store, session } = sessionWith(() => ({ status: 200, body: me }));
    await session.signedIn('t-2');

    expect(store.values.get('session.token')).toBe('t-2');
    expect(session.getState().status).toBe('signedIn');
  });

  it('bez signálu po restartu ukáže, že server nejde načíst, a token nechá', async () => {
    const { store, session } = sessionWith(() => 'network', { 'session.token': 't-1' });
    await session.restore();

    expect(session.getState()).toEqual({ status: 'unreachable' });
    expect(store.values.get('session.token')).toBe('t-1');
  });

  it('odhlášení: server odpojí zařízení, pak aplikace token zapomene', async () => {
    const { server, store, session } = sessionWith((r) => (r.method === 'DELETE' ? { status: 204 } : { status: 200, body: me }), { 'session.token': 't-1' });
    await session.restore();
    expect(await session.signOut(key())).toEqual({ status: 'signedOut' });

    expect(server.requests.at(-1)?.method).toBe('DELETE');
    expect(server.requests.at(-1)?.path).toBe('/auth/token');
    expect(store.values.has('session.token')).toBe(false);
    expect(session.getState()).toEqual({ status: 'signedOut' });
    expect(session.token()).toBeNull();
  });

  it('odhlášení bez signálu selže a uživatel zůstane přihlášený', async () => {
    let online = true;
    const { store, session } = sessionWith(() => (online ? { status: 200, body: me } : 'network'), { 'session.token': 't-1' });
    await session.restore();
    online = false;

    await expect(session.signOut(key())).rejects.toThrow();
    expect(store.values.get('session.token')).toBe('t-1');
    expect(session.getState().status).toBe('signedIn');
  });

  it('chyba serveru při odhlášení je odmítnutí a uživatel zůstane přihlášený', async () => {
    const { store, session } = sessionWith((r) => (r.method === 'DELETE' ? { status: 503 } : { status: 200, body: me }), { 'session.token': 't-1' });
    await session.restore();

    expect(await session.signOut(key())).toMatchObject({ status: 'rejected', rejection: { message: 'Odhlášení se teď nepodařilo. Zkus to znovu.' } });
    expect(store.values.get('session.token')).toBe('t-1');
  });

  it('odpověď /me, která dorazí až po odhlášení, uživatele nepřihlásí zpátky (#457)', async () => {
    let release: () => void = () => undefined;
    let held = false;
    const { server, session } = sessionWith(
      async (r) => {
        if (r.method === 'DELETE') return { status: 204 };
        if (held) await new Promise<void>((resolve) => (release = resolve));

        return { status: 200, body: me };
      },
      { 'session.token': 't-1' },
    );
    await session.restore();
    held = true;
    const late = session.refresh({ quiet: true });
    await vi.waitFor(() => expect(server.requests.filter((r) => r.path === '/me')).toHaveLength(2));
    await session.signOut(key());
    release();
    await late;

    expect(session.getState()).toEqual({ status: 'signedOut' });
  });

  it('token, který server odmítne, aplikace zapomene', async () => {
    const { store, session } = sessionWith(() => ({ status: 200, body: me }), { 'session.token': 't-1' });
    await session.restore();
    session.expire();
    await Promise.resolve();

    expect(store.values.has('session.token')).toBe(false);
    expect(session.getState()).toEqual({ status: 'signedOut' });
  });
});
