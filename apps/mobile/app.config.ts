import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Doplní `app.json` o přihlášení přes Google, jen když je nastavené iOS ID klienta
 * (`EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`). Plugin bez URL schématu sestavení odmítne; bez ID
 * je Google v aplikaci vypnutý (viz `googleMethod`).
 */
export default ({ config }: ConfigContext): ExpoConfig => {
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ?? '';
  const googlePlugin: [string, { iosUrlScheme: string }][] =
    iosClientId === '' ? [] : [['react-native-nitro-google-signin', { iosUrlScheme: reversedClientId(iosClientId) }]];

  return { ...config, name: config.name ?? 'Remeslobot', slug: config.slug ?? 'remeslobot', plugins: [...(config.plugins ?? []), ...googlePlugin] };
};

/** `123-abc.apps.googleusercontent.com` → `com.googleusercontent.apps.123-abc` (REVERSED_CLIENT_ID). */
function reversedClientId(clientId: string): string {
  return clientId.split('.').reverse().join('.');
}
