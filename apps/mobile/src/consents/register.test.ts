import { describe, expect, it } from 'vitest';
import { requestKey } from '@/api/idempotency/RequestKey';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { signInDeps } from '@/testSupport/signInDeps';
import { register } from './register';
import type { Registration } from './RegistrationTexts';

const registration: Registration = {
  gender: 'female',
  consents: [
    { name: 'terms', version: '2026-11-03.1', hash: 'a'.repeat(64) },
    { name: 'ai_assistant', version: '2026-11-03.1', hash: 'b'.repeat(64) },
  ],
  registration_texts: { version: '2026-11-03.1', hash: 'c'.repeat(64) },
  documents: [{ name: 'privacy_notice', version: '2026-11-03.1', hash: 'd'.repeat(64) }],
  opened_documents: [{ name: 'privacy_notice', version: '2026-11-03.1', hash: 'd'.repeat(64) }],
};
const key = () => requestKey(() => 'tap-1');
const outdated = { status: 422, body: { message: 'Znění souhlasů se změnilo. Přečti si nové znění a potvrď ho znovu.', code: 'consents_outdated', retry_after: null } };
const signedIn = { status: 201, body: { token: 't-1', user_id: 'user-1', registered: true, missing: [] } };
const server = (reply: () => { status: number; body: unknown }) => (request: Recorded) => (request.path === '/me' ? { status: 200, body: me } : reply());

describe('odeslání obrazovky souhlasů', () => {
  it('nové znění souhlasů vrátí text serveru a přihlášení dál čeká na souhlasy', async () => {
    const { deps } = signInDeps(server(() => outdated));
    deps.pending.set({ method: 'phone', credentials: { phone: '603118427', code: '482913' } });

    expect(await register(deps, registration, key())).toEqual({ status: 'textsOutdated', message: 'Znění souhlasů se změnilo. Přečti si nové znění a potvrď ho znovu.' });
    expect(deps.pending.get()).toEqual({ method: 'phone', credentials: { phone: '603118427', code: '482913' } });
    expect(deps.session.getState().status).toBe('restoring');
  });

  it('s platnými souhlasy zaregistruje čekající přihlášení', async () => {
    const { server: api, deps } = signInDeps(server(() => signedIn));
    deps.pending.set({ method: 'apple', credentials: { id_token: 'id-token', nonce: 'raw-nonce', name: null } });

    expect(await register(deps, registration, key())).toEqual({ status: 'signedIn' });
    expect(api.requests[0]?.path).toBe('/auth/apple');
    expect(api.requests[0]?.body).toMatchObject(registration);
  });

  it('bez čekajícího přihlášení (restart aplikace) nic neodešle a začne od uvítání', async () => {
    const { server: api, deps } = signInDeps(server(() => signedIn));

    expect(await register(deps, registration, key())).toEqual({ status: 'restart' });
    expect(api.requests).toEqual([]);
  });
});
