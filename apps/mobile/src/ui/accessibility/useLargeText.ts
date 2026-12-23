import { useWindowDimensions } from 'react-native';

/** Od jakého zvětšení systémového písma se řádky skládají do sloupce (největší písmo je kolem 3): jediný práh pro celou aplikaci. */
export const LARGE_TEXT_SCALE = 1.5;

/**
 * Strop zvětšení písma v ovládání obrazovky (hlavičky, pilulky, odznaky, volby, tlačítka, proužky, psaní
 * a pole lišty, plocha podpisu), ať nezabere místo obsahu. Platí i pro věty v nich (proužek `InfoStrip`,
 * nápověda pod psaním, věta pod podpisem). Zprávy a řádky obsahu strop nemají a rostou s písmem celé.
 */
export const CHROME_MAX_FONT_SCALE = 1.6;

/** Je systémové písmo zvětšené tolik, že se vedle sebe text nevejde a má jít pod sebe? */
export const useLargeText = (): boolean => useWindowDimensions().fontScale >= LARGE_TEXT_SCALE;
