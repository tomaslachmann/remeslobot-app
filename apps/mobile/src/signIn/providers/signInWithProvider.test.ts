import { describe, expect, it } from 'vitest';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { requestKey } from '@/api/idempotency/RequestKey';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { sha256Hex } from '@/testSupport/sha256Hex';
import { signInDeps } from '@/testSupport/signInDeps';
import type { ProviderCredential, ProviderMethod } from './ProviderMethod';
import { signInWithProvider, type HeldCredentials } from './signInWithProvider';

const key = () => requestKey(() => 'tap-1');
const nothingHeld = (): HeldCredentials => ({ current: null });

function provider(result: () => Promise<ProviderCredential | null>) {
  const nonces: string[] = [];
  const method: ProviderMethod = {
    name: 'apple',
    SignInButton: () => null,
    isAvailable: async () => true,
    requestIdToken: async (hashedNonce) => {
      nonces.push(hashedNonce);

      return result();
    },
  };

  return { method, nonces };
}

const server = (request: Recorded) => {
  if (request.path === '/auth/nonce') return { status: 201, body: { nonce: 'raw-nonce', expires_in: 600 } };
  if (request.path === '/me') return { status: 200, body: { ...me, missing: ['phone'] } };

  return { status: 201, body: { token: 't-1', user_id: 'user-1', registered: true, missing: ['phone'] } };
};

describe('přihlášení přes poskytovatele', () => {
  it('poskytovateli předá otisk nonce, serveru ID token se surovým nonce a jménem', async () => {
    const { server: api, deps } = signInDeps(server);
    const { method, nonces } = provider(async () => ({ idToken: 'id-token', name: 'František Hájek' }));

    expect(await signInWithProvider({ ...deps, sha256Hex }, method, key(), nothingHeld())).toEqual({ status: 'signedIn' });
    expect(nonces).toEqual(['2c5d107938053a2275f022c153c9a71f65ee07754b8bca543ee97a0c3cc66990']);
    expect(api.requests[1]?.path).toBe('/auth/apple');
    expect(api.requests[1]?.body).toMatchObject({ id_token: 'id-token', nonce: 'raw-nonce', name: 'František Hájek' });
  });

  it('jednorázový kód od poskytovatele pošle serveru, bez kódu pole vynechá', async () => {
    const { server: api, deps } = signInDeps(server);
    const withCode = provider(async () => ({ idToken: 'id-token', name: null, authorizationCode: 'code-1' }));
    const withoutCode = provider(async () => ({ idToken: 'id-token', name: null, authorizationCode: null }));

    await signInWithProvider({ ...deps, sha256Hex }, withCode.method, key(), nothingHeld());
    await signInWithProvider({ ...deps, sha256Hex }, withoutCode.method, key(), nothingHeld());

    const sent = api.requests.filter((request) => request.path === '/auth/apple').map((request) => request.body);
    expect(sent[0]).toMatchObject({ authorization_code: 'code-1' });
    expect(sent[1]).not.toHaveProperty('authorization_code');
  });

  it('zrušené přihlášení u poskytovatele nic neodešle', async () => {
    const { server: api, deps } = signInDeps(server);

    expect(await signInWithProvider({ ...deps, sha256Hex }, provider(async () => null).method, key(), nothingHeld())).toEqual({ status: 'cancelled' });
    expect(api.requests.map((r) => r.path)).toEqual(['/auth/nonce']);
  });

  it('chyba poskytovatele je odmítnutí, ne pád', async () => {
    const { deps } = signInDeps(server);
    const outcome = await signInWithProvider({ ...deps, sha256Hex }, provider(async () => Promise.reject(new Error('native'))).method, key(), nothingHeld());

    expect(outcome.status).toBe('rejected');
  });

  it('výpadek během přihlášení: další ťuknutí pošle stejný klíč i stejný nonce a o nový nonce nežádá', async () => {
    let failNext = true;
    const { server: api, deps } = signInDeps((request) => {
      if (request.path === '/auth/apple' && failNext) {
        failNext = false;

        return 'network';
      }

      return server(request);
    });
    const { method, nonces } = provider(async () => ({ idToken: 'id-token', name: null }));
    const write = new IdempotentWrite(api.newKey);
    const held = nothingHeld();
    const tap = () => write.run((k) => signInWithProvider({ ...deps, sha256Hex }, method, k, held));

    await expect(tap()).rejects.toThrow();
    expect(await tap()).toEqual({ status: 'signedIn' });

    const attempts = api.requests.filter((r) => r.path === '/auth/apple');
    expect(api.requests.filter((r) => r.path === '/auth/nonce')).toHaveLength(1);
    expect(nonces).toHaveLength(1);
    expect(attempts).toHaveLength(2);
    expect(attempts[1]?.headers.get('Idempotency-Key')).toBe(attempts[0]?.headers.get('Idempotency-Key'));
    expect(attempts[1]?.body).toEqual(attempts[0]?.body);
    expect(held.current).toBeNull();
  });
});
