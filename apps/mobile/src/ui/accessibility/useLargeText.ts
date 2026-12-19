import { useWindowDimensions } from 'react-native';

/** Od jakého zvětšení systémového písma se řádky skládají do sloupce (největší písmo je kolem 3): jediný práh pro celou aplikaci. */
export const LARGE_TEXT_SCALE = 1.5;

/** Je systémové písmo zvětšené tolik, že se vedle sebe text nevejde a má jít pod sebe? */
export const useLargeText = (): boolean => useWindowDimensions().fontScale >= LARGE_TEXT_SCALE;
