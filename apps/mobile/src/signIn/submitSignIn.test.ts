import { describe, expect, it } from 'vitest';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { requestKey } from '@/api/idempotency/RequestKey';
import type { Registration } from '@/consents/RegistrationTexts';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { signInDeps } from '@/testSupport/signInDeps';
import { submitSignIn } from './submitSignIn';

const signedIn = { status: 201, body: { token: 't-1', user_id: 'user-1', registered: true, missing: [] } };
const rejection = (status: number, code: string) => ({ status, body: { message: `odmítnuto: ${code}`, code, retry_after: null } });
const meOr = (reply: (request: Recorded) => { status: number; body?: unknown } | 'network') => (request: Recorded) =>
  request.path === '/me' ? { status: 200, body: me } : reply(request);
const key = () => requestKey(() => 'tap-1');
const registration: Registration = {
  gender: 'male',
  consents: [
    { name: 'terms', version: '2026-11-03.1', hash: 'a'.repeat(64) },
    { name: 'ai_assistant', version: '2026-11-03.1', hash: 'b'.repeat(64) },
  ],
  registration_texts: { version: '2026-11-03.1', hash: 'c'.repeat(64) },
  documents: [],
  opened_documents: [],
};
const deviceOf = (request: Recorded | undefined) => (request?.body as { device: { id: string } }).device.id;

describe('přihlášení telefonem', () => {
  it('nový uživatel bez souhlasů počká na obrazovku souhlasů a pak se zaregistruje se stejnými údaji', async () => {
    const { server, deps } = signInDeps(meOr((r) => ((r.body as { consents?: unknown }).consents ? signedIn : rejection(422, 'consents_required'))));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '482913' }, null, key())).toEqual({ status: 'consentsRequired', message: 'odmítnuto: consents_required' });
    expect(deps.pending.get()).toEqual({ method: 'phone', credentials: { phone: '603118427', code: '482913' } });
    expect(deps.session.getState().status).toBe('restoring');

    const pending = deps.pending.get()!;
    expect(await submitSignIn(deps, pending.method, pending.credentials, registration, key())).toEqual({ status: 'signedIn' });
    expect(server.requests[1]?.body).toEqual({ phone: '603118427', code: '482913', device: { id: 'device-1', platform: 'ios' }, ...registration });
    expect(deps.pending.get()).toBeNull();
    expect(deps.session.getState()).toEqual({ status: 'signedIn', me });
  });

  it('zastaralé znění souhlasů vrátí uživatele na obrazovku souhlasů', async () => {
    const { deps } = signInDeps(meOr(() => rejection(422, 'consents_outdated')));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, registration, key())).toEqual({ status: 'consentsRequired', message: 'odmítnuto: consents_outdated' });
  });

  it('přihlášení uloží token a pošle zařízení s platformou a klíčem ťuknutí', async () => {
    const { server, store, deps } = signInDeps(meOr(() => ({ ...signedIn, status: 200 })));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, null, key())).toEqual({ status: 'signedIn' });
    expect(server.requests[0]?.path).toBe('/auth/phone');
    expect(server.requests[0]?.headers.get('Idempotency-Key')).toBe('tap-1');
    expect(store.values.get('session.token')).toBe('t-1');
    expect(store.values.get('device.id')).toBe('device-1');
  });

  it('zařízení jiného uživatele dostane nové ID a přihlášení se zopakuje s novým klíčem', async () => {
    const { server, deps } = signInDeps(meOr((r) => (deviceOf(r) === 'device-1' ? rejection(409, 'device_taken') : signedIn)));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, null, requestKey(server.newKey))).toEqual({ status: 'signedIn' });
    const [first, second] = server.requests;
    expect(deviceOf(second)).toBe('device-2');
    expect(second?.headers.get('Idempotency-Key')).not.toBe(first?.headers.get('Idempotency-Key'));
  });

  it('výpadek po device_taken: další ťuknutí pošle nové zařízení s klíčem druhého pokusu', async () => {
    const replies = ['taken', 'network', 'ok'];
    const { server, deps } = signInDeps(meOr(() => {
      const reply = replies.shift();

      return reply === 'taken' ? rejection(409, 'device_taken') : reply === 'network' ? 'network' : signedIn;
    }));
    const write = new IdempotentWrite(server.newKey);
    const tap = () => write.run((k) => submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, null, k));

    await expect(tap()).rejects.toThrow();
    expect(await tap()).toEqual({ status: 'signedIn' });
    const [, second, third] = server.requests;
    expect(deviceOf(third)).toBe(deviceOf(second));
    expect(third?.headers.get('Idempotency-Key')).toBe(second?.headers.get('Idempotency-Key'));
  });

  it('špatný kód vrátí odmítnutí s textem ze serveru', async () => {
    const { deps } = signInDeps(meOr(() => rejection(422, 'invalid_code')));

    expect(await submitSignIn(deps, 'phone', { phone: '603118427', code: '000000' }, null, key())).toEqual({
      status: 'rejected',
      rejection: { code: 'invalid_code', message: 'odmítnuto: invalid_code', retryAfter: null },
    });
  });

  it('výpadek sítě vyhodí výjimku (opakování řeší volající se stejným klíčem)', async () => {
    const { deps } = signInDeps(() => 'network');

    await expect(submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, null, key())).rejects.toThrow();
  });
});
