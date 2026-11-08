import * as AppleAuthentication from 'expo-apple-authentication';
import type { ProviderMethod } from '@/signIn/providers/ProviderMethod';
import { AppleSignInButton } from './AppleSignInButton';

/** Sign in with Apple (jen iOS; jinde `isAvailable` vrátí false). */
export const appleMethod: ProviderMethod = {
  name: 'apple',
  SignInButton: AppleSignInButton,
  isAvailable: () => AppleAuthentication.isAvailableAsync(),
  async requestIdToken(hashedNonce) {
    try {
      const credential = await AppleAuthentication.signInAsync({
        // Jen jméno: e-mail server nepoužívá (minimalizace údajů).
        requestedScopes: [AppleAuthentication.AppleAuthenticationScope.FULL_NAME],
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
