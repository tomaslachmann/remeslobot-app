import * as AppleAuthentication from 'expo-apple-authentication';
import type { ProviderMethod } from '@/signIn/providers/ProviderMethod';
import { AppleSignInButton } from './AppleSignInButton';

/**
 * Sestavení bez Sign in with Apple (`EXPO_PUBLIC_APPLE_SIGN_IN=off`, viz `app.config.ts`): aplikace
 * nemá oprávnění, přihlášení by selhalo, a tak se tlačítko neukáže.
 */
const enabled = process.env.EXPO_PUBLIC_APPLE_SIGN_IN !== 'off';

/** Sign in with Apple (jen iOS; jinde a ve vypnutém sestavení `isAvailable` vrátí false). */
export const appleMethod: ProviderMethod = {
  name: 'apple',
  SignInButton: AppleSignInButton,
  isAvailable: async () => enabled && (await AppleAuthentication.isAvailableAsync()),
  async requestIdToken(hashedNonce) {
    try {
      const credential = await AppleAuthentication.signInAsync({
        // Jen jméno: e-mail server nepoužívá (minimalizace údajů).
        requestedScopes: [AppleAuthentication.AppleAuthenticationScope.FULL_NAME],
        nonce: hashedNonce,
      });
      if (credential.identityToken === null) throw new Error('Apple nevrátil ID token.');
      const name = credential.fullName ? AppleAuthentication.formatFullName(credential.fullName) : '';

      return { idToken: credential.identityToken, name: name === '' ? null : name, authorizationCode: credential.authorizationCode };
    } catch (error) {
      if (error instanceof Error && 'code' in error && error.code === 'ERR_REQUEST_CANCELED') return null;
      throw error;
    }
  },
};
