import type { ViewStyle } from 'react-native';

/**
 * Stíny z návrhu. Stín je barva s odsazením, proto bydlí u barev (barva natvrdo smí jen sem).
 * Tvar odpovídá `boxShadow` v React Native (objekt, platí na iOS i Androidu).
 */
export const shadows = {
  /** Jezdec vypnutého přepínače: `0 1px 3px rgba(0,0,0,.2)`. */
  thumb: { offsetX: 0, offsetY: 1, blurRadius: 3, color: 'rgba(0, 0, 0, 0.2)' },
  /** Spodní list nad rozhovorem: `0 -6px 24px rgba(0,0,0,.1)`. */
  sheet: { offsetX: 0, offsetY: -6, blurRadius: 24, color: 'rgba(0, 0, 0, 0.1)' },
  /** Zámek nahrávání: `0 4px 14px rgba(0,0,0,.08)`. */
  lock: { offsetX: 0, offsetY: 4, blurRadius: 14, color: 'rgba(0, 0, 0, 0.08)' },
  /** Navrhovaná odpověď (bublina čekající na ťuknutí): `0 2px 10px rgba(0,0,0,.06)`. */
  reply: { offsetX: 0, offsetY: 2, blurRadius: 10, color: 'rgba(0, 0, 0, 0.06)' },
  /** Karta widgetu v klidu a otevřená kapitola zakázky: `0 6px 20px rgba(0,0,0,.07)`. */
  card: { offsetX: 0, offsetY: 6, blurRadius: 20, color: 'rgba(0, 0, 0, 0.07)' },
  /** Prstenec avataru nad podkladem v barvě člověka (hlavička místnosti, 17a): `0 0 0 2px #fff`. */
  paperRing: { offsetX: 0, offsetY: 0, blurRadius: 0, spreadDistance: 2, color: '#ffffff' },
} as const;

/**
 * Stín bílé ikony přes kouli (mikrofon u Drž a mluv): `drop-shadow(0 1px 3px rgba(0,0,0,.25))`.
 * Stín jde po tvaru ikony, ne po krabici, proto ne `boxShadow`. Android ho kreslí přes
 * `filter: dropShadow`; iOS `filter: dropShadow` bez příznaku `enableSwiftUIBasedFilters`
 * nekreslí, tam ho nakreslí stín vrstvy (`shadow*`), který jde po obsahu průhledného prvku.
 */
export const glyphShadow = {
  filter: [{ dropShadow: { offsetX: 0, offsetY: 1, standardDeviation: 3, color: 'rgba(0, 0, 0, 0.25)' } }],
  shadowColor: '#000000',
  shadowOpacity: 0.25,
  shadowRadius: 3,
  shadowOffset: { width: 0, height: 1 },
} as const satisfies ViewStyle;
