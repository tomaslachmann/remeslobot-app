import { Platform } from 'react-native';
import { GoogleOneTapSignIn, isCancelledResponse, isNoSavedCredentialFoundResponse, isSuccessResponse } from 'react-native-nitro-google-signin';
import type { ProviderMethod } from '@/signIn/providers/ProviderMethod';
import { GoogleSignInButton } from './GoogleSignInButton';

/**
 * ID OAuth klientů z Google Cloud Console. Bez nich je Google vypnutý (tlačítko se neukáže),
 * stejně jako na serveru prázdné `GOOGLE_CLIENT_IDS`. Server musí znát i tato ID jako příjemce.
 */
const webClientId = process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ?? '';
const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';

/**
 * Přihlášení přes Google. Moje rozhodnutí (implementace): knihovna `react-native-nitro-google-signin`
 * (Expo ji doporučuje vedle `@react-native-google-signin/google-signin`), protože jako jediná
 * z nich bez placené verze předá Googlu vlastní nonce, který vyžaduje kontrakt `/auth/nonce`.
 */
export const googleMethod: ProviderMethod = {
  name: 'google',
  SignInButton: GoogleSignInButton,
  isAvailable: async () => webClientId !== '' && (Platform.OS !== 'ios' || iosClientId !== ''),
  async requestIdToken(hashedNonce) {
    GoogleOneTapSignIn.configure({ webClientId, iosClientId: iosClientId === '' ? null : iosClientId, nonce: hashedNonce });
    await GoogleOneTapSignIn.checkPlayServices();
    let response = await GoogleOneTapSignIn.signIn();
    if (isNoSavedCredentialFoundResponse(response)) response = await GoogleOneTapSignIn.createAccount();
    if (isCancelledResponse(response) || !isSuccessResponse(response)) return null;

    return { idToken: response.data.idToken, name: null };
  },
};
