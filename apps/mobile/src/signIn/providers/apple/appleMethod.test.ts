import { beforeEach, expect, it, vi } from 'vitest';
import { appleMethod } from './appleMethod';

const native = vi.hoisted(() => ({ signIn: vi.fn() }));

vi.mock('expo-apple-authentication', () => ({
  AppleAuthenticationScope: { FULL_NAME: 0 },
  formatFullName: () => '',
  isAvailableAsync: async () => true,
  signInAsync: native.signIn,
}));
vi.mock('./AppleSignInButton', () => ({ AppleSignInButton: () => null }));

beforeEach(() => native.signIn.mockReset());

it('předá ID token i jednorázový kód od Applu a Applu otisk nonce', async () => {
  native.signIn.mockResolvedValue({ identityToken: 'id-token', authorizationCode: 'code-1', fullName: null });

  expect(await appleMethod.requestIdToken('hashed-nonce')).toEqual({ idToken: 'id-token', name: null, authorizationCode: 'code-1' });
  expect(native.signIn).toHaveBeenCalledWith({ requestedScopes: [0], nonce: 'hashed-nonce' });
});

it('zrušené přihlášení vrátí null, jinou chybu pustí dál', async () => {
  native.signIn.mockRejectedValueOnce(Object.assign(new Error('zrušeno'), { code: 'ERR_REQUEST_CANCELED' }));
  expect(await appleMethod.requestIdToken('hashed-nonce')).toBeNull();

  native.signIn.mockRejectedValueOnce(Object.assign(new Error('jiná chyba'), { code: 'ERR_REQUEST_FAILED' }));
  await expect(appleMethod.requestIdToken('hashed-nonce')).rejects.toThrow('jiná chyba');
});
