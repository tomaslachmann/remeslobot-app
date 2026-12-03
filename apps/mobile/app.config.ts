import type { ConfigContext, ExpoConfig } from 'expo/config';
import { withEntitlementsPlist } from 'expo/config-plugins';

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
 *
 * Sign in with Apple je v sestavení, dokud ho `EXPO_PUBLIC_APPLE_SIGN_IN=off` nevypne. Bezplatný tým
 * Applu (Personal Team) tu schopnost nepodepíše a sestavení na vlastní iPhone kabelem by s ní
 * neprošlo. Plugin `expo-apple-authentication` zapisuje oprávnění do entitlements vždy a prebuild
 * ho u nainstalovaného balíčku použije sám, i když v `plugins` není; vypnutí ho proto z `plugins`
 * vyjme (tím se použije až po téhle konfiguraci a jeho zápis proběhne dřív) a oprávnění zase
 * odebere. Tlačítko pak aplikace neukáže (viz `appleMethod`).
 */
export default ({ config }: ConfigContext): ExpoConfig => {
  const appleSignIn = process.env.EXPO_PUBLIC_APPLE_SIGN_IN !== 'off';
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';
  const google: [string, object] =
    iosClientId === ''
      ? ['expo-build-properties', { ios: { extraPods: GOOGLE_PODS } }]
      : ['react-native-nitro-google-signin', { iosUrlScheme: reversedClientId(iosClientId) }];

  const plugins = (config.plugins ?? []).filter((plugin) => appleSignIn || pluginName(plugin) !== APPLE_PLUGIN);

  const expo: ExpoConfig = {
    ...config,
    name: config.name ?? 'Remeslobot',
    slug: config.slug ?? 'remeslobot',
    ios: { ...config.ios, usesAppleSignIn: appleSignIn },
    plugins: [...plugins, google],
  };

  return appleSignIn ? expo : withoutAppleSignIn(expo);
};

const APPLE_ENTITLEMENT = 'com.apple.developer.applesignin';

/** Odebere oprávnění Sign in with Apple, které do entitlements zapsal plugin `expo-apple-authentication`. */
function withoutAppleSignIn(config: ExpoConfig): ExpoConfig {
  return withEntitlementsPlist(config, (entitlements) => {
    delete entitlements.modResults[APPLE_ENTITLEMENT];

    return entitlements;
  });
}

const APPLE_PLUGIN = 'expo-apple-authentication';

/** Jméno pluginu: v konfiguraci je buď samotné, nebo první v dvojici s nastavením. */
function pluginName(plugin: string | [] | [string] | [string, unknown]): string | undefined {
  return typeof plugin === 'string' ? plugin : plugin[0];
}

/** `123-abc.apps.googleusercontent.com` → `com.googleusercontent.apps.123-abc` (REVERSED_CLIENT_ID). */
function reversedClientId(clientId: string): string {
  return clientId.split('.').reverse().join('.');
}
