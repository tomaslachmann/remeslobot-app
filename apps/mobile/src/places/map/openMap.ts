import { Platform } from 'react-native';
import { openExternal } from '@/links/external/openExternal';

/**
 * Odkaz na mapu s adresou podle systému telefonu (#886): na iOS Mapy Apple, jinde Mapy Google.
 * Obojí je https, takže adresu vždy něco otevře (aplikace map, jinak prohlížeč) a Android 11+
 * nepotřebuje v manifestu záměry pro jiné schéma (dokumentace Expo SDK 58, Linking do jiných aplikací).
 */
const mapLinks: Readonly<Record<string, (query: string) => string>> = {
  ios: (query) => `https://maps.apple.com/?q=${query}`,
};

const anyMap = (query: string) => `https://www.google.com/maps/search/?api=1&query=${query}`;

/** Co čtečka řekne po popisku adresy: ťuknutí otevře mapu, ne detail. */
export const mapHint = 'Otevře adresu v mapě';

/** Adresa je text od zákazníka nebo řemeslníka: celá jde do jednoho zakódovaného parametru, nic dalšího do odkazu nepřidá. */
export function mapHref(address: string, os: string = Platform.OS): string {
  const link = Object.hasOwn(mapLinks, os) ? mapLinks[os] : anyMap;

  return link(encodeURIComponent(address.trim()));
}

/** Otevře mapu s adresou; prázdnou adresu neotevře (mapa by hledala nic), co otevřít nejde, nic neudělá ({@link openExternal}). */
export function openMap(address: string): Promise<void> {
  return address.trim() === '' ? Promise.resolve() : openExternal(mapHref(address));
}
