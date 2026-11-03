import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Pody GoogleSignIn (AppCheckCore přes GoogleUtilities a RecaptchaInterop) potřebují modulární
 * hlavičky, jinak `pod install` selže. Nativní modul Google je v sestavení vždy (autolinking).
 */
const GOOGLE_PODS = ['AppCheckCore', 'GoogleUtilities', 'RecaptchaInterop'].map((name) => ({ name, modular_headers: true }));

/**
 * Přihlášení přes Google zapne jen iOS ID klienta (`EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`); bez něj
 * je Google v aplikaci vypnutý (viz `googleMethod`). Plugin knihovny bez URL schématu sestavení
 * odmítne, proto bez ID doplní modulární hlavičky podů `expo-build-properties` (`ios.extraPods`).
 * S ID je doplní plugin knihovny sám; obojí zároveň by pody deklarovalo dvakrát.
 */
export default ({ config }: ConfigContext): ExpoConfig => {
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';
  const google: [string, object] =
    iosClientId === ''
      ? ['expo-build-properties', { ios: { extraPods: GOOGLE_PODS } }]
      : ['react-native-nitro-google-signin', { iosUrlScheme: reversedClientId(iosClientId) }];

  return { ...config, name: config.name ?? 'Remeslobot', slug: config.slug ?? 'remeslobot', plugins: [...(config.plugins ?? []), google] };
};

/** `123-abc.apps.googleusercontent.com` → `com.googleusercontent.apps.123-abc` (REVERSED_CLIENT_ID). */
function reversedClientId(clientId: string): string {
  return clientId.split('.').reverse().join('.');
}
