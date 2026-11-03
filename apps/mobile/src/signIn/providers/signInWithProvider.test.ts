import { describe, expect, it } from 'vitest';
import { me, type Recorded } from '../../testSupport/fakeServer';
import { signInDeps } from '../../testSupport/signInDeps';
import type { ProviderCredential, ProviderMethod } from './ProviderMethod';
import { signInWithProvider } from './signInWithProvider';

/** Web Crypto jako nezávislá kontrola otisku (aplikace používá expo-crypto). */
async function sha256Hex(value: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));

  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

function provider(result: () => Promise<ProviderCredential | null>) {
  const nonces: string[] = [];
  const method: ProviderMethod = {
    name: 'apple',
    label: 'Pokračovat přes Apple',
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

    expect(await signInWithProvider({ ...deps, sha256Hex }, method)).toEqual({ status: 'signedIn' });
    expect(nonces).toEqual(['2c5d107938053a2275f022c153c9a71f65ee07754b8bca543ee97a0c3cc66990']);
    expect(api.requests[1]?.path).toBe('/auth/apple');
    expect(api.requests[1]?.body).toMatchObject({ id_token: 'id-token', nonce: 'raw-nonce', name: 'František Hájek' });
  });

  it('zrušené přihlášení u poskytovatele nic neodešle', async () => {
    const { server: api, deps } = signInDeps(server);

    expect(await signInWithProvider({ ...deps, sha256Hex }, provider(async () => null).method)).toEqual({ status: 'cancelled' });
    expect(api.requests.map((r) => r.path)).toEqual(['/auth/nonce']);
  });

  it('chyba poskytovatele je odmítnutí, ne pád', async () => {
    const { deps } = signInDeps(server);
    const outcome = await signInWithProvider({ ...deps, sha256Hex }, provider(async () => Promise.reject(new Error('native'))).method);

    expect(outcome.status).toBe('rejected');
  });
});
