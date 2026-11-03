/**
 * Hlavička vnořených obrazovek: jen tlačítko zpět, nadpis je v obsahu (návrh 14a).
 * Průhledná na všech platformách, aby se obsah pod ní choval všude stejně: na iOS 26 je
 * hlavička skleněná a obsah pod ní zasahoval. Podle dokumentace Expo Router (`headerTransparent`)
 * pak odsazení obsahu o výšku hlavičky dělá obrazovka sama (`Screen`).
 */
export const backOnlyHeader = {
  headerShown: true,
  headerTransparent: true,
  headerTitle: '',
  headerShadowVisible: false,
  headerBackButtonDisplayMode: 'minimal',
} as const;
