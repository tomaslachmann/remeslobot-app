/**
 * Stíny z návrhu. Stín je barva s odsazením, proto bydlí u barev (barva natvrdo smí jen sem).
 * Tvar odpovídá `boxShadow` v React Native (objekt, platí na iOS i Androidu).
 */
export const shadows = {
  /** Jezdec vypnutého přepínače: `0 1px 3px rgba(0,0,0,.2)`. */
  thumb: { offsetX: 0, offsetY: 1, blurRadius: 3, color: 'rgba(0, 0, 0, 0.2)' },
  /** Karta, která se zvedá nad stránku (kapitola zakázky): `0 6px 20px rgba(0,0,0,.07)`. */
  card: { offsetX: 0, offsetY: 6, blurRadius: 20, color: 'rgba(0, 0, 0, 0.07)' },
} as const;
