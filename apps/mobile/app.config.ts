import { withPodfile, type ConfigPlugin } from 'expo/config-plugins';
import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Doplní `app.json` o přihlášení přes Google, jen když je nastavené iOS ID klienta
 * (`EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`). Plugin knihovny bez URL schématu sestavení odmítne;
 * bez ID je Google v aplikaci vypnutý (viz `googleMethod`).
 */
export default ({ config }: ConfigContext): ExpoConfig => {
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';
  const base: ExpoConfig = { ...config, name: config.name ?? 'Remeslobot', slug: config.slug ?? 'remeslobot' };

  if (iosClientId === '') return withGooglePodsModularHeaders(base);

  return { ...base, plugins: [...(base.plugins ?? []), ['react-native-nitro-google-signin', { iosUrlScheme: reversedClientId(iosClientId) }]] };
};

/** `123-abc.apps.googleusercontent.com` → `com.googleusercontent.apps.123-abc` (REVERSED_CLIENT_ID). */
function reversedClientId(clientId: string): string {
  return clientId.split('.').reverse().join('.');
}

const GOOGLE_PODS_MARKER = '# remeslobot: modulární hlavičky podů GoogleSignIn';

/**
 * Nativní modul Google je v sestavení vždy (autolinking), i když je Google vypnutý. Jeho pody
 * (AppCheckCore přes GoogleUtilities a RecaptchaInterop) potřebují modulární hlavičky, jinak
 * `pod install` selže. S ID klienta je doplní plugin knihovny; bez ID se plugin použít nedá
 * (bez URL schématu sestavení odmítne), proto tytéž tři řádky doplní tahle funkce.
 */
const withGooglePodsModularHeaders: ConfigPlugin = (config) =>
  withPodfile(config, (podfile) => {
    const contents = podfile.modResults.contents;
    if (contents.includes(GOOGLE_PODS_MARKER)) return podfile;

    const pods = ['AppCheckCore', 'GoogleUtilities', 'RecaptchaInterop'].map((pod) => `  pod '${pod}', :modular_headers => true`);
    const patched = contents.replace(/^([ \t]*use_expo_modules!)[ \t]*$/m, `$1\n  ${GOOGLE_PODS_MARKER}\n${pods.join('\n')}`);
    if (patched === contents) throw new Error('app.config.ts: v ios/Podfile chybí use_expo_modules!, pody GoogleSignIn nejde doplnit.');
    podfile.modResults.contents = patched;

    return podfile;
  });
