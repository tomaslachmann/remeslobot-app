import * as AppleAuthentication from 'expo-apple-authentication';
import type { ProviderMethod } from '../ProviderMethod';

/** Sign in with Apple (jen iOS; jinde `isAvailable` vrátí false). */
export const appleMethod: ProviderMethod = {
  name: 'apple',
  label: 'Pokračovat přes Apple',
  isAvailable: () => AppleAuthentication.isAvailableAsync(),
  async requestIdToken(hashedNonce) {
    try {
      const credential = await AppleAuthentication.signInAsync({
        requestedScopes: [AppleAuthentication.AppleAuthenticationScope.FULL_NAME, AppleAuthentication.AppleAuthenticationScope.EMAIL],
        nonce: hashedNonce,
      });
      if (credential.identityToken === null) throw new Error('Apple nevrátil ID token.');
      const name = credential.fullName ? AppleAuthentication.formatFullName(credential.fullName) : '';

      return { idToken: credential.identityToken, name: name === '' ? null : name };
    } catch (error) {
      if (error instanceof Error && 'code' in error && error.code === 'ERR_REQUEST_CANCELED') return null;
      throw error;
    }
  },
};
