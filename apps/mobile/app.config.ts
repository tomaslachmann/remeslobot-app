import type { ConfigContext, ExpoConfig } from 'expo/config';
import { withEntitlementsPlist } from 'expo/config-plugins';
import { cardsChannel } from './src/access/kinds/notifications/cardsChannel.ts';

/**
 * Pody GoogleSignIn (AppCheckCore přes GoogleUtilities a RecaptchaInterop) potřebují modulární
 * hlavičky, jinak `pod install` selže. Nativní modul Google je v sestavení vždy (autolinking).
 */
const GOOGLE_PODS = ['AppCheckCore', 'GoogleUtilities', 'RecaptchaInterop'].map((name) => ({ name, modular_headers: true }));

const APPLE_ENTITLEMENT = 'com.apple.developer.applesignin';

/**
 * Oznámení (#304) zapisují do iOS sestavení schopnost Push Notifications. Bezplatný tým Applu ji nepodepíše, stejně jako
 * Sign in with Apple, proto ji `EXPO_PUBLIC_PUSH=off` vynechá a aplikace pak oznámení nenabídne (viz `notificationsAccess`).
 * Plugin je tu vypsaný i při vypnutí: nevypsaný by prebuild použil s výchozím nastavením a schopnost zapsal.
 */
const push = process.env.EXPO_PUBLIC_PUSH !== 'off';

/** Android bere push token z Firebase: cesta k `google-services.json`. Bez něj sestavení projde, ale telefon token nedá. */
const googleServicesFile = process.env.GOOGLE_SERVICES_JSON;

/**
 * Přihlášení přes Google zapne jen iOS ID klienta (`EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`); bez něj
 * je Google v aplikaci vypnutý (viz `googleMethod`). Plugin knihovny bez URL schématu sestavení
 * odmítne, proto bez ID doplní modulární hlavičky podů `expo-build-properties` (`ios.extraPods`).
 * S ID je doplní plugin knihovny sám; obojí zároveň by pody deklarovalo dvakrát.
 *
 * Sign in with Apple je v sestavení, dokud ho `EXPO_PUBLIC_APPLE_SIGN_IN=off` nevypne. Bezplatný tým
 * Applu (Personal Team) tu schopnost nepodepíše a sestavení na vlastní iPhone kabelem by s ní
 * neprošlo. Plugin `expo-apple-authentication` zapisuje oprávnění do entitlements vždy (prebuild ho
 * u nainstalovaného balíčku použije, i kdyby v `plugins` nebyl), proto ho vypnutí zase odebere:
 * mod z téhle konfigurace se registruje první, takže běží až po zápisu pluginu. Tlačítko pak
 * aplikace neukáže (viz `appleMethod`).
 */
export default ({ config }: ConfigContext): ExpoConfig => {
  const appleSignIn = process.env.EXPO_PUBLIC_APPLE_SIGN_IN !== 'off';
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';
  const google: [string, object] =
    iosClientId === ''
      ? ['expo-build-properties', { ios: { extraPods: GOOGLE_PODS } }]
      : ['react-native-nitro-google-signin', { iosUrlScheme: reversedClientId(iosClientId) }];

  const expo: ExpoConfig = {
    ...config,
    name: config.name ?? 'Remeslobot',
    slug: config.slug ?? 'remeslobot',
    ios: { ...config.ios, usesAppleSignIn: appleSignIn },
    ...(googleServicesFile ? { android: { ...config.android, googleServicesFile } } : {}),
    plugins: [...(config.plugins ?? []), google, ['expo-notifications', { enableRemoteNotifications: push, defaultChannel: cardsChannel.id }]],
  };

  return appleSignIn ? expo : withoutAppleSignIn(expo);
};

/** Odebere oprávnění Sign in with Apple, které do entitlements zapsal plugin `expo-apple-authentication`. */
function withoutAppleSignIn(config: ExpoConfig): ExpoConfig {
  return withEntitlementsPlist(config, (entitlements) => {
    delete entitlements.modResults[APPLE_ENTITLEMENT];

    return entitlements;
  });
}

/** `123-abc.apps.googleusercontent.com` → `com.googleusercontent.apps.123-abc` (REVERSED_CLIENT_ID). */
function reversedClientId(clientId: string): string {
  return clientId.split('.').reverse().join('.');
}
