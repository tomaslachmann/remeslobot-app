import { Linking, Platform } from 'react-native';

/**
 * Odkaz na mapu s adresou podle systému telefonu (#886): na iOS Mapy Apple, jinde Mapy Google.
 * Obojí je https, takže adresu vždy něco otevře (aplikace map, jinak prohlížeč) a Android 11+
 * nepotřebuje v manifestu záměry pro jiné schéma (dokumentace Expo SDK 58, Linking do jiných aplikací).
 */
const mapLinks: Readonly<Record<string, (query: string) => string>> = {
  ios: (query) => `https://maps.apple.com/?q=${query}`,
};

const anyMap = (query: string) => `https://www.google.com/maps/search/?api=1&query=${query}`;

/** Adresa je text od zákazníka nebo řemeslníka: celá jde do jednoho zakódovaného parametru, nic dalšího do odkazu nepřidá. */
export function mapHref(address: string, os: string = Platform.OS): string {
  const link = Object.hasOwn(mapLinks, os) ? mapLinks[os] : anyMap;

  return link(encodeURIComponent(address));
}

/** Otevře mapu s adresou; když ji telefon otevřít nemá čím nebo to člověk zruší, nic se nestane (`openURL` odmítne). */
export function openMap(address: string): void {
  void Linking.openURL(mapHref(address)).catch(() => undefined);
}
