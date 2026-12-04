import { Linking } from 'react-native';

/**
 * Otevře odkaz v jiné aplikaci telefonu (volání, pošta, mapa, prohlížeč). Když ho otevřít nejde (žádná aplikace
 * pro adresu, člověk to zruší), `openURL` odmítne (dokumentace Expo SDK 58) a ťuknutí nic neudělá: slib se vždy splní.
 */
export function openExternal(url: string): Promise<void> {
  return Linking.openURL(url).then(
    () => undefined,
    () => undefined,
  );
}
