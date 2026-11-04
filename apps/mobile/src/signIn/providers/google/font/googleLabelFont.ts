import type { TextStyle } from 'react-native';

/**
 * Písmo tlačítka Google podle pravidel značky: Google Sans Medium. Statický řez 500 z Google
 * Fonts (`fonts.googleapis.com/css2?family=Google+Sans:wght@500`, verze 14.000), licence
 * SIL OFL 1.1 v `OFL.txt` vedle souboru. Jen pro tohle tlačítko, zbytek aplikace má systémové
 * písmo (rozhodnutí zakladatele, `ui/theme/typography.ts`).
 */
export const googleSansFamily = 'GoogleSans-Medium';

/**
 * Písmo popisku podle toho, jestli je Google Sans načtené. Do načtení (nebo když selže) je
 * popisek v systémovém písmu v řezu Medium. Řez je v souboru, Google Sans ho znovu nenastavuje.
 */
export function googleLabelFont(loaded: boolean): TextStyle {
  return loaded ? { fontFamily: googleSansFamily } : { fontWeight: '500' };
}
