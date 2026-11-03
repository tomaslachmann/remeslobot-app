import { describe, expect, it } from 'vitest';
import { me, type Recorded } from '../testSupport/fakeServer';
import { signInDeps } from '../testSupport/signInDeps';
import { submitSignIn } from './submitSignIn';

const signedIn = { status: 201, body: { token: 't-1', user_id: 'user-1', registered: true, missing: [] } };
const rejection = (status: number, code: string) => ({ status, body: { message: `odmítnuto: ${code}`, code, retry_after: null } });
const meOr = (reply: (request: Recorded) => { status: number; body?: unknown }) => (request: Recorded) =>
  request.path === '/me' ? { status: 200, body: me } : reply(request);

describe('přihlášení telefonem', () => {
  it('nový uživatel bez souhlasů počká na obrazovku souhlasů a pak se zaregistruje se stejnými údaji', async () => {
    const { server, deps } = signInDeps(meOr((r) => ((r.body as { consents?: string[] }).consents ? signedIn : rejection(422, 'consents_required'))));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '482913' })).toEqual({ status: 'consentsRequired' });
    expect(deps.pending.get()).toEqual({ method: 'phone', credentials: { phone: '603118427', code: '482913' } });
    expect(deps.session.getState().status).toBe('restoring');

    const pending = deps.pending.get()!;
    expect(await submitSignIn(deps, pending.method, pending.credentials, ['terms', 'ai_assistant'])).toEqual({ status: 'signedIn' });
    expect(server.requests[1]?.body).toEqual({ phone: '603118427', code: '482913', device: { id: 'device-1', platform: 'ios' }, consents: ['terms', 'ai_assistant'] });
    expect(deps.pending.get()).toBeNull();
    expect(deps.session.getState()).toEqual({ status: 'signedIn', me });
  });

  it('přihlášení uloží token a pošle zařízení s platformou', async () => {
    const { server, store, deps } = signInDeps(meOr(() => ({ ...signedIn, status: 200 })));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '1' })).toEqual({ status: 'signedIn' });
    expect(server.requests[0]?.path).toBe('/auth/phone');
    expect(store.values.get('session.token')).toBe('t-1');
    expect(store.values.get('device.id')).toBe('device-1');
  });

  it('zařízení jiného uživatele dostane nové ID a přihlášení se zopakuje s novým klíčem', async () => {
    const { server, deps } = signInDeps(meOr((r) => ((r.body as { device: { id: string } }).device.id === 'device-1' ? rejection(409, 'device_taken') : signedIn)));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, [], { 'Idempotency-Key': 'tap-1' })).toEqual({ status: 'signedIn' });
    const [first, second] = server.requests;
    expect((second?.body as { device: { id: string } }).device.id).toBe('device-2');
    expect(first?.headers.get('Idempotency-Key')).toBe('tap-1');
    expect(second?.headers.get('Idempotency-Key')).not.toBe('tap-1');
  });

  it('špatný kód vrátí odmítnutí s textem ze serveru', async () => {
    const { deps } = signInDeps(meOr(() => rejection(422, 'invalid_code')));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '000000' })).toEqual({
      status: 'rejected',
      rejection: { code: 'invalid_code', message: 'odmítnuto: invalid_code', retryAfter: null },
    });
  });

  it('výpadek sítě vyhodí výjimku (opakování řeší volající se stejným klíčem)', async () => {
    const { deps } = signInDeps(() => 'network');

    await expect(submitSignIn(deps, 'phone', { phone: '603118427', code: '1' })).rejects.toThrow();
  });
});
